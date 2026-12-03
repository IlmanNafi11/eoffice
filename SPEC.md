# SPEC: Profil Self-Service & Aksi User Management (eoffice)

> Modul: `profile-self-service-and-user-actions`. **Catatan rotasi:** root
> `SPEC.md` diambil alih pada 2026-12-03; spec initiative sebelumnya
> (`profile-photo` + `webp-evaluation`) dipindah ke
> `SPEC-profile-photo-and-webp.md`.
>
> Rujukan yang disetujui:
> - `docs/superpowers/specs/2026-12-03-profile-self-service-and-user-actions-design.md`
>   (design, approved 2026-12-03; builder check: "nothing important left")
> - `docs/superpowers/plans/2026-12-03-profile-self-service-and-user-actions.md`
>   (rencana TDD, 6 task)
>
> Status: **disetujui 2026-12-03 — menunggu pemilihan metode eksekusi
> (subagent-driven vs native) sebelum implementasi.**

## Capability Map (Phase 0)

Satu initiative, satu modul — permintaan tidak membundel kapabilitas yang
dapat diuji terpisah (ketiga perubahan kontrak berbagi satu keputusan owner:
field mana yang self-service vs admin-only, dan satu alur edit). Tidak perlu
capability map terpisah.

| Module id | Responsibility | Depends on |
|---|---|---|
| `profile-self-service-and-user-actions` | Halaman profil dibangun ulang sesuai frame Pencil "Profil Page" (one-sheet, view-then-edit), `PUT /profile` menyempit (jabatan admin-only), `DELETE /profile/signature` baru, kolom aksi Manajemen User berisi dropdown Perbarui/Hapus, kontrak OpenAPI v6.18.0 | `profile-photo` (CLOSED — pola media privat, avatar, object URL) |

**Build order:** T1 kontrak `PUT /profile` → T2 `DELETE /profile/signature`
→ T3 client API → T4 rebuild ProfilePage → T5 dropdown UsersPage → T6 gate
penuh + closeout. Detail per task: plan TDD di rujukan di atas.

## Objective

E Office adalah sistem internal pelaporan WFH (absensi + kegiatan berbasis
link, plus modul Paket Perubahan). Halaman profil hari ini menyimpang dari
design Pencil yang disetujui, permukaan self-service-nya terlalu lebar
(jabatan bisa diubah mandiri) sekaligus terlalu sempit (signature tidak bisa
dihapus, admin tidak punya affordance update di daftar user).

**Target users:** seluruh pengguna (staf, kepala tim, kepala bidang, admin)
yang mengelola identitas akunnya; admin pemegang `user.update`/`user.delete`
yang mengelola data user lain.

**Owner decisions (tercatat saat brainstorming):**

1. Nama TIDAK bisa diubah mandiri di halaman profil (dibatalkan owner).
2. Jabatan admin-only — field berhenti jadi input, jadi teks statis.
3. Alur edit = view-then-edit (opsi 1): semua baris teks; klik "Perbarui
   Profil" mengubah HANYA Telepon dan Pangkat/Golongan jadi input; footer
   berganti `[Simpan Perubahan] [Batal]`; Batal mengembalikan nilai server.
4. Aksi Manajemen User memakai dropdown menu (konsisten dengan TeamsPage),
   bukan tombol terpisah.

**Success = semua kondisi ini benar:**

1. `PUT /api/profile` hanya menerima `phone` dan `rank`; `position` yang
   hadir (termasuk `null` eksplisit) menjawab 422 dengan pesan domain
   bahasa Indonesia — bukan diabaikan diam-diam.
2. `DELETE /api/profile/signature` idempoten: selalu 200
   `{signature_url: null}`; pointer di-commit dulu, file di-unlink sesudah;
   unlink hanya bila pointer masih null (race dengan re-upload tidak boleh
   menghapus bytes baru); path tamper dilog, tidak pernah dihapus.
