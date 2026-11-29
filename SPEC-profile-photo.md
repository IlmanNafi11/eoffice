# SPEC: Foto Profil + Evaluasi WebP (eoffice)

> Modul: `profile-photo` dan `webp-evaluation`. **Catatan rotasi:** dipindah
> dari root `SPEC.md` pada 2026-11-29 saat initiative `wfh-monitoring-dashboard`
> mengambil alih root. Isi di bawah tidak berubah.
>
> Initiative ini menggantikan `SPEC.md` sebelumnya (`pdf-image-performance`,
> CLOSED) yang dipindah ke `SPEC-pdf-image-performance.md`.
>
> Rujukan yang disetujui:
> - `docs/superpowers/specs/2026-11-29-profile-photo-and-webp-research-design.md`
> - `docs/superpowers/plans/2026-11-29-profile-photo-and-webp-research.md`
>
> Status: **diimplementasikan sesuai rencana setelah spec ini disetujui.**

## Capability Map (Phase 0)

| Module id | Responsibility | Depends on |
|---|---|---|
| `profile-photo` | Foto profil opsional: unggah/ganti/hapus, penyimpanan privat, streaming ber-otorisasi, tampilan di profil dan dropdown user | — |
| `webp-evaluation` | Riset terukur WebP vs format sumber pada fixture sintetis, menghasilkan rekomendasi APLIKASIKAN/JANGAN | — |

**Build order:** `profile-photo` → `webp-evaluation`. Keduanya tidak saling
bergantung secara runtime; `webp-evaluation` hanya mengonsumsi konvensi
penyimpanan dan `PdfImage` yang sudah ada. Fitur profil diprioritaskan karena
merupakan kebutuhan utama owner; riset adalah input keputusan, bukan prasyarat
untuk merilis foto profil.

## Objective

E Office belum mendukung foto profil pengguna. Owner ingin:

1. Setiap pengguna dapat mengatur foto profil secara opsional dari halaman
   profil—mengunggah, mengganti, atau menghapusnya.
2. Foto yang sudah diatur tampil pada dropdown menu user, dengan fallback
   inisial bila foto tidak ada atau gagal dimuat.
3. Gambar tetap privat dan dibaca lewat endpoint ber-otorisasi (bearer),
   bukan URL statis `/storage/...`.
4. Tersedia bukti terukur sebelum keputusan migrasi WebP diambil: ukuran,
   biaya encode/decode, biaya render PDF, kualitas, alpha, dan kompatibilitas.
5. Format tersimpan tidak diubah sebelum riset dan persetujuan terpisah.

**Target users:** staf/admin yang mengatur identitas visual akunnya; admin
pemegang `user.manage` yang perlu melihat foto orang lain; pemelihara sistem
yang memutuskan apakah migrasi format layak.

**Success = semua kondisi ini benar:**

1. `POST|DELETE /api/profile/photo` berfungsi; `GET /api/profile-photos/{user}`
   hanya melayani self atau `user.manage` (403 untuk others, 404 bila file
   tidak ada), dengan `Cache-Control: no-store`.
2. `UserResource` mengirim `photo_url` hanya untuk self/`user.manage`; untuk
   viewer lain nilainya `null`.
3. Gambar diturunkan ke sisi terpanjang 256 px saat disimpan, format sumber
   (JPEG/PNG/WebP) dan alpha dipertahankan; byte mentah tidak disimpan.
4. `ProfilePage` punya kartu foto profil dengan preview, unggah, hapus, dan
   error 422 per-field; `Header` menampilkan foto dengan fallback inisial;
   object URL di-revoke pada perubahan/unmount.
5. `postman/specs/openapi.yaml` versi `6.16.1` mendokumentasikan field dan
   endpoint baru; `resources/js/api/types.ts` mengikuti kontrak itu.
6. `WEBP-RESEARCH.md` memuat tabel pengukuran per kategori fixture dan
   rekomendasi APLIKASIKAN atau JANGAN; `PERF-LEDGER.md` memuat ringkasannya.
7. Gate penuh hijau: `php artisan test --compact`, `vendor/bin/pint --test`,
   `npm test`, `npm run typecheck`, `npm run build`, dan smoke browser pada
   alur unggah/hapus foto profil.

## Tech Stack

- PHP `^8.2` (host CI 8.4), Laravel `^12.69`, GD (`imagecreatefromjpeg/png/webp`,
  `imagescale`), `intervention/image` sudah terpasang.
- PostgreSQL 15, Laravel Sanctum (bearer), Spatie Permission (`user.manage`).
- Disk privat `local`; `Storage::fake('local')` pada test.
- React 19 + Redux Toolkit + Radix Avatar, axios client dengan interceptor
  bearer, Vitest + jsdom, React Testing Library.
- PHPUnit 11 + `RefreshDatabase`; dompdf 3.x untuk pengukuran PDF.
- Tanpa dependency Composer/npm baru.

