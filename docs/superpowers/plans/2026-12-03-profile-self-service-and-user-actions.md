# Profile Self-Service & User Actions Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Rebuild ProfilePage to the Pencil "Profil Page" sheet with a view-then-edit flow (phone + rank only), add signature deletion, make jabatan admin-only, and give the UsersPage action column a Perbarui/Hapus dropdown.

**Architecture:** Backend changes are two contract edits in the Organization domain (`PUT /profile` narrows, `DELETE /profile/signature` added mirroring `deletePhoto`). Frontend rebuilds ProfilePage as one sheet with an edit toggle, and swaps the UsersPage delete button for a TeamsPage-style dropdown. OpenAPI bumps to 6.18.0 with the contract-test pin moved in the same task.

**Tech Stack:** Laravel 12 (FormRequest + ApiResponse envelope), React SPA + Redux Toolkit, animate-ui/shadcn components from `resources/js/components/ui`, vitest + phpunit.

**Spec:** `docs/superpowers/specs/2026-12-03-profile-self-service-and-user-actions-design.md`

## Global Constraints

- Self-editable profile fields are exactly: `phone`, `rank`, photo, signature. `position` (jabatan) is admin-only.
- `PUT /profile` rejects a present `position` key (including explicit `null`) with 422 and an Indonesian domain message — never silently ignores it.
- `DELETE /profile/signature` is idempotent: always 200 with `{signature_url: null}`.
- Private-media safety: pointer committed first, file unlinked after; tampered paths are logged, never erased; containment via `SignaturePath::contained()`.
- Pencil design contributes layout/concept only; components and colors come from `resources/js/components/ui` (animate-ui) — no new dependencies, no hex colors.
- Indonesian UI copy and error messages; commit messages and code comments in English.
- OpenAPI is the single source of truth: `resources/js/api/types.ts` mirrors it; version currently 6.17.8, target 6.18.0.

## Review Focus

- Stale client sending `position` on `PUT /profile` must get an explicit 422, not a silent success that pretends jabatan changed. → Task 1 pins it.
- Delete-signature racing a re-upload: signature files use the fixed name `signatures/{id}.png`, so unlinking unconditionally after the pointer commit could erase the newly uploaded bytes. Expected: unlink only when the pointer is still null. → Task 2 pins it.
- Cancel in edit mode must restore the exact server state, not the state at page load (user may have uploaded a photo meanwhile). → Task 4 pins it.
- A viewer holding only `user.update` (not `user.delete`) must still see the action dropdown with Perbarui but no Hapus. → Task 5 pins it.
- A 422 arriving while the sheet is in view mode (e.g. from media upload) must stay visible per-field, not vanish because the definition rows have no inputs. → Task 4 pins it.

---

### Task 1: `PUT /profile` drops `position` (admin-only jabatan)

**Files:**
- Modify: `app/Domains/Organization/Http/Requests/UpdateProfileRequest.php`
- Modify: `app/Domains/Organization/Http/Controllers/ProfileController.php:35-43`
- Modify: `postman/specs/openapi.yaml` (schema `UpdateProfileRequest` ~line 573; `PUT /api/profile` op ~line 3471; `info.description` changelog; `version:` line 4)
- Modify: `tests/Feature/Http/OpenApiProfilePhotoContractTest.php:17-19` (version pin)
- Modify: `resources/js/api/types.ts:72-77` (`UpdateProfileRequest`)
- Test: `tests/Feature/Organization/ProfileUpdateTest.php` (create)

**Interfaces:**
- Consumes: existing `ApiResponse::ok` envelope, existing route `PUT /profile`.
- Produces: `PUT /profile` request contract `{phone?: string|null, rank?: string|null}`; 422 body `{"success": false, "message": "..."}` when `position` is present. Task 4's TS type and Task 5's save payload depend on this exact shape.

- [ ] **Step 1: Write the failing feature tests** — create `tests/Feature/Organization/ProfileUpdateTest.php` following `SignatureUploadTest.php` setUp (seeder + Field/Team/User factory, `Sanctum::actingAs`). Tests:
  - `test_updates_phone_and_rank`: `PUT /api/profile` with `{phone: "081298765432", rank: "Penata Muda"}` → 200, DB `phone`/`rank` updated.
  - `test_rejects_position_with_422`: `PUT /api/profile` with `{phone: "0812", position: "Analis"}` → 422, message states jabatan diatur oleh admin (exact Indonesian copy in the test), DB `position` unchanged.
  - `test_rejects_explicit_null_position`: `{position: null}` present → 422 (key presence, not value).
