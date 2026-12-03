# Profil Self-Service + Aksi User Management — Design

Date: 2026-12-03
Status: Draft (pending approval)

## Intent and why

E Office is an internal WFH reporting system (attendance + activity reports
with link evidence, plus the Change Package module). Today its profile page
is inconsistent with the approved Pencil design and its self-service surface
is both too wide and too narrow:

- Too wide: `PUT /profile` accepts `position` (jabatan), which is an
  organization-assigned attribute. The owner decided jabatan is admin-only.
- Too narrow: there is no way to remove a signature once uploaded, and no
  obvious way for an admin to update a user from the user management list.

The profile page must be rebuilt to match the "Profil Page" frame
(`j31QGi`) in the Pencil document `pencil-new.pen`, while keeping the
project's animate-ui/shadcn component system: the design contributes
**concept and layout only**, never colors or components.

## Goals

1. Profile page renders as a single sheet matching the Pencil frame:
   identity header (photo + name + role·team + NIP on the right), a
   definition list (Nama, NIP, Email, Tim, Telepon, Jabatan,
   Pangkat/Golongan), two side-by-side media sections (profile photo,
   signature — each with preview, upload, and photo-delete), and a footer
   action row.
2. View-then-edit flow (owner decision, option 1): all rows render as
   static text. Clicking "Perbarui Profil" switches only the self-editable
   fields (Telepon, Pangkat/Golongan) into inputs; the footer switches to
   `[Simpan Perubahan] [Batal]`. "Batal" restores the last server state.
3. Self-editable data is exactly: phone, rank, profile photo, signature.
   Jabatan becomes admin-only: `PUT /profile` rejects `position` with 422
   instead of silently ignoring it, so a stale client cannot believe a
   change succeeded.
4. Signature can be deleted (`DELETE /profile/signature`), following the
   existing `deletePhoto` safety pattern (pointer null committed first,
   file removed after commit).
5. User management list's existing "Aksi" column (today a bare Hapus
   button, gated `user.delete`) becomes a dropdown menu (Perbarui / Hapus),
   consistent with TeamsPage's action dropdown, with the column visible
   when the viewer holds `user.update` **or** `user.delete`; the existing
   name-link-to-edit stays.
6. OpenAPI contract documents both changes and bumps the version, with the
   contract-test version pin updated in the same change.

## Non-goals

- Users editing name, NIP, email, team, or jabatan (admin-only, no audit
  log in this iteration).
- Any change to PDF export behavior (SignatureGuard semantics untouched).
- Redesigning the user management page beyond the action column.
- Replicating Pencil colors/typography — the design frame is a layout
  reference only.

## Anti-goals

- Silently dropping unknown/forbidden fields on `PUT /profile` — a stale
  client must see the contract change, not a fake success.
- Bypassing the existing private-media safety patterns (pointer-then-file,
  containment checks, scoped paths).

## Constraints

- Backend: Laravel 12, domain controllers in `app/Domains/*/Http`,
  form requests per endpoint, `ApiResponse` envelope.
- Frontend: React SPA + Redux Toolkit; components from
  `resources/js/components/ui` (animate-ui); tests in vitest
  (`ProfilePage.test.tsx` currently pins the save contract).
- Contract: `postman/specs/openapi.yaml` v6.17.8, pinned in
  `tests/Feature/Http/OpenApiProfilePhotoContractTest.php`.
- Storage: signature and photo live on the private `local` disk; reads go
  through authorized endpoints only.
- Signature is load-bearing for PDF export: `SignatureGuard` blocks PDF
  export for involved users without a signature file. Deleting a signature
  re-exposes that guard — acceptable and intended (the user re-uploads to
  export again).

## Approaches considered

1. **Single sheet toggle (chosen).** One "Perbarui Profil" action flips the
   editable rows to inputs; one submit; matches the design's single footer
   action. Trade-off: a user wanting to change only one field still sees
   both editable — accepted, the form is two fields.
2. **Per-row edit toggles.** More granular, but multiple requests, small
   touch targets, and contradicts the design's single footer. Rejected.