3. ProfilePage tampil sebagai satu lembar sesuai frame `j31QGi`: header
   identitas (avatar + nama + peran·tim + NIP kanan), daftar definisi
   (Nama, NIP, Email, Tim, Telepon, Jabatan, Pangkat/Golongan; nilai kosong
   = `—`), dua seksi media berdampingan (foto + tanda tangan, masing-masing
   preview + unggah + hapus), footer aksi. Komponen dan warna tetap dari
   animate-ui/shadcn — design hanya menyumbang layout/konsep.
4. Testid kontrak bertahan: `profile-save`, `photo-input`, `signature-input`,
   `profile-photo-delete`; testid baru: `profile-edit-start`,
   `profile-cancel`, `profile-signature-delete`, `user-actions-{id}`,
   `edit-user-{id}`; `delete-user-{id}` tetap berlaku (pindah ke item
   dropdown).
5. Kolom Aksi UsersPage: dropdown ghost-icon (`modal={false}`,
   `align="end"`) — "Perbarui" navigasi ke `/admin/users/{id}/edit`
   (gate `user.update`), "Hapus" membuka dialog konfirmasi lama (gate
   `user.delete`); kolom tampil bila pemegang `user.update` ATAU
   `user.delete`; link nama ke edit tetap ada.
6. Kontrak: `postman/specs/openapi.yaml` v6.18.0 — `UpdateProfileRequest`
   tanpa `position`, 422 terdokumentasi, op `deleteProfileSignature` baru;
   pin versi di `OpenApiProfilePhotoContractTest` berpindah di commit yang
   sama; `resources/js/api/types.ts` mengikuti kontrak.
7. Gate penuh hijau: PHPUnit + Pint, vitest + `tsc --noEmit` + build; doc
   closeout (CHANGELOG + CAPABILITY-MAP) tercatat.

## Tech Stack

- PHP `^8.2` (host 8.4.5), Laravel `^12.69`, PostgreSQL 15, Sanctum bearer,
  Spatie Permission.
- React 19 + Redux Toolkit + axios (interceptor bearer), Vitest 5 + jsdom +
  React Testing Library, Vite 8.
- PHPUnit 11 + `RefreshDatabase`; `Storage::fake('local')` untuk media.
- Tanpa dependency Composer/npm baru; komponen dari
  `resources/js/components/ui` saja.

## Commands

Dari root repo:

```bash
# Backend — task tertentu
php artisan test --compact --filter=ProfileUpdateTest
php artisan test --compact --filter=SignatureDeletionTest
php artisan test --compact tests/Feature/Http/OpenApiProfilePhotoContractTest.php

# Frontend — task tertentu
npx vitest run resources/js/api/profile.test.ts
npx vitest run resources/js/pages/profile/ProfilePage.test.tsx
npx vitest run resources/js/pages/admin/UsersPage.test.tsx

# Kontrak OpenAPI (parse check tanpa bootstrap app)
php -r 'require "vendor/autoload.php"; Symfony\Component\Yaml\Yaml::parseFile("postman/specs/openapi.yaml"); echo "valid\n";'
npm run typecheck

# Gate penuh
php artisan test --compact
vendor/bin/pint --test
npm test
npm run typecheck
npm run build
```

Rencana task-by-task: `docs/superpowers/plans/2026-12-03-profile-self-service-and-user-actions.md`.

## Project Structure

```
app/Domains/Organization/Http/Controllers/ProfileController.php   → update + deleteSignature
app/Domains/Organization/Http/Requests/UpdateProfileRequest.php   → rules phone+rank
routes/api.php                                                     → DELETE /profile/signature
postman/specs/openapi.yaml                                         → kontrak v6.18.0
resources/js/api/types.ts, api/profile.ts                          → tipe + deleteSignature()
resources/js/pages/profile/ProfilePage.tsx                         → rebuild one-sheet
resources/js/pages/admin/UsersPage.tsx                             → kolom aksi dropdown
tests/Feature/Organization/{ProfileUpdateTest,SignatureDeletionTest}.php
tests/Feature/Http/OpenApiProfilePhotoContractTest.php             → pin versi
resources/js/pages/.../*.test.tsx                                  → vitest per halaman
CHANGELOG.md, CAPABILITY-MAP.md                                    → closeout (append-only)
```