## Commands

Dari root repo:

```bash
# Backend — task tertentu
php artisan test --compact --filter=ProfilePhotoPathTest
php artisan test --compact --filter=ProfilePhotoStoreTest
php artisan test --compact --filter=ProfilePhotoUploadTest
php artisan test --compact --filter=ProfilePhotoAccessTest

# Frontend — task tertentu
npx vitest run resources/js/lib/use-authorized-image-object-url.test.ts
npx vitest run resources/js/pages/profile/ProfilePage.test.tsx
npx vitest run resources/js/components/layout/AppShell.test.tsx

# Kontrak OpenAPI (CI tidak punya validator khusus)
php -r 'require "vendor/autoload.php"; Symfony\Component\Yaml\Yaml::parseFile("postman/specs/openapi.yaml"); echo "valid\n";'
npm run typecheck

# Gate penuh
php artisan test --compact
vendor/bin/pint --test
npm test
npm run typecheck
npm run build

# Dev stack (opsional, untuk smoke browser)
docker compose up -d
docker compose exec app php artisan migrate
```

Rencana task-by-task ada di
`docs/superpowers/plans/2026-11-29-profile-photo-and-webp-research.md`.

## Project Structure

| Path | Peran |
|---|---|
| `database/migrations/2026_11_29_000001_add_photo_path_to_users_table.php` | Kolom nullable `users.photo_path` setelah `signature_path` |
| `app/Support/ProfilePhoto/ProfilePhotoPath.php` | Path containment/absolut/existence + URL `profile-photos.show`; cermin `SignaturePath` dengan prefix `profile-photos/` |
| `app/Support/ProfilePhoto/ProfilePhotoStore.php` | Guard → decode GD → scale ≤256 px → encode format sumber → tulis disk `local` |
| `app/Domains/Organization/Http/Requests/UploadProfilePhotoRequest.php` | Validasi `photo`: `image`, `mimes:jpg,jpeg,png,webp`, `max:2048`, dimensi ≤2000×2000, `DecodedImageBudget` |
| `app/Domains/Organization/Http/Controllers/ProfileController.php` | `POST|DELETE /api/profile/photo`; hapus file lama saat replace |
| `app/Domains/Organization/Http/Controllers/ProfilePhotoController.php` | `GET /api/profile-photos/{user}`, streaming privat, gate self/`user.manage` |
| `app/Domains/Organization/Http/Resources/UserResource.php` | `photo_url` yang difilter menurut viewer |
| `postman/specs/openapi.yaml` | `AuthUser`/`ProfileData.photo_url`, `ProfilePhotoUploadResponse`, tiga path baru, versi `6.16.1` |
| `app/Console/Commands/PruneOrphanProfilePhotos.php` | `profile-photos:prune`: hapus berkas foto yatim yang tidak direferensikan `users.photo_path` |
| `resources/js/api/types.ts` | `AuthUser.photo_url?: string \| null` |
| `resources/js/api/profile.ts` | `uploadProfilePhoto`, `deleteProfilePhoto`, pola blob ber-otorisasi |
| `resources/js/lib/use-authorized-image-object-url.ts` | Hook object URL dengan revoke saat ganti/unmount |
| `resources/js/lib/upload-validate.ts` | `PROFILE_PHOTO_RULE` (WebP didukung, pesan label Indonesia) |
| `resources/js/pages/profile/ProfilePage.tsx` | Kartu foto profil + preview + hapus + error |
| `resources/js/components/layout/Header.tsx` | `AvatarImage` dengan fallback inisial |
| `WEBP-RESEARCH.md`, `PERF-LEDGER.md` | Bukti keputusan WebP; script probe bersifat throwaway dan dihapus |

## Code Style

Ikuti gaya existing: namespace `App\...`, tanpa deklarasi `strict`, helper
murni memakai method static, pesan domain berbahasa Indonesia, dan tidak
mengubah gaya file yang tidak tersentuh. Interface yang dikunci untuk modul
`profile-photo`:

```php
final class ProfilePhotoPath
{
    public static function contained(?string $relative): bool { /* ... */ }
    public static function resolve(?string $relative): string { /* ... */ }
    public static function exists(?string $relative): bool { /* ... */ }
    public static function urlFor(int $userId, ?string $relative): ?string { /* ... */ }
}

final class ProfilePhotoStore
{
    public static function store(UploadedFile $photo, int $userId): string
    {
        // guard → decode → scale ≤256 px → encode format sumber → Storage::put
    }
}
```

```ts
export interface AuthUser {
  // ...field existing
  photo_url?: string | null;
}

export function useAuthorizedImageObjectUrl(
  url: string | null | undefined,
): string | null { /* ... */ }
```

