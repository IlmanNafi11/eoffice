# Capability Map: API Hardening & Audit Closeout (eoffice)

> Source intent: `docs/intent/api-hardening-closeout.md` (confirmed 2026-10-28).
> Consumer: SPA repo ini (belum diimplementasi) → breaking change pada kontrak
> API diperbolehkan penuh. Tidak ada shim kompatibilitas mundur.

| Module id | Responsibility | Depends on | Status |
|---|---|---|---|
| dead-code | Hapus semua simbol mati terkonfirmasi (A1–A11): interface CRUD tak terpakai, `Roles::` mati, `Setting::flushCache`, `BroadcastServiceProvider`+`channels.php`, relasi inverse, `SpikeController`+views spike, middleware alias mati, `welcome.blade.php` | — | **CLOSED 2026-10-28** (8 tasks, `3506587`…`a2537fa`; scope grew A12–A16: middleware alias, spike/welcome, inverse relations, `config/change-mgmt.php`, env scaffold) |
| error-contract | `Handler::render()` + mapping exception (404 generik tanpa FQCN, 422 seragam, 422/409 transisi invalid, 500 aman); `Authenticate` → 401; SecurityHeaders pada respons error; log trace utuh; `APP_DEBUG=false` di `.env.example`/compose | envelope | **CLOSED 2026-10-29** (10 tasks, `8b75af1`; see closure log) |
| envelope | Helper respon terpusat (`ok`/`created`/`deleted`/`fail`); satu standar `{success, data, message, meta}` di SEMUA endpoint; 204 DELETE; satu bentuk `meta` + clamp `per_page`; binding `int $id` → route-model binding sungguhan | — | **CLOSED 2026-10-29** (6 tasks, `6ba6dd5`…`907d618`; see closure log) |
| authorization-consistency | Self-approval → 403 (+ update `SegregationOfDutiesTest`); urutan guard seragam (existence → access → state); permission bermakna verb: tambah `*.delete` untuk sub-resource, permission untuk `submit`/`revise`/`attachments`, hapus 11 permission seed mati, least-privilege untuk `GET /teams` + `session-config` | envelope | **CLOSED 2026-10-29** (8 tasks, `bf7827e`…`5002f8e`; see closure log) |
| dedup-state | DRY + SOLID domain: trait `EnsuresSameField`, `decide()` paket, base state machine, scope `visibleTo($actor)` di repo, pindah transisi invalid ke exception domain (H1) | envelope, error-contract, authorization-consistency | **CLOSED 2026-10-29** (5 tasks, `68a9ecd`…`c51e29f`; spec §5 was already satisfied by error-contract — receipt-only, no code) |
| dedup-http | DRY + SOLID HTTP: satu resource user (hapus drift `FormatsUserPayload` vs `UserResource`), resolusi signature/PDF ke service, pecah `ChangePackageController`/`ReportController` gemuk, `verification_token` keluar dari resource | envelope, authorization-consistency | **CLOSED 2026-10-30** (7 tasks, `d929aec`…`8f5c107`; 521 tests / 1616 assertions green, Pint clean) |
| query-hygiene | N+1 & query: import user preload+batch, `Setting::prime()`, `withCount` untuk list, upsert/batch insert, `user.team.field` eager-load | envelope, dedup-http | **CLOSED 2026-10-30** (7 tasks, `1549713`…`8841f1d`; 530 tests / 1641 assertions green, Pint clean) |

**Build order:**

```
dead-code  ─────────────┐
envelope ──→ error-contract ──→ dedup-state ──┐
envelope ──→ authorization-consistency ───────┼──→ dedup-http ──→ query-hygiene
```

Alasan urutan: `dead-code` dan `envelope` tak bergantung siapa pun dan mengubah
permukaan paling banyak → dikerjakan lebih dulu agar modul berikutnya tidak
merapikan kode yang akan hilang. `error-contract` mendahului `dedup-state`
karena mapping `DomainException` menentukan bentuk catch yang tersisa. `dedup-http`
setelah authorization karena pemecahan controller menyentuh guard. `query-hygiene`
terakhir karena menyentuh repo/resource hasil refactor, bukan sebaliknya.

**Catatan skema:** Tidak ada migrasi skema apa pun. Permission baru
(`*.delete`, `wfh.report.submit`, dsb.) adalah data seeder, bukan DDL.

## Closure log

