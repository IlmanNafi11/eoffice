# SPEC: Sort By Lintas Modul Daftar

> Modul: `sort-by`. Rujukan yang disetujui:
> `docs/superpowers/specs/2026-11-29-sort-by-design.md` (design, approved
> 2026-11-29) dan `docs/superpowers/plans/2026-11-29-sort-by.md` (rencana TDD,
> 12 task, commit `73cba54`). **Status: CLOSED 2026-11-29** — Task 1–16
> selesai, gate penuh hijau (backend suite + Pint + typecheck + build), smoke
> browser per halaman tereksekusi; verifikasi tercatat di `CAPABILITY-MAP.md`
> + `CHANGELOG.md`. Kontrak: OpenAPI v6.16.0.
>
> Catatan penamaan root: spec ini **dipindah dari root `SPEC.md`** ke
> `SPEC-sort-by.md` pada 2026-11-29 karena initiative `sort-by` sudah CLOSED
> 2026-11-29 dan root `SPEC.md` dipakai oleh initiative baru `profile-photo`
> + `webp-evaluation` (PR #4, kontrak OpenAPI digabung menjadi v6.16.1). Isi
> spec di bawah ini tidak diubah.
>
> Phase 0: **tidak ada capability map multi-modul.** Tujuh endpoint berbagi
> satu trait resolver, satu konvensi param, dan satu gate verifikasi; semua
> dikirim sebagai satu initiative dengan rencana TDD berurutan (Task 1–12).
> Satu spec untuk satu modul ini.

## Objective

Semua modul daftar di E Office (laporan WFH pribadi, monitoring laporan WFH
admin, laporan tim, paket perubahan, manajemen user, daftar tim, daftar anggota
tim) saat ini hanya mendukung filter — urutannya hardcoded. Kebutuhan riil
pemakai: laporan minggu ini dilihat dari yang terbaru dulu, dan kadang mencari
laporan lama (mis. yang terlambat di-approve berbulan-bulan lalu). Sort di
sisi frontend ditolak karena hanya mengurutkan baris halaman aktif dan buyar
saat paginate.

**Pendekatan yang disetujui (opsi A):** sort sebagai query param di backend —
`sort` + `direction` — dengan whitelist kolom per endpoint. Nilai invalid atau
kosong jatuh ke default endpoint (bukan 422); daftar tetap tampil. Default
persis seperti urutan sekarang, jadi tidak ada perubahan perilaku bagi user
yang tidak menyentuh sort.

Target pengguna: staf (laporan pribadi), kepala tim/kepala bidang (laporan tim
& monitoring), admin (paket perubahan, user, tim).

**Success = semua kondisi ini benar:**

1. Tujuh endpoint menerima `sort`/`direction` sesuai whitelist di bawah;
   kolom di luar whitelist dan `direction` selain `asc`/`desc` jatuh ke
   default dengan respons 200.
2. Urutan diterapkan di repository sebelum `paginate()` (atau sebelum `->get()`
   pada daftar non-paginate), dengan `id` sebagai tie-breaker — urutan stabil
   lintas halaman.
3. Default tiap endpoint identik dengan perilaku saat ini (tanpa param =
   tidak ada perubahan).
4. Frontend: header kolom yang bisa di-sort dengan indikator arah; mengubah
   sort mereset ke halaman 1; state sort mengikuti pola state tiap halaman.
5. Full backend suite hijau + Pint bersih; vitest slice/page hijau untuk
   modul yang disentuh; `openapi.yaml` mendokumentasikan param baru.

### Whitelist kolom per endpoint

| Endpoint | Kolom sortable | Default |
|---|---|---|
| `GET /api/wfh/reports` (pribadi) | `report_date`, `status` | `report_date desc` |
| `GET /api/admin/wfh/reports` (monitoring) | `report_date`, `status` | `report_date desc` |
| `GET /api/admin/wfh/team-reports` (laporan tim) | `report_date` | `report_date desc` |
| `GET /api/changes` (paket perubahan) | `status` | `created_at desc` |
| `GET /api/admin/users` | `name` | `name asc` |
| `GET /api/admin/organization/teams` | `name` | `name asc` |
| `GET /api/admin/organization/teams/{team}/members` | `name` | `name asc` |

Catatan keputusan owner: `created_at` tidak masuk whitelist mana pun karena
tidak ada tabel yang menampilkan kolom "Dibuat" (keputusan opsi 1 — tanpa
kolom tabel baru). Endpoint yang satu-satunya kolom sortable-nya sama dengan
default tetap bisa toggle arah (`report_date asc` mencari laporan lama;
`name desc` membalik urutan alfabetis). Dropdown picker (`listForField`,
`listActiveForField`) di luar scope — bukan tabel yang dibaca user. Role,
Permission, profil, pengaturan dikecualikan sesuai keputusan owner.

## Tech Stack

- PHP 8.4.5 (host), Laravel `^12.69`, PHPUnit `^11.0`, Pint `^1.0` — versi
  dari `composer.json`, tanpa dependency baru.
- Frontend: React `^19.2.7`, react-router-dom `^7.18.5`, Redux Toolkit
  `^2.13.0` + react-redux `^9.3.1`, Tailwind `^4.3.2`, Vitest `^5.0.5`,
  TypeScript `^5.9.3` — dari `package.json`, tanpa dependency baru.
- Postgres lokal: `DB_HOST=127.0.0.1 DB_PORT=5433 DB_DATABASE=kominfo_wfh`
  (container `kominfo-db`) — PHPUnit memakai instance Postgres nyata, bukan
  sqlite.
- Kontrak API: `postman/specs/openapi.yaml` diperbarui di task terakhir.

## Commands

Dari root repo:

```bash
# Task 1 — trait resolver
php artisan test --compact tests/Unit/Support/Http/Concerns/SortsListsTest.php

# Task 2 — WFH pribadi + admin monitoring
php artisan test --compact tests/Feature/Wfh/ReportSortTest.php
php artisan test --compact tests/Feature/Wfh/ReportDateFilterTest.php tests/Feature/Wfh/AdminDateRangeWiringTest.php

# Task 3 — laporan tim
php artisan test --compact tests/Feature/Wfh/TeamReportSortTest.php tests/Feature/Wfh/TeamReportFilterTest.php

# Task 4 — paket perubahan
php artisan test --compact tests/Feature/ChangeManagement/ChangePackageSortTest.php tests/Feature/ChangeManagement/IndexShowVisibilityTest.php

# Task 5 — admin users
php artisan test --compact tests/Feature/Organization/AdminUserSortTest.php tests/Feature/Organization/AdminUserListQueryCountTest.php

# Task 6 — tim + anggota tim
php artisan test --compact tests/Feature/Organization/TeamSortTest.php tests/Feature/Organization/OrganizationTeamTest.php

# Task 7-11 — frontend
npx vitest run resources/js/api
npx vitest run resources/js/components/ui/sortable-th.test.tsx
npx vitest run resources/js/store/wfhSlice.test.ts resources/js/store/wfhMonitoringSlice.test.ts
npx vitest run resources/js/store/wfhTeamSlice.test.ts resources/js/store/changePackageSlice.test.ts
npx vitest run resources/js/store/adminSlice.test.ts resources/js/pages/admin

# Task 12 — kontrak + gate penuh
php artisan test --compact tests/Feature/Wfh/EnvelopeContractTest.php tests/Feature/Organization/EnvelopeContractTest.php tests/Feature/ChangeManagement/EnvelopeContractTest.php
php artisan test --compact          # gate penuh backend (~200s, Postgres nyata)
npm test                            # gate penuh frontend (lihat flake triage di bawah)
vendor/bin/pint --test
npm run typecheck && npm run build
```

Catatan `npm test`: full suite bisa timeout/flake karena load (66 worker).
Triage sesuai konvensi repo: rerun file yang disentuh secara solo dengan
`npx vitest run <file> --maxWorkers=1`; hijau solo = flake, bukan regresi.

## Project Structure

| Path | Peran |
|---|---|
| `app/Support/Http/Concerns/SortsLists.php` | Trait baru: `resolveSort(Request, array $allowed, string $defaultSort, string $defaultDirection = 'desc'): array{sort, direction}` — whitelist + fallback diam, preseden `ClampsPerPage` |
| `app/Domains/Wfh/Repositories/EloquentWfhRepository.php` | `paginateReportsForUser` + `paginateAllReports`: ordering dari `$filters['sort'/'direction']` + tie-breaker `id` |
| `app/Domains/Wfh/Http/Controllers/ReportController.php` | `index` + `adminIndex`: validasi `sort`/`direction` nullable, merge hasil resolver ke `$filters` |
| `app/Domains/Wfh/Http/Controllers/TeamReportController.php` | `index`: resolver `['report_date']`, ordering + `id` pada query scope |
| `app/Domains/ChangeManagement/Http/Controllers/ChangePackageController.php` | `index`: resolver `['status']` dengan default `created_at desc` |
| `app/Domains/ChangeManagement/Repositories/EloquentChangeManagementRepository.php` | `paginatePackages`: ordering dari filter + `id` |
| `app/Domains/Organization/Repositories/EloquentUserRepository.php` + `UserRepositoryInterface.php` | `paginateWithRelations` dapat param trailing `$sort = 'name', $direction = 'asc'` |
| `app/Domains/Organization/Http/Controllers/UserController.php` | `index`: validasi baru + resolver + teruskan ke repository |
| `app/Domains/Organization/Http/Controllers/TeamController.php` | `adminIndex` + `membersIndex`/`memberRows`: resolver + ordering sebelum `->get()` |
| `resources/js/api/types.ts` | `sort?: string; direction?: "asc" \| "desc"` pada 5 interface query + `TeamSortQuery` baru |
| `resources/js/api/wfh.ts`, `wfh-monitoring.ts`, `change-package.ts`, `admin.ts`, `organization.ts` | Teruskan `sort`/`direction` ke params bila terisi |
| `resources/js/components/ui/sortable-th.tsx` | Komponen header sortable: `<th>` + `aria-sort` + chevron, klik toggle arah / pilih kolom baru dengan `asc` |
| `resources/js/store/wfhSlice.ts`, `wfhMonitoringSlice.ts`, `wfhTeamSlice.ts`, `changePackageSlice.ts`, `adminSlice.ts` | Reducer set-sort yang menggabung `{sort, direction, page: 1}` ke query |
| `resources/js/pages/wfh/WfhReportsPage.tsx`, `MonitoringPage.tsx`, `TeamReportsPage.tsx`, `changes/ChangesPage.tsx`, `admin/UsersPage.tsx`, `admin/TeamsPage.tsx`, `admin/TeamDetailPage.tsx` | Pasang `SortableTh` pada kolom sortable; state mengikuti pola masing-masing |
| `tests/Feature/Wfh/ReportSortTest.php`, `TeamReportSortTest.php`; `tests/Feature/ChangeManagement/ChangePackageSortTest.php`; `tests/Feature/Organization/AdminUserSortTest.php`, `TeamSortTest.php`; `tests/Unit/Support/Http/Concerns/SortsListsTest.php` | Test feature/unit backend baru |
| `resources/js/components/ui/sortable-th.test.tsx` + tes slice/page | Test frontend baru |
| `postman/specs/openapi.yaml`, `CAPABILITY-MAP-frontend.md` | Dokumentasi param + satu baris catatan sortable lists |

## Code Style

Ikuti konvensi repo existing: tanpa `declare(strict_types=1)`; namespace
`App\...`; komentar bahasa Inggris; helper statis bergaya `ClampsPerPage`.
Contoh bentuk trait (signature, bukan implementasi):

```php
trait SortsLists
{
    /**
     * Resolve sort/direction against a per-endpoint whitelist; invalid or
     * missing input falls back to the endpoint default — never a 4xx.
     *
     * @param  list<string>  $allowed
     * @return array{sort: string, direction: 'asc'|'desc'}
     */
    public static function resolveSort(
        Request $request,
        array $allowed,
        string $defaultSort,
        string $defaultDirection = 'desc',
    ): array {
        //
    }
}
```

Frontend: komponen fungsional TypeScript, state lewat pola existing halaman
(slice Redux untuk WFH/changes, `useState` lokal untuk teams/team detail);
ikon dari `lucide-react`; Tailwind class konsisten dengan `<th>` tabel
existing (`py-2 pr-4 font-medium`).

## Testing Strategy

- **Framework:** PHPUnit `^11` + `RefreshDatabase` (Postgres nyata di
  `127.0.0.1:5433`) untuk backend; Vitest `^5` + testing-library untuk
  frontend.
- **Level:**
  - Unit: trait resolver (kolom valid, kolom asing, arah invalid, kasus
    sensitif, fallback default).
  - Feature: satu tes sort per endpoint — asc/desc benar, kolom di luar
    whitelist fallback 200, default tidak berubah (test filter existing
    dijalankan ulang, bukan diubah).
  - Slice/page vitest: sort tersimpan di query + `page` reset ke 1; refetch
    membawa param; komponen `SortableTh` (toggle arah, pilih kolom,
    `aria-sort`).
- **Urutan per task:** tulis test RED → jalankan → implement minimal →
  GREEN → commit. Satu task = satu cycle + satu commit (rencana Task 1–12).
- **Coverage yang diwajibkan:** tie-breaker `id` membuat baris bernilai sama
  stabil lintas halaman; sort pada hasil kosong tidak 500; `sort=evil` tidak
  pernah sampai ke `orderBy`.
- Gate akhir: `php artisan test --compact` + `vendor/bin/pint --test` +
  `npm run typecheck && npm run build`; vitest penuh dengan triage flake
  konvensi repo.

## Boundaries

**Always:**

- Jalankan test yang relevan sebelum setiap commit; Pint sebelum gate akhir.
- Nilai `sort`/`direction` invalid jatuh ke default dengan 200 — bukan 422,
  bukan error.
- Tambahkan `->orderBy('id')` sebagai tie-breaker pada setiap ordering baru.
- Default tiap endpoint persis perilaku saat ini.
- State sort frontend mengikuti pola state halaman masing-masing; ubah sort =
  reset ke halaman 1.
- Perbarui `openapi.yaml` di task kontrak sebelum menyatakan selesai.

**Ask first:**

- Menambah kolom tabel baru di frontend (keputusan opsi 1: tidak ada kolom
  `created_at` baru).
- Mengubah whitelist kolom melampaui tabel di Objective.
- Menambah dependency composer/npm (tidak diperlukan).
- Migrasi skema/DDL (tidak diperlukan).
- Mengubah test existing agar sort "lolos" — test kontrak default dijalankan
  ulang, bukan dilonggarkan.

**Never:**

- Meneruskan `$request->input()` mentah ke `orderBy` — selalu lewat whitelist
  trait.
- Sort di sisi frontend untuk modul paginated (hanya mengurutkan halaman
  aktif).
- Menyentuh dropdown picker (`listForField`, `listActiveForField`), Role,
  Permission, profil, pengaturan.
- Menghapus/mengubah test yang gagal agar sort tampak hijau.
- Meng-commit secret, `.env`, `vendor/`, atau build artifact.

## Success Criteria

Lihat "Success =" pada Objective. Ringkasnya: tujuh endpoint sortable sesuai
whitelist dengan fallback diam, tie-breaker `id`, default tak berubah, header
kolom frontend dengan reset halaman, kontrak `openapi.yaml` terbarui, full
backend suite + Pint + typecheck + build hijau.

## Open Questions

Tidak ada. Semua keputusan owner tercatat: opsi A (backend whitelist), Tim
ikut (B1 backend konsisten), anggota tim ikut, `created_at` dikeluarkan dari
whitelist (opsi 1, tanpa kolom tabel baru), fallback invalid tanpa 422,
tie-breaker `id`, state frontend mengikuti pola existing per halaman.
