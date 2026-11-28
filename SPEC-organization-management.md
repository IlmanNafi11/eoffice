# SPEC: Organization Management

> Capability map (Phase 0, 2026-11-28): **satu modul** — `organization-management`.
> Endpoint + halaman + seeder tidak bisa dipisah tanpa menulis ulang kontrak yang
> sama (route → controller → resource → API client → halaman saling mengunci);
> capability map terpisah per modul tidak diperlukan. **Status: CLOSED
> 2026-11-28** — T1–T14 selesai, `make ci` dan smoke browser hijau, verifikasi
> penuh tercatat di `CAPABILITY-MAP.md` + `CHANGELOG.md`.
>
> Intent & keputusan yang disetujui owner:
> `docs/superpowers/specs/2026-11-28-organization-management-design.md`
> (14 task termasuk closeout):
> `docs/superpowers/plans/2026-11-28-organization-management.md`.
>
> Catatan penamaan root: `SPEC.md` sebelumnya berisi spec WFH UX Remediation +
> QR Cut-off yang seluruh modulnya sudah CLOSED; dipindah ke
> `SPEC-wfh-ux-remediation.md` dan rujukan di `CAPABILITY-MAP.md`,
> `tasks/plan.md`, `tasks/todo.md` sudah diperbarui.
>
> Catatan penamaan root (2026-11-28): spec ini sudah CLOSED seluruh modulnya;
> dipindah dari root `SPEC.md` ke `SPEC-organization-management.md` dan root
> kini dipakai spec PDF Image Performance. Rujukan `SPEC.md` di
> `CAPABILITY-MAP.md`, `tasks/plan.md`, `tasks/todo.md` sudah diperbarui.

## Objective

Admin memperoleh modul **Organisasi** self-service untuk mengelola satu bidang,
tim, dan keanggotaan tim — termasuk **bulk-move** anggota antar tim — tanpa
edit seeder atau campur tangan developer. Saat ini tim hanya bisa lahir lewat
seeder, nama bidang hard-coded salah (`Bidang Pengembangan Aplikasi`), dan
siklus reorganisasi (rotasi kepala/struktur) membutuhkan perubahan kode atau
hand-edit DB.

Target pengguna:

| Role | Yang berubah untuk mereka |
|---|---|
| admin | menu super **Organisasi** (submenu Bidang + Tim) dengan `organization.manage`; kelola bidang, CRUD tim, keanggotaan + bulk move |
| kepala bidang | bisa jadi kepala bidang/tim tanpa harus punya tim (user tanpa tim diperbolehkan); di-pick lewat picker |
| staf / kepala tim | tidak berubah; import Excel user tetap non-blocking skip untuk tim tak dikenal, kini dengan pesan yang actionable |

**Success = semua kondisi ini benar:**

1. `organization.manage` ada di DB, hanya dimiliki role `admin`; menu Organisasi
   hanya muncul untuk pemegangnya (filter `NAV_REGISTRY`, tanpa hard-coded role).
2. `GET/PUT /api/admin/organization/field` bekerja atas singleton field; nama
   bidang di DB deployed yang lama direname ke `Bidang Aplikasi Dan Informatika`
   oleh data migration; seeder/factory/test semua merujuk nama baru.
3. CRUD tim lengkap: create mem-bind `field_id` ke singleton + memindahkan
   leader terpilih ke tim baru; update memindahkan leader lintas tim; delete
   **soft** — `team_id` anggota di-null-kan, `leader_id` tim dikosongkan, laporan
   WFH tim tetap utuh.
4. Keanggotaan: bulk `assign` menimpa `users.team_id` (pindah dari tim mana pun
   atau tanpa tim) dan mengosongkan `leader_id` tim lama bila yang dipindah
   adalah leader; `remove` mengosongkan `leader_id` bila yang dikeluarkan
   adalah leader. Invariant: `leader_id` tim selalu menunjuk user yang
   `users.team_id` = tim itu.