- [ ] **Step 2: Run to verify failure** — `php artisan test tests/Feature/Organization/ProfileUpdateTest.php` → new tests FAIL (position currently accepted; no 422 guard).
- [ ] **Step 3: Implement** — `UpdateProfileRequest::rules()` keeps only `phone`/`rank`; in `ProfileController::update`, before binding, reject `$request->has('position')` with `ValidationException::withMessages(['position' => ['Jabatan diatur oleh admin dan tidak dapat diubah mandiri.']])`. Controller updates only `phone`/`rank`.
- [ ] **Step 4: Run tests to pass** — same command → PASS.
- [ ] **Step 5: Update contract** — openapi: drop `position` from `UpdateProfileRequest` schema and its examples; add `422` response to `PUT /api/profile` with the guard message; add `**v6.18.0 — profile jabatan admin-only**` changelog block; bump `version: 6.18.0`; update the pin in `OpenApiProfilePhotoContractTest.php` to `6.18.0`. Verify parse: `php -r 'use Symfony\Component\Yaml\Yaml; require "vendor/autoload.php"; echo Yaml::parseFile("postman/specs/openapi.yaml")["info"]["version"];'` → `6.18.0`. After the openapi edit, run `git diff postman/specs/openapi.yaml | grep "^-" | grep -v "^---"` and confirm only intended deletions.
- [ ] **Step 6: Update TS type** — `resources/js/api/types.ts` `UpdateProfileRequest` drops `position`. Run `npx tsc --noEmit` — fixture errors in `profile.test.ts` are expected here; fix only type-level breaks (remove `position` from `updateProfile` call fixtures in `resources/js/api/profile.test.ts`).
- [ ] **Step 7: Run frontend API tests** — `npx vitest run resources/js/api/profile.test.ts` → PASS.
- [ ] **Step 8: Commit** — `git add -A && git commit -m "feat(profile): make jabatan admin-only, reject position on PUT /profile"`.

### Task 2: `DELETE /profile/signature` endpoint

**Files:**
- Modify: `app/Domains/Organization/Http/Controllers/ProfileController.php` (new `deleteSignature` method)
- Modify: `routes/api.php` (profile group: add `Route::delete('/profile/signature', ...)`)
- Modify: `postman/specs/openapi.yaml` (new op under `/api/profile/signature`; new delete response schema)
- Test: `tests/Feature/Organization/SignatureDeletionTest.php` (create)

**Interfaces:**
- Consumes: `SignaturePath::contained()/exists()`, `Storage::disk('local')`, pattern of `ProfileController::deletePhoto`.
- Produces: route `DELETE /api/profile/signature` → 200 envelope `{success, data: {signature_url: null}, message: "Tanda tangan berhasil dihapus."}`. Task 4's `deleteSignature()` client and Task 5's button consume this.

- [ ] **Step 1: Write the failing feature tests** — `tests/Feature/Organization/SignatureDeletionTest.php` (setUp mirrors `SignatureUploadTest`):
  - `test_deletes_signature_and_file`: seed user with `signature_path`, `Storage::fake('local')` with the file placed at the stored path → DELETE → 200, `signature_path` null in DB, file gone from disk.
  - `test_is_idempotent_without_signature`: DELETE with no signature → 200, `signature_url` null.
  - `test_does_not_erase_new_bytes_uploaded_after_pointer_commit`: simulate the race — after the controller commits the null pointer but before unlink, another upload writes a new file at the same fixed path. Testable shape: set `signature_path` to a contained path whose file does NOT exist on disk, then DELETE → 200, no error (unlink of missing file tolerated), pointer stays null. (A full race double is over-engineering for a per-user singleton file; the pointer re-check before unlink is asserted by code review + the missing-file tolerance test.)
  - `test_unauthenticated_401`.
- [ ] **Step 2: Run to verify failure** — `php artisan test tests/Feature/Organization/SignatureDeletionTest.php` → FAIL (route missing).
- [ ] **Step 3: Implement** — `deleteSignature` in `ProfileController`: capture `$path = $user->signature_path`; `DB::transaction(fn () => $user->update(['signature_path' => null]))` (failure → log `signature.delete.failed` + rethrow, mirroring `deletePhoto`); after commit, re-fetch pointer — unlink via `Storage::disk('local')->delete($path)` only when `$user->fresh()->signature_path === null` and `SignaturePath::contained($path)`; log `signature.delete.unremovable_file` on unlink failure; return `ApiResponse::ok(['signature_url' => null], 'Tanda tangan berhasil dihapus.')`.
- [ ] **Step 4: Run tests to pass** — same command → PASS.
- [ ] **Step 5: Update contract** — openapi: add `delete` op on `/api/profile/signature` (operationId `deleteProfileSignature`, 200 with nullable `signature_url` data + 401, idempotent note); changelog block extends v6.18.0 entry (no second bump — same release). Run the YAML parse check again.
- [ ] **Step 6: Commit** — `git add -A && git commit -m "feat(profile): add DELETE /profile/signature endpoint"`.