3. **Dialog-based editing.** Sheet stays static but adds a visual layer the
   design does not have and separates editing from the identity being
   viewed. Rejected.

For the user management action column: dropdown menu (chosen, consistent
with TeamsPage) vs. plain buttons per row (rejected: inconsistent, wider
rows) vs. keeping only the name-link (rejected: every mutation buried on
the detail page, no discoverable update affordance).

## Decided how-it-works

### Backend — `PUT /profile` (UpdateProfileRequest, ProfileController)

- Rules become `phone` + `rank` only.
- `position` is rejected by key presence (including an explicit `null`):
  present → 422 with a domain message stating jabatan is administered by
  an admin. This is an explicit guard, not a side effect of `$request->only()`.
- OpenAPI `UpdateProfileRequest` schema drops `position`; the `PUT /profile`
  op documents the new 422. Version bumps to **6.18.0** (breaking removal)
  with a `**v6.18.0 — …**` changelog block at the top of
  `info.description`; the contract-test version pin moves with it.

### Backend — `DELETE /profile/signature` (new)

- Route under the existing profile group; controller method
  `deleteSignature` mirroring `deletePhoto`: commit
  `signature_path = null` in a transaction first; on failure log and
  rethrow. After commit, re-check the pointer — signature files use a fixed
  `signatures/{id}.png` name, so a delete racing a re-upload must not
  unlink the new bytes. Delete only when the pointer is still null, using
  `SignaturePath` containment checks (tampered paths are logged, never
  erased — same policy as `UserController::erasePrivateMedia`).
- Idempotent: 200 with `{signature_url: null}` whether or not a signature
  existed.
- Response schema is a new delete-specific schema (upload response keeps
  its required non-null `signature_url`).

### Frontend — ProfilePage rebuild

- Layout per Pencil frame: header (avatar, name, role · team, NIP right),
  separator, definition rows (label column fixed width per frame's 160px
  label column), two-column media section (stacks on narrow widths), footer
  with "Perbarui Profil".
- Edit mode: Telepon and Pangkat/Golongan rows render `Input`; footer shows
  "Simpan Perubahan" + "Batal". Cancel restores server values and exits
  edit mode without a request.
- Save sends only `phone`/`rank` (empty string → `null`), keeps the
  existing per-field 422 → `FieldError` mapping and toast discipline.
- Photo and signature sections keep their current behavior and tests'
  contracts (upload, preview via authorized object URL, photo delete);
  signature gains a "Hapus tanda tangan" button calling the new endpoint,
  hidden when no signature exists (mirrors the photo-delete visibility).
- All components from `resources/js/components/ui` (Card, Field, Input,
  Button, FileInput, Separator); no new dependencies.

### Frontend — UsersPage action column

- Modifies the existing "Aksi" column rather than adding one: header and
  cell render when the viewer holds `user.update` or `user.delete`.
- Cell: ghost icon dropdown (`DropdownMenu modal={false}`, `align="end"`)
  with "Perbarui" (navigate to `/admin/users/{id}/edit`, gated
  `user.update`) and "Hapus" (existing delete dialog, gated `user.delete`).
  Both items render only when their permission is held.
- Keep the name-link navigation for keyboard reachability (existing test
  pins it).
- UsersPage tests: extend for the dropdown actions and their gates.

### Contract & types

- `resources/js/api/types.ts`: `UpdateProfileRequest` drops `position`;
  add `deleteSignature()` to `resources/js/api/profile.ts`.
- Fixture updates in `profile.test.ts` / `ProfilePage.test.tsx` follow in
  the same tasks (position removal touches existing save-flow tests).

## Left to the builder

- Exact responsive breakpoint where the two media columns stack.
- Whether the identity header reuses the existing `Avatar` component
  (preferred) or a plain `img` circle — builder's call within animate-ui.
- Test naming and file organization for the new backend feature tests
  (suggest `tests/Feature/Organization/ProfileUpdateTest.php` and
  `SignatureDeletionTest.php`, following `SignatureUploadTest` patterns).
- Exact Indonesian microcopy for hints under media sections (keep the
  existing format-rule descriptions).