5. Nama tim unik di antara tim hidup (422 untuk duplikat; nama tim soft-deleted
   boleh dipakai ulang); import user tetap skip baris dengan pesan
   `Tim 'X' tidak ditemukan — buat tim terlebih dahulu.`.
6. Halaman Bidang (inline edit + kepala bidang), Tim (tabel + dialog Buat Tim
   dengan copy eksplisit `Anda akan memindahkan <nama> dari Tim <tim lama>.`),
   Detail Tim (checkbox + Pindahkan terpilih + Tambah anggota + Jadikan ketua +
   Keluarkan + hapus tim dengan copy soft-delete) hijau di Vitest.
7. Form user mendapat datalist autocomplete `position` (teks bebas tetap;
   payload submit tak berubah).

## Tech Stack

Backend (existing; **tanpa dependensi baru**):

- PHP `^8.2` (host 8.4.5), Laravel `^12.69` (live: 12.70.2), Sanctum,
  `spatie/laravel-permission` `^6.25`, Postgres 15 (docker `kominfo-db`,
  port host 5433). PHPUnit menulis ke Postgres nyata, bukan sqlite.
- Domain `app/Domains/Organization/` (model `Field`/`Team` sudah ada dengan
  SoftDeletes; `Field` perlu relasi `teams(): hasMany` baru), envelope
  `ApiResponse`, repository pattern.

Frontend (existing, tanpa dependensi baru):

- React `^19.2.7`, Vite, Redux Toolkit, TypeScript strict `^5.9.3`,
  Vitest `^5.0.5` + jsdom, Tailwind v4 + shadcn/radix.
- Primitif dipakai ulang: `SidebarMenuSub*` (sudah ada di `ui/sidebar.tsx`),
  DataTable admin, Radix Dialog, toast `sonner`, `can()`.
- Icon lucide `Network` (terverifikasi ada di `lucide-react`).

Versi di atas dibaca dari `composer.json`/`package.json` + toolchain lokal
(2026-11-28) — bukan dari memori; semuanya buildable-and-verifiable di
workstation ini (suite PHPUnit + Vitest + typecheck + build + Pint).

## Commands

Dari root repo:

```
# Backend — per task (PHPUnit → Postgres nyata 127.0.0.1:5433, ~90s untuk
# seluruh tests/Feature/Organization; pakai timeout panjang)
php artisan test --compact tests/Feature/Organization/OrganizationPermissionTest.php
php artisan test --compact tests/Feature/Database/FieldRenameMigrationTest.php
php artisan test --compact tests/Feature/Organization/OrganizationFieldTest.php
php artisan test --compact tests/Feature/Organization/OrganizationTeamTest.php
php artisan test --compact tests/Feature/Organization/TeamMembershipTest.php
php artisan test --compact tests/Feature/Support/Import/UserImportUnknownTeamTest.php
php artisan test --compact tests/Feature/Organization   # seluruh modul Organization

# Frontend — per task
npx vitest run resources/js/api/organization.test.ts
npx vitest run resources/js/lib/permissions.test.ts resources/js/components/layout/AppShell.test.tsx
npx vitest run resources/js/pages/admin/FieldPage.test.tsx resources/js/pages/admin/TeamsPage.test.tsx
npx vitest run resources/js/pages/admin/TeamDetailPage.test.tsx
npx vitest run resources/js/pages/admin/UserFormPage.test.tsx

# Static checks
vendor/bin/pint --test app database tests
npm run typecheck

# Gerbang lengkap sebelum closeout
make ci
```

Bila host tidak punya PHP/vendor: `docker compose exec app php artisan test
--compact --filter=...`.

## Project Structure