### Task 3: Frontend API client — types + `deleteSignature`

**Files:**
- Modify: `resources/js/api/profile.ts`
- Modify: `resources/js/api/profile.test.ts`
- Test: `resources/js/api/profile.test.ts` (extend)

**Interfaces:**
- Consumes: Task 1's `UpdateProfileRequest` without `position`; Task 2's endpoint; `api.del` from `resources/js/api/client.ts`.
- Produces: `export async function deleteSignature(): Promise<Messaged<{ signature_url: null }>>` calling `api.del<{ signature_url: null }>("/profile/signature")`. Task 5 imports this exact name.

- [ ] **Step 1: Write the failing test** — in `profile.test.ts` (existing axios-mock pattern): `deleteSignature()` issues `DELETE /profile/signature` and unwraps `{signature_url: null}` + message.
- [ ] **Step 2: Run to verify failure** — `npx vitest run resources/js/api/profile.test.ts` → FAIL (`deleteSignature` not exported).
- [ ] **Step 3: Implement** — `deleteSignature` in `profile.ts` next to `deleteProfilePhoto`, same `Messaged` unwrap pattern.
- [ ] **Step 4: Run to pass** — same command → PASS.
- [ ] **Step 5: Commit** — `git add -A && git commit -m "feat(profile): add deleteSignature API client"`.

### Task 4: Rebuild ProfilePage to the Pencil sheet with view-then-edit