| Date | Module | Findings closed | Evidence |
|---|---|---|---|
| 2026-10-28 | `dead-code` | A1–A16 | 8 commits (`3506587`…`a2537fa`); 347 tests / 998 assertions green, Pint clean |
| 2026-10-29 | `envelope` | T1–T6 + checkpoint | 6 commits (`6ba6dd5`…`907d618`); 423 tests / 1210 assertions green, Pint clean; `response()->json(` = 0 outside `ApiResponse.php`; clamp 1..100, DELETE→204, settings 404 verified. Checkpoint-day fix `cdd8486`: Dockerfile GD lacked JPEG (`imagejpeg` undefined → 17 upload-test failures) — rebuilt with `--with-jpeg --with-freetype` |
| 2026-10-29 | `error-contract` | T1–T10 | 1 commit `8b75af1`; 457 tests / 1395 assertions green, Pint clean (238 files). `ApiException` + `Handler::render()` mapping (401/403/404/405/422/429/500, generic messages, no FQCN/id leaks); `Authenticate` → 401 JSON; `transitionPackage`/`reorderActivities`/settings-404 → `ApiException` 422/404; user-import split (validation/reader → 422, infra rethrow → 500); SecurityHeaders via `RequestHandled` listener (RED-proven for pre-middleware exceptions); `APP_DEBUG=false` templates; `Route::pattern('id')` → non-numeric `/changes/{id}` 404 |
| 2026-10-29 | `authorization-consistency` | T1–T8 | 8 commits (`bf7827e`…`5002f8e`); 481 tests / 1474 assertions green, Pint clean (host toolchain: PHP 8.4 + vendor present; Docker fallback unused). Self-approval → 403 both verbs w/ canonical guard order (404 precedes 403/422, proven by GuardOrderTest); per-action guard-order audit table (Task 3, no deviation in WFH/admin controllers); 3 new delete perms seeded+assigned to 4 roles, 7 route permission swaps wired (RoutePermissionContractTest, 7 tests); `/teams` scoped to own bidang (admin/`user.manage` see all; `wfh.monitoring.view` explicitly NOT a see-all gate — decision in spec); dead perms `field.manage`/`team.manage` deleted, comm remainder = 4 justified `change.implementation.*`; Task-7 found reject route inherited approve's permission — split (c2ccb80). Spec Q2 clarification committed as `5002f8e` |
| 2026-10-29 | `dedup-state` | T1–T5 | 4 commits (`68a9ecd`…`c51e29f`); 496 tests / 1521 assertions green, Pint clean (host toolchain: PHP 8.4.27 + vendor present). Same-field guard duplicated in 2 controllers → trait `EnsuresSameField` (keeps `?JsonResponse` contract, D2); package visibility duplicated as SQL scope + PHP predicate → one `applyVisibilityScope()` backing `paginatePackages` + new `packageVisibleTo()` (D3; index-vs-show consistency test); approve/reject duplicated ±50 lines → `ChangePackageDecision::decide()` guarding in **shipped** order (pending 422 → access 403 → self 403, D1 — spec's aspirational order overridden by code); twin WFH/team state machines → trait `TransitionsReportState` (`supervisor_id` difference passed as `$extra`, D5). Spec §5 already satisfied (`transitionPackage` throws `ApiException` 422 from error-contract `8b75af1`) — Task 5 was receipt-only. Behavior-frozen: `git diff 68a9ecd^..HEAD -- tests/` = zero removed lines (386 insertions only), no status/message/guard-order change. Spec AC 4 corrected from "1 hit" to 2 (`ChangePackageController::submit` hit is a different domain, out of scope) — plan finding 5. Human review approved 2026-10-29 |
| 2026-10-30 | `dedup-http` | T1–T7 | 7 commits (`d929aec`…`8f5c107`); 521 tests / 1616 assertions green, Pint clean (host toolchain: PHP 8.4 + vendor). One user shape: `UserResource` extended with `signature_url`/`must_change_password`/`permissions` (`getAllPermissions()`)/`team.leader`, `direct_permissions` dropped, `FormatsUserPayload` deleted (`UserPayloadContractTest` locks 14 shared keys across `/auth/me` + `/admin/users/{id}`). `verification_token` removed from `WfhReportResource`; `ReportResourceTest` inverted to exclusion (the only modified test assertions — spec-authorized §2) + admin-list exclusion. 5 `public_path('storage/` sites → `SignaturePath::resolve()/exists()` (grep = 1 hit). PDF view-data → `WfhReportPdfData` + `ChangePackagePdfData` with capture tests locking view key sets. `ClampsPerPage` trait (4 controllers) + `DefaultPassword` service (2 sites). Line targets: `ReportPdfController` 100<120, `ChangeManagementPdfController` 96<120, `ChangePackageController` 246<250, `UserController` 148<150. Spec §4 `RespondsWithReports` skipped (one consumer — premature abstraction, plan Open Question 1 approved); §5 receipt-only. Human review approved 2026-10-30 |
| 2026-10-30 | `query-hygiene` | T1–T7 | 7 commits (`1549713`…`8841f1d`); 530 tests / 1641 assertions green, Pint clean (host toolchain: PHP 8.4 + vendor). AC receipts measured, not estimated: AC1 import 2 rows total 16/insert 4 vs 6 rows total 24/insert 12 → **delta 8 = delta 8** (per-row nip/email/team lookups gone; the receipt only reproduces with `SettingsSeeder` in `setUp()` — without it per-row `Setting::get()` misses inflate the delta and mimic a regression); AC2 settings index = **1** `select`; AC3 report list = **0** standalone activity/link row `select`s, `whenCounted()` keeps the resource from re-creating the N+1; AC4 reorder = **1** `CASE`-based UPDATE; AC5 personal PDF + approval path = **0** lazy `fields … limit 1` (probe showed 4 lazy reads — `users`, `teams` ×2, `fields` — before the fix), `user.team.field` joined `REPORT_RELATIONS` and `EnsuresSameField` eager-loads the actor chain once for all four guard call-sites; AC6 4 attachments = **1** `insert()`. Deviation recorded in plan: SPEC §6's `ReportController:57` is stale — current site is `adminIndex:58`, and the site set was verified by grep rather than line number. SPEC §7 left as-is (YAGNI, out of scope by the spec itself). Every query-count predicate proven non-vacuous by RED-first and by the fix flipping the same assertion to GREEN. Human review approved 2026-10-30 |

## Capability Map: Backend Issues #1 & #2 (2026-11-02)

> Disetujui 2026-11-02 via spec-driven-development (Phase 0). Sumber: GitHub
> issues [IlmanNafi11/eoffice#1](https://github.com/IlmanNafi11/eoffice/issues/1)
> & [#2](https://github.com/IlmanNafi11/eoffice/issues/2), branch `features/backend`.
> Intent: `docs/intent/backend-qr-spa-and-evaluator-picker.md`.

| Module id | Responsibility | Depends on | Status |
|---|---|---|---|
| qr-spa-redirect | URL QR PDF mengarah ke SPA `/verify/{token}` + redirect `/api/verify/{token}` (`Accept: text/html`) ke SPA; JSON API tak berubah | — | **CLOSED 2026-11-02** (`459bb4b`, `d02d001` + OpenAPI/CHANGELOG) |
| field-user-picker | `GET /api/users` non-admin di-scope bidang + `is_active`, respons `UserResource`; OpenAPI + test | — | **CLOSED 2026-11-02** (`bd10c7e[amended]`, `1cd977e`; 9 test RED→GREEN) |

**Build order:** `qr-spa-redirect` → `field-user-picker`. Tanpa ketergantungan
teknis — urutan hanyalah konvensi commit (#2 dulu, paling kecil). Konsumen
berbeda (PDF cetak vs SPA change-package); acceptance criteria diverifikasi
terpisah. Spec: `SPEC-qr-spa-redirect.md`, `SPEC-field-user-picker.md`.

## Closure log (Backend Issues #1 & #2)

| Date | Module | Findings closed | Evidence |
|---|---|---|---|
| 2026-11-02 | `qr-spa-redirect` | issue #2 | 2 commits (`459bb4b`, `d02d001`); unit URL RED→GREEN (`/verify/{token}`, bersih tanpa `/api/verify`); 3 test fitur (302 hanya text/html, JSON utuh, path tetap di-throttle); OpenAPI v6.7.0 response 302; CHANGELOG. Full suite 743/2327 hijau, Pint clean |
| 2026-11-02 | `field-user-picker` | issue #1 | `GET /api/users` pola scoping `/teams` (admin/`user.manage` semua + `?field_id=`, non-admin bidang sendiri, `is_active` di semua jalur, tanpa tim → kosong); repo `listActiveForField` eager-load anti-N+1; 9 test RED 404→GREEN (termasuk 1 query-flat pola `AdminUserListQueryCountTest`); OpenAPI `operationId: listUsersForPicker` + schema; CHANGELOG. Full suite 743/2327, Pint clean |

## Capability Map: Dashboard Beranda (2026-11-24)

> Spec: `SPEC-dashboard.md` (approved 2026-11-24; dipindah dari `SPEC.md` saat
> spec team-reports-detail-filter-theme mengambil alih nama root; root `SPEC.md`
> kini = WFH UX remediation + QR cut-off, 2026-11-28). Plan: `tasks/plan.md` (T1–T8).
> Peta modul lengkap: `CAPABILITY-MAP-dashboard.md`.

| Module id | Responsibility | Depends on | Status |
|---|---|---|---|
| `dashboard` | Beranda `/` per-permission: `GET /api/dashboard` + halaman SPA; seksi `today` (me + scope), `queue`, `trend` 14 hari kerja, `attention` maks 5 < 60%, dikirim hanya bila peminta berhak | — | **IMPLEMENTED 2026-11-24** (T1–T8, `cb841b0`…`f865e68`; backend `tests/Feature/Dashboard` 31 passed, FE suite + typecheck + build hijau, smoke browser 4 role; closeout menunggu review human) |

## Capability Map: WFH UX Remediation + QR Cut-off (2026-11-28)

> Spec: `SPEC-wfh-ux-remediation.md` (approved + CLOSED 2026-11-28; semula root
> `SPEC.md`, dipindah saat spec Organization Management mengambil alih root).
> Plan: `tasks/plan.md` (T1–T9).
> Intent: `docs/superpowers/specs/2026-11-28-wfh-ux-remediation-design.md`.

| Module id | Responsibility | Depends on | Status |
|---|---|---|---|
| `wfh-qr-cutoff` | Penghapusan total fitur QR/verifikasi dokumen (service, token 3 tabel, endpoint, SPA, blok PDF, dependency) | — | **CLOSED 2026-11-28** (T1–T3, `38dd030`…`9cc3e82` + drop `bacon/bacon-qr-code`; guard test `QrVerificationRemovalTest` + `verification-removal.test.ts`; full suite hijau, review human approved) |
| `wfh-correction-prefill` | Satu laporan non-rejected per (user, tanggal) di level DB + copy prefill kegiatan/absensi dari rejected + pesan tanggal terkunci | `wfh-qr-cutoff` | **CLOSED 2026-11-28** (T4–T6, `d91d88d`…`9fe3a00`; `UniqueActiveDraftTest` + `RejectedReportCorrectionTest` + `ReportStoreUpdateTest` hijau; WFH suite 306 passed / 866 assertions, Pint clean, review human approved) |
| `wfh-report-actions` | Shortcut "Buat Laporan Perbaikan" di detail rejected + kolom Aksi dropdown opt-in di list personal | `wfh-correction-prefill` | **CLOSED 2026-11-28** (T7–T8, `2ddf716`, `f279ebe`; `WfhReportDetailPage.test.tsx` + `WfhReportsPage.test.tsx` + `report-row.test.tsx` hijau, typecheck + build bersih, smoke browser alur koreksi, review human approved) |

## Capability Map: Organization Management (2026-11-28)

> Spec: `SPEC-organization-management.md` (approved + CLOSED 2026-11-28; semula
> root `SPEC.md`, dipindah saat spec PDF Image Performance mengambil alih root).
> Intent: `docs/superpowers/specs/2026-11-28-organization-management-design.md`.

| Module id | Responsibility | Depends on | Status |
|---|---|---|---|
| `organization-management` | Admin self-service Organisasi: rename bidang + kepala bidang (`GET/PUT /api/admin/organization/field`), CRUD tim soft delete (`/api/admin/organization/teams*`), keanggotaan tim bulk move (`.../members*`), super menu sidebar + halaman Bidang/Tim/Detail Tim, picker admin melihat user tanpa tim | — | **CLOSED 2026-11-28** (T1–T14, `18b7036`…`f2aabd8`; backend 1006 passed + Pint + typecheck + build + OpenAPI v6.12.0 hijau; smoke browser alur tim end-to-end dengan arsip WFH utuh; `npm test` penuh merah dari pre-existing Change Package red + flake load/timezone — triage rerun solo + baseline worktree, bukan regresi modul; review human closeout pending) |

## Capability Map: PDF Image Performance (2026-11-28)

> Spec: `SPEC-pdf-image-performance.md` (approved + CLOSED 2026-11-28; dipindah
> dari root saat spec `sort-by` mengambil alih root pada 2026-11-29). Plan:
> `tasks/plan.md` (T1–T6, sengaja tidak diarsipkan). Design:
> `docs/superpowers/specs/2026-11-28-pdf-image-performance-design.md`.

| Module id | Responsibility | Depends on | Status |
|---|---|---|---|
| `pdf-image-performance` | Resize foto presensi ≤600 px di dua jalur upload + command `media:resize-attendance` untuk data lama; trim tanda tangan full-resolution (grid scan 4px dibatalkan karena kehilangan konten); format sumber tetap dijaga termasuk alpha PNG | — | **CLOSED 2026-11-28** (T1–T5 `ed58b41`…`f22b348` + closeout temuan ship review #26; `PERF-LEDGER.md` dan `SPEC-pdf-image-performance.md` diperbarui; migration command dibatasi `attendances/`, chunked, dan isolasi error; pixel bomb ditolak 422) |

## Closure log (PDF Image Performance)

| Date | Module | Findings closed | Evidence |
|---|---|---|---|
| 2026-11-28 | `pdf-image-performance` | Temuan ship review #26: trim grid scan kehilangan stroke off-grid, alpha PNG hilang saat resize, command menimpa path di luar `attendances/`, pixel bomb menggagalkan batch, dua test vacuous, klaim ledger tidak akurat | `ImageSignatureServiceTest` (off-grid dot RED→GREEN), `AttendancePhotoResizeTest` (alpha/corrupt/no-op/boundary), `ResizeAttendancePhotosTest` (scope/isolasi/dry-run), `ReportStoreUpdateTest` + `ReportAttendanceSubResourceTest` (422 pixel bomb, multi-sesi, orphan), `AdminUserListQueryCountTest` (non-vacuous), `DashboardPage.test.tsx` (lazy boundary); lockfile tak berubah, tanpa migration/env baru |

## Capability Map: Sort By (2026-11-29)

> Spec: `SPEC-sort-by.md` (approved + CLOSED 2026-11-29; semula root `SPEC.md`,
> dipindah saat initiative `profile-photo` + `webp-evaluation` mengambil alih
> root). Plan: `docs/superpowers/plans/2026-11-29-sort-by.md` (T1–T12). Design:
> `docs/superpowers/specs/2026-11-29-sort-by-design.md`.

| Module id | Responsibility | Depends on | Status |
|---|---|---|---|
| `sort-by` | Sort server-side lintas tujuh endpoint daftar (WFH pribadi, monitoring admin, laporan tim, paket perubahan, admin users, admin teams, anggota tim) via param `sort`/`direction` dengan whitelist per endpoint, fallback diam ke default, tie-breaker `id`; UI header sortable dengan reset halaman 1 | — | **CLOSED 2026-11-29** (T1–T16, `cab9d0b`…; trait `SortsLists` + `safeOrder` defense-in-depth + test unit, 5 test feature sort per endpoint, komponen `SortableTh` + wiring 7 halaman, smoke browser per halaman hijau, kontrak OpenAPI v6.16.0 + guard test `SortByContractTest` 8 operasi; gate penuh tercatat di Checkpoint D) |

**Build order:** satu modul, urutan T1–T12 di plan (trait → backend per endpoint → API client → komponen header → wiring halaman → kontrak).

## Capability Map: Monitoring WFH Dashboard (2026-11-29)

> Spec: `SPEC-wfh-monitoring-dashboard.md` (approved 2026-11-29; root
> `SPEC.md` saat implementasi, dipindah saat closeout 2026-11-30).
> Plan: `tasks/plan.md` (T1–T10). Design:
> `docs/superpowers/specs/2026-11-29-wfh-monitoring-dashboard-design.md`.

| Module id | Responsibility | Depends on | Status |
|---|---|---|---|
| `wfh-monitoring-dashboard` | Tab "Papan Harian" Monitoring WFH dibangun ulang sesuai desain Pencil: `GET /admin/wfh/monitoring` diperkaya (`teams`, `stats`, `trend`, `trend_delta`, `attention_total`; kepatuhan = laporan tersubmit, user aktif saja), endpoint `POST /admin/wfh/remind` (guard scope + audiens all-or-nothing, audit `wfh_reminder_sends`, email reason-free), komponen dashboard per kartu + komposisi board, Laporan Terbaru + hand-off "Lihat semua" | `wfh-reports`, `sort-by` | **CLOSED 2026-11-30** (T1–T10, `df89cbc`…; OpenAPI v6.17.0; backend monitoring + remind + cron hijau, Pint clean; FE 54 test komponen/halaman hijau, tsc + build bersih; smoke browser admin + kepala tim tercatat di commit closeout) |

**Build order:** T1 endpoint diperkaya → T2 remind endpoint → T3 kontrak
OpenAPI v6.17.0 + tipe + client → T4 slice → T5–T8 komponen (paralel-able) →
T9 komposisi board → T10 closeout.

## Closure log (Monitoring WFH Dashboard)

| Date | Module | Findings closed | Evidence |
|---|---|---|---|
| 2026-11-30 | `wfh-monitoring-dashboard` | Checkpoint A/B/C review human approved 2026-11-30; triase vitest penuh: 2 timezone activities-editor, 1 ResizeAttendancePhotos, 3 ChangePackageForm pre-existing (semua hijau solo) | `WfhMonitoringTest`, `WfhRemindEndpointTest`, `WfhReminderCommandTest`, `wfh-monitoring.test.ts`, `wfhMonitoringSlice.test.ts`, 6 test komponen monitoring, `MonitoringPage.test.tsx` (28); gate penuh + smoke di commit closeout |
| 2026-11-30 | `wfh-monitoring-dashboard` | Ship review #35: `sent` dari `ON CONFLICT ... RETURNING` (cap per-penerima benar tertutup pada race parsial), test race mematerialisasi baris pemenang, docblock interface diperbaiki, klaim H2 dikoreksi, `team_id` `exists`, cron `Cache::lock`, delta satu query, payload monitoring tanpa PII (OpenAPI v6.17.5) | `WfhRemindEndpointTest` (+ pin repositori RETURNING), `WfhMonitoringTest`, `WfhReminderCommandTest`, `utils.test.ts`, `wfhMonitoringSlice.test.ts`, `MonitoringPage.test.tsx`; gate penuh + Pint + tsc + build hijau |
| 2026-11-30 | `wfh-monitoring-dashboard` | Ship review #36 closeout: cron single-flight pindah ke klaim atomik `wfh_reminder_dispatches` (menggantikan `Cache::lock` ber-TTL), oracle eksistensi `team_id` ditutup (drop `exists:teams,id`), guard regresi PII payload dipin di respons, asersi identitas penerima pada race parsial, dependency 0 advisory (framework 12.74.0, http-foundation 7.4.25, yaml 8.1.13) | `WfhReminderCommandTest` (+ `test_skips_audience_when_another_run_holds_the_claim` — dikoreksi #37: vacuous, hanya mem-pin loser sekuensial), `WfhMonitoringTest` (+ guard PII & `team_id`, mutation-verified), `WfhRemindEndpointTest` (+ identitas penerima), `composer audit`/`npm audit` nol; gate penuh hijau |
| 2026-12-01 | `wfh-monitoring-dashboard` | Ship review #37 closeout: (1) klaim cron diberi siklus hidup penuh — `completed_at` (migration baru) membedakan hari selesai vs klaim yatim, klaim yatim dari crash diambil alih via compare-and-swap pada `dispatched_at` (bound 15 menit), release/complete token-scoped, klaim SQL dipindah ke `WfhRepositoryInterface::claimDispatchDate` (hapus duplikasi raw SQL di command); (2) test race klaim lama terbukti vacuous (15/15 hijau di kode lama) diganti test double yang mematerialisasi klaim konkuren DI TENGAH `handle()`, mutation-verified gagal di kode lama; (3) oracle `team_id` di `ReportController::adminIndex` ditutup (sisa terakhir `exists:teams,id`); (4) oracle user-id di remind diseragamkan — semua penolakan guard 422 dengan satu pesan (sebelumnya 403 luar-cakupan vs 422 tidak-ditemukan vs 422 tidak-aktif); (5) branch `team_id` eksplisit di-role-gate KB/KT sesuai docblock; (6) OpenAPI 6.17.6 | `WfhReminderCommandTest` (+5 test, mutation-verified), `WfhMonitoringTest` (+2), `WfhRemindEndpointTest` (+2, 3 ditulis ulang), `AdminReportFilterValidationTest` (+1, provider diperluas), migration `2026_12_01_000001` |
| 2026-12-01 | `wfh-monitoring-dashboard` | Ship review #38 closeout: (1) dua blocker kontrak OpenAPI ditutup — blok `403`/`422` remind kini dokumentasikan semantik v6.17.6 (403 hanya permission/scope level-aktor, 422 satu pesan seragam) dan docblock `team_id` monitoring dokumentasikan role gate fail-closed; version 6.17.7, tanpa perubahan perilaku endpoint; (2) wording "jatuh ke cakupan timnya sendiri" dikoreksi di CHANGELOG, docblock trait, dan komentar test — aktor non-KB/KT menjawab 403 untuk setiap `team_id` eksplisit, papan tim sendiri = jalur tanpa filter; (3) gap test ditutup — race dua reclaimer klaim yatim (mutan untuk refactor read-then-update), batas 15 menit persis (strict `<`), `completed_at` pada audiens kosong, uniformity non-admin di `/admin/wfh/reports`, papan tim sendiri positif untuk staf, pin unique index `wfh_reminder_dispatches.dispatch_date`, guard kontrak `ShouldQueue` (dasar rasional bound 15 menit); (4) `rejectionFor` mati di-inline ke call-site, `clone` redundan dihapus; (5) temuan C2 (sembunyikan dropdown Tim untuk non-KB/KT) gugur saat verifikasi — dropdown hanya mengirim `team_id` ke `/admin/wfh/reports` (field-scoped, tanpa role gate), board menerima `date` saja | `WfhReminderCommandTest` (+3: race CAS, batas, `completed_at`), `WfhMonitoringTest` (+1 positif, komentar dikoreksi), `AdminReportFilterValidationTest` (+1 non-admin), `WfhReminderInfrastructureTest` (+2: index, `ShouldQueue`), `OpenApiProfilePhotoContractTest` (versi 6.17.7); `php artisan test` 1298 hijau / 1 skipped, Pint bersih, tsc bersih, build exit 0, vitest 3 pre-existing (DashboardPage TrendChart ×1, ChangePackageFormPage ×2 — hijau solo) |
| 2026-12-02 | `wfh-monitoring-dashboard` | Ship review #39 closeout: (1) payload monitoring dipersempit — roster `not_checked_in` dihapus dari respons (kartu hanya memakai angka `stats.not_checked_in`), menghapus satu query tak-terbatas + daftar nama+tim yang tidak pernah dirender; OpenAPI v6.17.8; (2) `POST /admin/wfh/remind` — `date` masa depan ditolak 422 (`before_or_equal:today`) dan `user_ids.*` dibatasi 1..2147483647 sehingga id di luar jangkauan menjawab 422, bukan 22003 dari PostgreSQL; (3) dialog reminder — seleksi klien dibatasi 100 penerima (sama dengan batas server) dengan peringatan terlihat, dan `sent=0` kini menampilkan pesan "sudah diingatkan" alih-alih "0 pengingat terkirim"; (4) navigasi tanggal — `maxDate` di picker, tombol hari berikutnya disabled, "Hari ini" dibaca ulang saat diklik; (5) `completed_at` diisi waktu selesai sebenarnya, bukan token klaim | `WfhMonitoringTest` (konten filter tim), `WfhRemindEndpointTest` (oracle id in-range int4), `WfhReminderCommandTest`, `SettingTest` (isolasi cache statis), `wfh-monitoring.test.ts` (pin field enriched), `attention-dialog.test.tsx` (sent=0), `date-navigation.test.tsx`, `team-compliance-card.test.tsx` (invariant segmen), `MonitoringPage.test.tsx` (respons recent basi); backend WFH 418 passed, FE suite hijau, tsc + Pint bersih |

## Capability Map: Foto Profil + Evaluasi WebP (2026-11-29)

> Spec: `SPEC.md` root (approved, menggantikan `SPEC-pdf-image-performance.md`).
> Plan: `tasks/plan.md` (T1–T11, tidak diarsipkan). Design:
> `docs/superpowers/specs/2026-11-29-profile-photo-and-webp-research-design.md`.

| Module id | Responsibility | Depends on | Status |
|---|---|---|---|
| `profile-photo` | Foto profil opsional: unggah/ganti/hapus, penyimpanan privat, streaming ber-otorisasi, `photo_url` di `UserResource`, kartu profil dan avatar header dengan fallback inisial | — | **CLOSED 2026-11-29** (T1–T9 + T11 + closeout ship #29/#30; OpenAPI v6.15.2; PHPUnit + Pint + typecheck + build hijau; review human final DISETUJUI 2026-11-29) |
| `webp-evaluation` | Riset terukur WebP vs format sumber pada empat fixture sintetis; rekomendasi APLIKASIKAN/JANGAN tanpa mengubah jalur produksi | — | **CLOSED 2026-11-29** (T10 `8679437`; `WEBP-RESEARCH.md` + `PERF-LEDGER.md`, verdict JANGAN; probe dihapus; review human rekomendasi DISETUJUI 2026-11-29) |

## Closure log (Foto Profil + Evaluasi WebP)

| Date | Module | Findings closed | Evidence |
|---|---|---|---|
| 2026-11-29 | `profile-photo`, `webp-evaluation` | T1–T11; review human final dan rekomendasi WebP DISETUJUI 2026-11-29 | `PHPUnit` 1109 tests/3531 assertions OK (2 deprecations) + `pint --test` clean, `npm test` 957/959 (2 pre-existing flake, 42/42 isolate) + `npm run typecheck` + `npm run build`, smoke browser unggah 256 px → hapus → fallback inisial; `d74f62c` |
| 2026-11-29 | `profile-photo` (ship review #29/#30) | 3 blocker PR #4 + 8 temuan baru: global `InvalidArgumentException`→422 bocor internals, 422 tanpa `errors.photo`, throttle memakai bucket `api`, `deletePhoto` dangling pointer, stream sibling-directory, MIME dari ekstensi, pointer media soft-deleted tidak dikosongkan, prune tanpa `--dry-run`/grace/filter | `Ship30RegressionTest`, `Ship30ReadPathTest`, `Ship30RetentionTest`, `ErrorContractTest`, `ProfilePhotoFailureTest`, `ProfilePhotoUploadTest`, `ProfilePhotoAccessTest`, `ProfilePhotoPruneCommandTest`, `RouteModelBindingContractTest`, `use-authorized-image-object-url.test.ts`, `ProfilePage.test.tsx`; OpenAPI v6.15.2 |
| 2026-11-29 | `profile-photo` (ship review #31) | symlink sibling di dalam disk privat (baca/hapus/erasure), SOF JPEG terpotong diterima structural check, test double-submit FE vacuous, plus rekomendasi: grace prune, jadwal harian, pixel-bomb byte lengkap, eksklusi bucket POST-only, fallback MIME GIF | `ProfilePhotoPathTest`, `Ship30ReadPathTest`, `ProfilePhotoFailureTest`, `UserPhotoErasureTest`, `ImageStructureTest`, `ProfilePhotoUploadTest`, `ProfilePhotoPruneCommandTest`, `ProfilePhotoScheduleTest`, `Ship30RegressionTest`, `ProfilePage.test.tsx` (mutasi RED terverifikasi); Pint + tsc clean |
| 2026-11-29 | `profile-photo` (integrasi cabang PR #4) | Konflik dengan modul `sort-by` v6.16.0 diselesaikan: root `SPEC.md` diisi initiative foto profil (spec sort-by dipindah ke `SPEC-sort-by.md`), section capability map dan `CHANGELOG.md` kedua initiative digabung, kontrak `postman/specs/openapi.yaml` digabung menjadi v6.16.1 (param sort + endpoint foto profil), assertion versi `OpenApiProfilePhotoContractTest` disesuaikan | Konflik hanya di 5 file dokumentasi/kontrak; file kode dan test kedua initiative auto-merge. Verifikasi: YAML parse, test kontrak OpenAPI, PHPUnit modul foto profil + sort, Pint, typecheck |

## Capability Map: Profil Self-Service & Aksi User Management (2026-12-03)

> Spec: `SPEC.md` root (approved 2026-12-03). Design:
> `docs/superpowers/specs/2026-12-03-profile-self-service-and-user-actions-design.md`.
> Plan: `tasks/plan.md` (T1–T6, TDD: `docs/superpowers/plans/2026-12-03-profile-self-service-and-user-actions.md`).

| Module id | Responsibility | Depends on | Status |
|---|---|---|---|
| `profile-self-service` | Jabatan admin-only (`PUT /profile` menolak `position` 422 eksplisit), hapus tanda tangan (`DELETE /profile/signature` idempoten pointer-dulu), rebuild halaman profil satu lembar view-then-edit (frame Pencil `j31QGi`), dropdown aksi Perbarui/Hapus di Manajemen User dengan gate per-item | — | **CLOSED 2026-12-03** (T1–T6, `355c311`…closeout; OpenAPI **v6.18.0** breaking removal; PHPUnit 1328 passed (4 pre-existing env `NumberFormatter` failures, bukan regresi) + Pint clean; Vitest 1107/1107 + typecheck + build hijau) |

## Closure log (Profil Self-Service & Aksi User Management)

| Date | Module | Findings closed | Evidence |
|---|---|---|---|
| 2026-12-03 | `profile-self-service` | T1 `PUT /profile` menyempit + v6.18.0; T2 `DELETE /profile/signature` (race re-upload aman, tamper dilog); T3 client `deleteSignature()`; T4 ProfilePage view-then-edit + `profile-signature-delete`; T5 kolom Aksi dropdown `user-actions-{id}`/`edit-user-{id}`/`delete-user-{id}`; T6 gate + closeout | `ProfileUpdateTest`, `SignatureDeletionTest`, `OpenApiProfilePhotoContractTest` (pin 6.18.0), `profile.test.ts`, `ProfilePage.test.tsx` (33 tests), `UsersPage.test.tsx` (25 tests); commit T3 `1e9600e`, T4 `4af1531`, T5 `eb81d1a` |
| 2026-12-03 | `profile-self-service` (ship review #40 closeout) | B1 nested `<form>` ProfilePage → satu form + submit via atribut `form`, `data-profile-form` mati dihapus; B2 `startEditing` re-seed dari `user` terbaru; B3 klaim race delete↔upload dibuat benar: nama file unik per unggah + lock per-user `signature:{id}`, komentar jujur; Low#1 unlink `SignaturePath::scoped` (sibling-dir dikarantina); Low#2 TOCTOU ditutup lock; Info#1 double-delete log noise; Info#3 upload throttle `profile-signature-upload` 10/menit; test gap: scoped/tamper sibling, DB-failure hapus + unggah, admin juga 422, precedence, throttle; a11y `role=status` panel import; openapi dedup + catat rate limit | `SignatureDeletionTest` (9), `SignaturePathTest` (9), `SignatureUploadThrottleTest` (3), `ProfileUpdateTest` (9), `ProfilePage.test.tsx` (34), `UsersPage.test.tsx` (25); Pint clean; OpenAPI v6.18.0 YAML valid |

## Capability Map: WFH Monitoring UX — sticky header, tabs, detail tim, CTA sidebar (2026-12-05)

> Design: `docs/superpowers/specs/2026-12-05-wfh-monitoring-ux-design.md` (approved 2026-12-05).
> Plan: `tasks/plan.md` (T1–T8, TDD: `docs/superpowers/plans/2026-12-05-wfh-monitoring-ux.md`).

| Module id | Responsibility | Depends on | Status |
|---|---|---|---|
| `wfh-monitoring-ux` | Header aplikasi tetap (hanya konten scroll) via `AppShell`; tab Papan Harian/Semua Laporan pindah ke animate-ui base-ui Tabs dengan indikator animasi; tanggal board di URL (`?date=`); footer kartu tim "N Sudah lapor | N Belum lapor + Lihat detail ›"; endpoint `GET /api/admin/wfh/monitoring/teams/{team}?date=` dengan aturan visibilitas tim yang sama dengan board (helper `monitoringTeamAccess`); halaman `/monitoring/teams/:teamId`; kartu CTA "Laporkan WFH sebelum terlewat" di sidebar (gate `wfh.report.create`) | `wfh-monitoring-dashboard` (CLOSED), `wfh-reports` | **CLOSED 2026-12-05** (T1–T8; OpenAPI **v6.19.0** additive; PHPUnit 1438 tests / 4802 assertions — 4 error `NumberFormatter` baseline lingkungan tanpa `intl`, bukan regresi — + Pint clean; Vitest 1144/1144 + `tsc --noEmit` + `vite build` hijau; smoke browser header/tab/`?date=`/detail-back/CTA terverifikasi, konsol bersih) |

## Closure log (WFH Monitoring UX)

| Date | Module | Findings closed | Evidence |
|---|---|---|---|
| 2026-12-05 | `wfh-monitoring-ux` | T1 helper `monitoringTeamAccess` + `GET /admin/wfh/monitoring/teams/{team}` + repo `getTeamMonitoringDetail` + `MonitoringTeamDetailResource` + OpenAPI v6.19.0 (2 schema baru, tanpa route-model binding / `exists:teams,id`); matriks visibilitas board dipin SEBELUM ekstraksi; T2 client `getMonitoringTeamDetail` + tipe `MonitoringTeamDetail`/`MonitoringTeamMember`; T3 `AppShell` sticky header (inset `h-svh` kolom, header `shrink-0`, `main` satu-satunya scroll container); T4 tab animate-ui + `?date=` URL sync (`replace: true`) + validasi `YYYY-MM-DD` di mount; T5 footer kartu stats group + `team-detail-{id}` menuju `/monitoring/teams/{id}?date=`; T6 halaman detail + slice `teamDetail` (`latestRequestId` guard) + route guard sama; T7 kartu CTA sidebar (`sidebar-wfh-cta`, `cta-bg.webp`, gate `wfh.report.create`, hidden saat collapse); T8 gate + closeout | `WfhMonitoringTeamDetailTest`, `WfhMonitoringTest`, `wfh-monitoring.test.ts`, `team-compliance-card.test.tsx`, `AppShell.test.tsx`, `MonitoringPage.test.tsx`, `TeamMonitoringDetailPage.test.tsx`, `wfhMonitoringSlice.test.ts`, `Sidebar.test.tsx`; smoke browser admin (header pinned, tab animasi, `?date=` dua arah, kartu→detail 2026-12-04→kembali tanggal sama, CTA→`/wfh`, konsol bersih) |
| 2026-12-05 | `wfh-monitoring-ux` | Ship review #49: (1) guard basi halaman detail membandingkan `query.teamId` DAN `query.date` dan branch error tidak butuh `!detail.data` — fetch tim/tanggal lain yang gagal tidak lagi merender tabel lama tanpa indikator, dengan cabang `firstLoad` dipulihkan agar muat awal tetap skeleton; (2) `monitoringTeamAccess()` memeriksa keberadaan tim sebelum cabang role (admin included) — id tak dikenal 403 seragam, `team.id: null` hilang dari respons, catatan OpenAPI menegaskan 404 non-numerik via `Route::pattern('team')`; (3) `link-preview` pindah ke primitive `PreviewCard` + `<img>` di dalam popup sehingga tidak ada request Microlink saat mount (privacy), dan CSP `img-src` mengizinkan `api.microlink.io` dengan test kontrak; (4) link detail kartu kepatuhan digate role kepala bidang/tim; (5) `resolveUrlDate()` menyaring tanggal kalender mustahil di papan dan halaman detail | `WfhMonitoringTeamDetailTest` (+ admin 403, rejected-only, inactive), `SecurityHardeningTest` (+ CSP host), `utils.test.ts` (+ resolver), `TeamMonitoringDetailPage.test.tsx` (+ stale guard `createMemoryRouter`, kalender), `MonitoringPage.test.tsx` (+ kalender), `team-compliance-card.test.tsx` (+ gate link), `link-preview.test.tsx` (tanpa preload mount); PHPUnit 1443/4 baseline `intl`, Vitest 1154, Pint/tsc/build hijau |