Backend memakai `ApiResponse::ok()` untuk envelope; frontend memakai
`toUiError`/`fieldErrorsByKey` untuk error 422 dan `setUser` untuk menyegarkan
state setelah upload/hapus.

## Testing Strategy

- **Framework:** PHPUnit 11 (`RefreshDatabase`, `Storage::fake('local')`) dan
  Vitest + jsdom (React Testing Library, `renderHook`).
- **Unit PHP:** `ProfilePhotoPath` (traversal, null-byte, encoded `..`, disk
  privat, route), `ProfilePhotoStore` (JPEG/PNG alpha/WebP, ≤256 px,
  pixel-bomb, corrupt bytes).
- **Feature PHP:** upload/replace/delete, content sniffing, 422 size/dimensi/
  pixel-bomb, akses self/`user.manage`/403/404, kontrak `photo_url`.
- **Unit/UI frontend:** rule `PROFILE_PHOTO_RULE`, hook object URL (ganti URL,
  unmount, fetch gagal), `ProfilePage` (unggah/hapus/error), `Header` (foto
  dan fallback inisial).
- **Kontrak:** YAML parse + typecheck sebelum dan sesudah edit OpenAPI.
- **Urutan:** RED → GREEN → commit per task sesuai rencana. Gate akhir dijalankan
  sekali; kegagalan pre-existing ditriase terhadap baseline, bukan ditutup
  dengan mengubah test.

## Boundaries

**Always:**

- Jalankan test yang relevan sebelum setiap commit dan seluruh gate sebelum
  closeout.
- Simpan foto di disk `local`, validasi path dengan containment, dan periksa
  ulang otorisasi setiap request.
- Pertahankan format sumber dan alpha; turunkan skala sebelum menulis.
- Tolak gambar di atas decode budget dengan 422 berbahasa Indonesia sebelum
  GD mengalokasikan bitmap.
- Perbarui OpenAPI, `AuthUser`, `CHANGELOG.md`, dan capability map bersamaan
  dengan perubahan kontrak.

**Ask first:**

- Menjalankan migrasi format/WebP atau backfill ke data nyata—ini initiative
  terpisah setelah `WEBP-RESEARCH.md` disetujui.
- Mengubah ambang riset (≥25%, PSNR ≥35 dB, PDF ≤10%, alpha identik), cakupan
  akses foto lintas user, atau dependency baru.
- Mengubah kontrak `WfhReportPdfData`, assertion `TeamReportPdfTest`, atau
  helper `PdfImage`.

**Never:**

- Menyimpan foto profil mentah berukuran penuh atau memaksa konversi WebP
  sebelum keputusan riset.
- Menyajikan foto sebagai `/storage/...` atau mengizinkan `<img src>` tanpa
  fetch ber-otorisasi.
- Memberi akses foto ke atasan bidang/tim hanya karena `wfh.monitoring.view`
  (keputusan desain sengaja lebih sempit dari tanda tangan).
- Menghapus/mengubah test yang gagal agar hijau, atau mengklaim angka performa
  yang belum diukur.
- Meng-commit secret, `.env`, `vendor/`, fixture probe, atau build artifact.

## Security Notes

- **API bearer-only.** Seluruh endpoint di bawah `routes/api.php` berjalan
  hanya lewat `auth:sanctum` bearer token. Grup `api` sengaja tidak memuat
  cookie, sesi, atau `VerifyCsrfToken`; middleware
  `EnsureFrontendRequestsAreStateful` juga tetap dinonaktifkan. Jangan
  mengaktifkan Sanctum stateful tanpa bootstrap CSRF yang benar—tanpa itu,
  cookie menjadi kredensial pada request lintas situs.
- **CSP `img-src blob:`.** Header `Content-Security-Policy` pada
  `app/Http/Middleware/SecurityHeaders.php` mengizinkan `blob:` di `img-src`
  karena foto profil dan tanda tangan ditampilkan lewat object URL hasil
  fetch ber-otorisasi. Jangan menghapus `blob:` selama hook
  `useAuthorizedImageObjectUrl` belum diganti; tanpa itu preview gagal
  dimuat. Gambar tidak pernah disajikan sebagai `/storage/...`.


## Success Criteria

Lihat daftar S1–S7 pada Objective. Ringkasan eksekutif: foto profil opsional
dapat diatur dan tampil dengan aman; kontrak API dan UI sinkron; riset WebP
menghasilkan rekomendasi tertulis tanpa mengubah format tersimpan; semua gate
teknis dan smoke browser lulus.

## Open Questions

Tidak ada yang menghalangi implementasi. Keputusan yang sudah ditetapkan:
akses foto orang lain hanya self/`user.manage`; ambang kualitas WebP seperti
tercantum di atas; runtime yang diuji Docker GD/dompdf + Chromium, dengan
WebView/Safari lama dicatat sebagai keterbatasan. Migrasi format memerlukan
persetujuan terpisah setelah riset.