```
database/seeders/RolePermissionSeeder.php        → + 'organization.manage' (admin only)
app/Support/Constants/DemoOrganization.php       → FIELD = 'Bidang Aplikasi Dan Informatika'
database/seeders/AdminUserSeeder|DemoUsersSeeder|DashboardDemoSeeder.php → nama bidang baru
database/factories/FieldFactory.php (+ test literal lain via grep)
database/migrations/2026_11_28_000003_rename_field_to_aplikasi_dan_informatika.php
                                                 → NEW: data migration rename 1 row `fields` (tanpa DDL)
app/Models/Field.php                             → + relasi teams(): hasMany(Team::class)
app/Domains/Organization/Http/Controllers/FieldController.php   → NEW: show/update singleton
app/Domains/Organization/Http/Controllers/TeamController.php    → + admin CRUD + members actions
                                                   (dropdown index existing tak berubah)
app/Domains/Organization/Http/Controllers/UserController.php    → indexForField: requireTeam=false
app/Domains/Organization/Repositories/EloquentUserRepository.php|UserRepositoryInterface.php
                                                 → listActiveForField(?int, bool $requireTeam = true)
app/Domains/Organization/Services/TeamMembershipService.php     → NEW: assign/remove/detachAll (transaksional)
app/Domains/Organization/Http/Requests/UpdateFieldRequest|StoreTeamRequest|UpdateTeamRequest|StoreTeamMembersRequest.php
app/Domains/Organization/Http/Resources/FieldResource|TeamDetailResource|TeamMemberResource.php
app/Domains/Organization/Http/Resources/TeamResource.php        → + leader_name (whenLoaded), members_count (whenCounted)
app/Support/Import/UserImport.php                → pesan tim tak dikenal + "— buat tim terlebih dahulu"
routes/api.php                                   → grup /admin/organization (permission:organization.manage)
                                                   setelah route /users, sebelum blok Admin User Management
postman/specs/openapi.yaml                       → path baru di bawah tag Organization (v6.11.0 → minor bump)

tests/Feature/Organization/OrganizationPermissionTest|OrganizationFieldTest|OrganizationTeamTest|TeamMembershipTest.php
tests/Feature/Database/FieldRenameMigrationTest.php
tests/Feature/Support/Import/UserImportUnknownTeamTest.php

resources/js/
  lib/nav-registry.ts                            → NavItem.children? + entri Organisasi (2 submenu)
  components/layout/Sidebar.tsx (+ AppShell.test.tsx) → render SidebarMenuSub untuk children
  api/organization.ts (+ organization.test.ts)   → API client modul baru
  api/types.ts                                   → FieldResource, TeamListResource, TeamDetailResource,
                                                   TeamMemberResource, CreateTeamInput, UpdateTeamInput,
                                                   UpdateFieldInput, AssignMembersInput, PickerUser
  pages/admin/FieldPage.tsx (+ test)             → kartu bidang: nama + kepala bidang, satu tombol Simpan
  pages/admin/TeamsPage.tsx (+ test)             → tabel tim + dialog Buat Tim (copy pindah leader eksplisit)
  pages/admin/TeamDetailPage.tsx (+ test)        → anggota + checkbox + bulk move + jadikan ketua + keluarkan + hapus tim
  components/organization/team-member-picker.tsx → dialog multi-select tambah/pindah anggota
  pages/admin/UserFormPage.tsx (+ test)          → datalist autocomplete position
  routes/index.tsx                               → 3 route lazy: /organization/field, /organization/teams, /organization/teams/:id

docs/superpowers/specs/2026-11-28-organization-management-design.md → intent (approved)
docs/superpowers/plans/2026-11-28-organization-management.md        → langkah TDD per task
SPEC.md                                                          → file ini
```

## Code Style

Backend — cleanup delete tim sebagai satu transaksi; aturan arsip di komentar:

```php
// TeamController::destroy — soft delete keeps WFH report history; the FK
// cascade never fires for soft deletes, so member detach is explicit.
$this->teamMembershipService->detachAll($team->id);
$team->delete();
```

Frontend — aksi gate permission, bukan role; dialog selalu menyebut konsekuensi:

```tsx
// TeamsPage — Buat Tim: pindah leader lintas tim disebut eksplisit sebelum submit.
{leader?.team && leader.team.id !== newTeamPreview && (
  <p>Anda akan memindahkan {leader.name} dari Tim {leader.team.name}.</p>
)}
<Button>Buat Tim & Pindahkan Ketua</Button>
```