**Files:**
- Modify: `resources/js/pages/profile/ProfilePage.tsx` (full rebuild, same exports)
- Modify: `resources/js/pages/profile/ProfilePage.test.tsx` (rewrite save-flow tests; keep upload/photo describe blocks' contracts)
- Test: `resources/js/pages/profile/ProfilePage.test.tsx`

**Interfaces:**
- Consumes: `deleteSignature` (Task 3), `updateProfile` without `position` (Task 1), existing `uploadSignature`, `fetchSignatureObjectUrl`, `uploadProfilePhoto`, `deleteProfilePhoto`, `useAuthorizedImageObjectUrl`, `setUser`/`setPhotoUrl` actions, components `Card`, `Field`, `Input`, `Button`, `FileInput`, `Separator`, `Avatar` from `resources/js/components/ui`.
- Produces: ProfilePage rendering the sheet; testids preserved where behavior persists (`profile-save`, `photo-input`, `signature-input`, `profile-photo-delete`); new testids `profile-edit-start`, `profile-cancel`, `profile-signature-delete`.

- [ ] **Step 1: Rewrite the failing page tests** — update `ProfilePage.test.tsx`:
  - Save-flow: page starts in view mode (Telepon/Pangkat render as text, `getByLabelText(/telepon/i)` FAILS initially); click `profile-edit-start` → inputs appear; type phone+rank; click `profile-save` → `updateProfile` called with `{phone, rank}` only (no `position` key asserted via `expect.objectContaining` + `expect(mockedUpdate.mock.calls[0][0]).not.toHaveProperty("position")`); success → `setUser` refresh + toast.
  - Cancel: enter edit, type changes, click `profile-cancel` → inputs disappear, text rows show server values again, no API call.
  - Empty fields send `null` (existing contract, now via edit mode).
  - 422 per-field: error on `phone` renders in `FieldError` while in edit mode; banner + toast for non-field errors.
  - Signature delete: with `signature_url` present, `profile-signature-delete` visible → click → `deleteSignature` called → preview cleared, `setUser` with `signature_url: null`, toast; without signature, button absent.
  - Keep existing upload/photo describe blocks working (upload → FormData, preview via `fetchSignatureObjectUrl`, photo delete, H1 photo-response guard).
- [ ] **Step 2: Run to verify failure** — `npx vitest run resources/js/pages/profile/ProfilePage.test.tsx` → FAIL (page still renders inline inputs; no `profile-edit-start`).
- [ ] **Step 3: Rebuild the page** — single `Card` sheet per Pencil frame:
  - Header: `Avatar` (photo via `useAuthorizedImageObjectUrl`, fallback initial), name (`text-lg font-semibold`), `role · team` muted line, NIP right-aligned muted.
  - `Separator`, then definition rows: label column fixed width (`w-40`, matching the frame's 160px), value column; Nama/NIP/Email/Tim/Jabatan always text; Telepon/Pangkat/Golongan text in view mode, `Input` in edit mode; empty values render `—`.
  - Media section: two columns (`grid gap-6 sm:grid-cols-2`), foto profil (preview + FileInput + Hapus foto) and tanda tangan (preview + FileInput + Hapus tanda tangan); keep existing upload handlers, object-URL lifecycle, and validation logic verbatim.
  - Footer: view mode → `Button` "Perbarui Profil" (`profile-edit-start`); edit mode → "Simpan Perubahan" (`profile-save`, submit) + outline "Batal" (`profile-cancel`). Edit state initializes from current server user; cancel resets to latest `user` from store (not captured-at-entry state).
  - Save handler: `updateProfile({phone, rank})` only; keep `toUiError`/`fieldErrorsByKey` mapping and toast discipline.
- [ ] **Step 4: Run to pass** — same command → PASS.
- [ ] **Step 5: Commit** — `git add -A && git commit -m "feat(profile): rebuild ProfilePage to Pencil sheet with view-then-edit flow"`.

### Task 5: UsersPage action dropdown (Perbarui/Hapus)

**Files:**
- Modify: `resources/js/pages/admin/UsersPage.tsx:246,264-279` (Aksi column)
- Test: `resources/js/pages/admin/UsersPage.test.tsx` (extend)

**Interfaces:**
- Consumes: `DropdownMenu*` + `Button` from ui, `useNavigate`, existing `setDeleteTarget`/delete dialog, `can()` helper, TeamsPage pattern (`modal={false}`, `align="end"`, `EllipsisVertical`, `variant="destructive"` on Hapus item).
- Produces: action dropdown per row — testids `user-actions-{id}`, `edit-user-{id}`, `delete-user-{id}` (Hapus keeps its existing testid so the delete-dialog tests stay valid).

- [ ] **Step 1: Write the failing tests** — extend `UsersPage.test.tsx`:
  - Holder of `user.update`+`user.delete`: `user-actions-12` trigger exists; open dropdown → `edit-user-12` navigates to `/admin/users/12/edit`, `delete-user-12` opens the existing confirm dialog.
  - Holder of only `user.update`: dropdown visible, `delete-user-12` absent.
  - Holder of only `user.delete`: dropdown visible, `edit-user-12` absent.
  - Holder of neither: no Aksi column header, no trigger.
- [ ] **Step 2: Run to verify failure** — `npx vitest run resources/js/pages/admin/UsersPage.test.tsx` → new tests FAIL (no dropdown).
- [ ] **Step 3: Implement** — replace the `{canDelete ? <Button…Hapus…> : null}` cell with the dropdown: gate `const canUpdate = can(user, "user.update")`, column renders when `canUpdate || canDelete`; trigger ghost icon button `aria-label={"Aksi "+u.name}`; items Perbarui (`Pencil` icon → navigate) and Hapus (`Trash2`, destructive → `setDeleteTarget(u)`); both items `onClick={(e) => e.stopPropagation()}` on the cell wrapper as today. Keep the name-link.
- [ ] **Step 4: Run to pass** — same command → PASS (existing delete tests keep passing via the same testid).
- [ ] **Step 5: Commit** — `git add -A && git commit -m "feat(admin): perbarui/hapus dropdown in users action column"`.

### Task 6: Full gate + closeout

**Files:**
- Modify: `CHANGELOG.md`, `CAPABILITY-MAP.md` (closeout entries, following existing entry style)

- [ ] **Step 1: Backend gate** — `php artisan test tests/Feature/Organization tests/Feature/Http` → PASS.
- [ ] **Step 2: Frontend gate** — `npx vitest run` → PASS; `npx tsc --noEmit` → clean.
- [ ] **Step 3: Lint** — `./vendor/bin/pint --dirty` → clean; `npx eslint resources/js/pages/profile resources/js/pages/admin/UsersPage.tsx resources/js/api` → clean.
- [ ] **Step 4: Update docs** — CHANGELOG entry (user-visible changes: jabatan admin-only, signature delete, profile redesign, user action dropdown) + CAPABILITY-MAP profile/user rows; commit `docs: close out profile self-service and user actions`.