## Code Style

- Controller tipis, FormRequest untuk validasi, `ApiResponse` envelope di
  semua endpoint; pesan user-facing bahasa Indonesia, komentar & commit
  bahasa Inggris.
- Test PHP mengikuti pola `SignatureUploadTest` (setUp seeder + factory,
  helper `upload()`/`delete()`); test TS mengikuti pola axios-mock
  `profile.test.ts` dan `renderPageAs(["perm"])` di `UsersPage.test.tsx`.
- Testid adalah kontrak: dipin di vitest, tidak berubah saat refactor.
- Komentar menjelaskan *kenapa* (terutama guard keamanan), bukan *apa*.

## Testing Strategy

- **Unit/feature PHP:** RED → GREEN per task; `ProfileUpdateTest` mem-pin
  penolakan `position` (hadir + `null` eksplisit) dan persist `phone`/`rank`;
  `SignatureDeletionTest` mem-pin idempoten, file terhapus, toleransi file
  hilang, 401.
- **Kontrak:** YAML parse + pin versi + typecheck sebelum/sesudah edit
  OpenAPI; `git diff postman/specs/openapi.yaml | grep "^-" | grep -v "^---"`
  setiap edit untuk menangkap duplikasi edit-tool.
- **Vitest:** alur save baru (view → edit → simpan; Batal tanpa request;
  `position` tidak pernah dikirim), hapus signature, gate dropdown per
  permission, testid upload/foto lama tetap hijau.
- **Gate akhir:** sekali di Task 6; kegagalan pre-existing ditriase terhadap
  baseline, bukan dilumpuhkan testnya.

## Boundaries

**Always:**

- Jalankan test terkait sebelum setiap commit; gate penuh sebelum closeout.
- Pertahankan pola media privat: pointer dulu, file sesudah, containment
  `SignaturePath::contained()`, path tamper dilog bukan dihapus.
- Perbarui OpenAPI + pin versi + `types.ts` di commit yang sama dengan
  perubahan kontrak.
- `git add -f` untuk file di `docs/superpowers/{specs,plans}`.

**Ask first:**

- Mengubah field self-service lain (nama, NIP, email, tim) — keputusan owner.
- Menambah migrasi skema, dependency baru, atau permission baru.
- Mengubah semantik `SignatureGuard` (blok ekspor PDF tanpa signature).

**Never:**

- Mengabaikan `position` diam-diam pada `PUT /profile` — harus 422 eksplisit.
- Menghapus/menonaktifkan test yang gagal agar hijau, atau mempersempit
  assertion agar lulus.
- Menyajikan media lewat `/storage/...` publik atau `<img src>` tanpa
  otorisasi.
- Meng-commit secret, `.env`, `vendor/`, atau build artifact.

## Security Notes

- API tetap bearer-only (`auth:sanctum`); tidak ada perubahan middleware.
- `DELETE /profile/signature` mengikuti policy `erasePrivateMedia`: path di
  luar direktori `signatures/` atau mengandung traversal dilog sebagai
  tamper dan tidak pernah di-unlink.
- Preview media tetap via object URL ber-otorisasi (`img-src blob:` CSP
  tidak berubah).

## Success Criteria

Lihat daftar S1–S7 pada Objective. Ringkas: profil self-service tepat
(phone, rank, foto, signature), jabatan admin-only dengan penolakan
eksplisit, signature dapat dihapus dengan aman, admin punya aksi Perbarui/
Hapus yang jelas, kontrak OpenAPI v6.18.0 sinkron dengan tipe TS, gate penuh
hijau.

## Open Questions

Tidak ada yang menghalangi implementasi. Semua keputusan owner tercatat di
Objective; sisanya terserahkan ke builder sesuai bagian "Left to the builder"
di design doc.