Konvensi:

- PHP: `PascalCase` kelas, `camelCase` method; validasi di FormRequest
  (`Rule::unique('teams','name')->whereNull('deleted_at')`), authorize
  `organization.manage` di controller; komentar Inggris, pesan pengguna
  Indonesia; envelope `ApiResponse::ok/created/fail`, DELETE → 204.
- TS: komponen `PascalCase`, tipe domain di `api/types.ts`, tanpa `any` baru;
  API client via `api.get/post/put/del` + `requireData` (tanpa raw fetch).
- Sidebar hanya dari `NAV_REGISTRY` + `can()`; permission string harus ada di
  `RolePermissionSeeder`.
- UI copy Indonesia; angka jumlah anggota dari `members_count` server, bukan
  dihitung ulang di klien.

## Testing Strategy

| Level | Framework | Lokasi | Menguji |
|---|---|---|---|
| Seeder/permission | PHPUnit | `tests/Feature/Organization/OrganizationPermissionTest.php` | hanya admin punya `organization.manage` |
| Data migration | PHPUnit | `tests/Feature/Database/FieldRenameMigrationTest.php` | `up()` rename row existing; fresh install via seeder |
| Endpoint field | PHPUnit | `tests/Feature/Organization/OrganizationFieldTest.php` | show/update singleton; 403 non-admin; shape `{id,name,head_id,head,teams_count}` |
| CRUD tim | PHPUnit | `tests/Feature/Organization/OrganizationTeamTest.php` | bind singleton field; leader jadi anggota pertama; pindah leader lintas tim; duplikat nama hidup → 422, nama soft-deleted boleh; soft delete → anggota lepas + arsip laporan utuh |
| Keanggotaan | PHPUnit | `tests/Feature/Organization/TeamMembershipTest.php` | bulk assign menimpa + bersihkan kepemimpinan lama; remove membersihkan kepemimpinan; 403 staf; tim trashed → 404 |
| Import | PHPUnit | `tests/Feature/Support/Import/UserImportUnknownTeamTest.php` | baris tim tak dikenal ter-skip dengan pesan actionable; baris valid tetap masuk |
| API client | Vitest | `resources/js/api/organization.test.ts` | unwrap `requireData`; body POST/assign persis; DELETE resolve tanpa data |
| Sidebar/nav | Vitest | `lib/permissions.test.ts`, `AppShell.test.tsx` | item Organisasi + 2 children hanya untuk admin; href submenu benar |
| Halaman | Vitest | `FieldPage/TeamsPage/TeamDetailPage.test.tsx` | render + alur simpan/buat/pindah/hapus; copy pindah leader menyebut nama + tim lama |
| Form user | Vitest | `UserFormPage.test.tsx` | input Jabatan punya `list=` + datalist berisi opsi; payload tak berubah |
| Regression | PHPUnit | `TeamEndpointTest.php` (sudah ada) | `assertJsonStructure` 4-kunci TeamResource tetap lolos dengan key tambahan |
| Static/closeout | Pint + tsc | — | `vendor/bin/pint --test app database tests`, `npm run typecheck`, `make ci` |

Aturan:

- Test-first per task: RED → jalankan (gagal dengan alasan benar) → GREEN →
  commit; test lama yang mengunci kontrak lama diperbarui di task yang sama,
  tidak di-pin ulang.
- Tanpa target coverage angka; ukurannya Success Criteria per modul.
- Full-suite vitest punya flake timeout lingkungan yang sudah dikenal — bukan
  regresi; buktikan dengan rerun solo `--maxWorkers=1` bila perlu.
- `make ci` sekali di task verifikasi terakhir.

## Boundaries

**Always:**

- Jalankan test yang relevan sebelum setiap commit, lalu `npm run typecheck`.
- Delete tim selalu soft delete + `detachAll` via `TeamMembershipService`
  (satu sumber aturan cleanup; Task 4 direfaktor memanggilnya).
- Bind `field_id` server-side ke singleton field; request tidak pernah
  menyetelnya.
- Pertahankan invariant `leader_id` ∈ anggota tim pada semua jalur
  (create/update/assign/remove/delete).
- Catat perubahan kontrak di `postman/specs/openapi.yaml` pada commit yang
  sama dengan perubahan controller-nya.
- Aksi tak diizinkan disembunyikan (bukan disabled); server tetap penentu
  akhir (403/422 tetap tersaji).
- Pesan domain Indonesia untuk semua jalur 422; tanpa detail internal
  (kode SQL, trace) bocor ke klien.

**Ask first:**

- Menambah dependensi baru apa pun (plan ini net-zero dependency).
- Mengubah skema (`users.team_id`, `teams`, `fields`) — spec ini sengaja
  tanpa DDL; satu data migration rename saja.
- Menyentuh flow WFH (laporan tim, monitoring) atau change management —
  modul lain bergantung pada `teams`/`users.team_id` yang stabil.
- Mengubah perilaku dropdown `GET /teams` dan `GET /users` existing selain
  parameter `requireTeam` yang disepakati (konsumen lain memakainya).
- Re-seed data demo / mengubah `DemoOrganization` di luar rename nama.

**Never:**

- Hard delete tim (menghancurkan `wfh_team_reports` via FK cascade) atau UI
  permanent-delete.
- Multi-team membership / tabel pivot — `users.team_id` tunggal, keputusan
  owner.
- Membuat tim otomatis dari import Excel — tim hanya lahir lewat modul
  manajemen.
- Mengubah `users.position` menjadi dropdown tim/role — tetap teks bebas
  (dipakai blok tanda tangan PDF).
- Menghapus/mengosongkan data laporan WFH dalam bentuk apa pun saat operasi
  organisasi.
- Hard-coded role di Sidebar — hanya permission via `can()`.
- Meng-commit secret atau menyentuh `vendor/`.

## Open Questions

1. **Bentuk visual submenu sidebar** (expand/collapse state, ikon chevron) —
   plan menetapkan `SidebarMenuSub*` existing dengan `useState` per item;
   penyesuaian kosmetik saat review UI tidak mengubah kontrak.
2. **Status code untuk duplikat nama tim** — plan memakai 422 via
   `Rule::unique` (konsisten pola FormRequest existing); bila review
   menghendaki 409, itu perubahan kecil + openapi pada task yang sama.
3. **Ukuran halaman picker anggota** — plan memakai `per_page=100` pada
   `GET /users` (≤3 halaman pada ukuran org saat ini); bila data tumbuh
   melampaui itu, naikkan atau tambahkan pencarian — putusan saat review UI.

## Success Criteria

### `organization-management`

- `php artisan test --compact tests/Feature/Organization tests/Feature/Database
  tests/Feature/Support/Import` hijau; `TeamEndpointTest` tetap hijau (regresi
  resource).
- Data migration turun-naik bersih; `Field::factory()` dan seluruh seeder
  menghasilkan `Bidang Aplikasi Dan Informatika`; `rg 'Bidang Pengembangan
  Aplikasi' app database tests resources/js` = 0 hit.
- `rg "organization.manage"` di seeder = 1 entri permission, 0 entri di daftar
  role non-admin; menu Organisasi hilang untuk staf di test AppShell.
- Soft delete tim terbukti oleh test: laporan WFH tim masih ada, anggota
  `team_id` null, `leader_id` tim null.
- Bulk move terbukti oleh test: user pindah tim, kepemimpinan tim lama
  ter-kosongkan, invariant leader∈anggota terjaga.
- Vitest modul hijau (api, nav, 3 halaman, form user); `npm run typecheck` +
  `npm run build` hijau; `make ci` hijau di closeout.
- `postman/specs/openapi.yaml` memuat path `/api/admin/organization/*` dengan
  tag `Organization` dan versi minor naik.
