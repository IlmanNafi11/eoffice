# Changelog

Format mengikuti [Keep a Changelog](https://keepachangelog.com/en/1.1.0).
Rilis internal dibatasi oleh modul; lihat `SPEC-*.md` untuk kontrak tiap modul.

## [Unreleased]
### Fixed (ship review #54 findings closeout — 2026-12-06)
- **Keamanan (pin)**: tim yang di-soft-delete tidak lagi bisa dibuka di
  endpoint detail monitoring — `Team::find` sudah mengecualikan trashed
  (id daur ulang via restore tidak pernah menjawab 200), kini dipin untuk
  kepala_bidang DAN admin.
- **Kinerja (pin)**: `activities` dijamin termuat dalam SATU query untuk
  seluruh halaman detail — penghapusan eager load (N+1 per anggota) kini
  merah lewat query log, bukan tak terlihat.
- **Konsistensi**: chip sesi WFH selalu milik universe yang dikonfigurasi —
  set `wfh_sessions: []` (valid per guard) kini menonaktifkan SEMUA chip
  (detail, PDF tanpa kolom), dan baris legacy pra-narrowing tidak lagi
  dirender sendiri; `array_search === false` tidak lagi menyamar jadi
  indeks 0.
- **Kontrak**: route detail kini dipin memuat `permission:wfh.monitoring.view`
  via introspection (read-route counterpart `RouteControllerGuardParityTest`);
  seleksi dua laporan `rejected` untuk anggota+tanggal sama dipin ke baris
  `updated_at` terbaru (unique index hanya mengikat baris live).
- **Frontend**: `dayGreeting` dipin di setiap batas jam (4/10/15/18);
  `resolveUrlDate` menolak tahun `0000`–`0999`; tanggal masa depan di
  `?date=` halaman detail dipin dikirim apa adanya (keputusan eksplisit);
  branch invalid-id kini menyediakan tombol kembali ke papan; test
  collapse sidebar diberi judul jujur (pin level class).
- **Refactor**: `monitoringTeamAccess` mengembalikan result object
  `MonitoringAccess` (slot bernama `team`/`denied`, bukan tuple
  posisional); `WfhSessions` pindah ke `App\Support\Wfh` (reader stateful,
  bukan tabel konstanta) — semua 8 call site dimigrasi.

### Fixed (ship review #53 delta re-review closeout — 2026-12-06)
- **Dokumentasi**: dua komentar/komentar test yang overclaim dikoreksi —
  docblock G4 kini menyatakan pin kontrak permission (bukan layer
  middleware spesifik; middleware, `authorize()`, dan aturan akses semua
  menjawab 403 yang sama), dan docstring in-flight FE kini menyatakan
  yang dipin adalah branch loading/error (disjunct `query` pada slice
  tetap defense-in-depth, dipin di level slice).
- **Dokumentasi**: komentar "(int) cast → 0 === 0" dikoreksi: segmen
  `"0"` sudah ditolak `Team::find(0)` → null → 403 sebelum branch role;
  pembuangan cast tetap benar sebagai defense-in-depth semantik.
- **Keamanan (pin)**: kepala_tim/kepala_bidang yang permissionnya
  dicabut dari role kini dipin 403 server-side (R1) — kasus yang
  sebelumnya hanya dipin di sisi FE.
- **Konsistensi**: dua literal `['pagi','siang','sore']` tersisa di
  jalur pembuatan laporan (`ReportController::store` dan
  `StoreReportRequest`) ikut disatukan — semua call site kini membaca
  `WfhSessions`; pin narrowing ditambah untuk `session-config`, PDF,
  dan dashboard `sessions_total` (R3).

### Fixed (ship review #53 findings closeout — 2026-12-06)
- **Keamanan (Low)**: cabang kepala_bidang di `monitoringTeamAccess`
  kini memakai semantik otorisasi strict (`FieldLeadership::isHeadOf`,
  `fields.head_id`) alih-alih semantik scope resolution (`ledFieldId`
  dengan fallback "field tim sendiri") — kepala_bidang tanpa headship
  (salah provisioning role) tidak lagi bisa membuka setiap tim se-bidang
  via filter papan atau endpoint detail. Kepala_tim yang juga mengepalai
  field tetap dibatasi tim pertama yang dipimpin. Dipin dua test;
  mutasi kembali ke `ledFieldId` MERAH.
- **Keamanan (INFO)**: pembagian id tim yang dipimpin tidak lagi memakai
  cast `(int)` atas null (0 === 0 untuk segmen "0") — perbandingan
  null-safe langsung.
- **Kontrak FE**: `canViewTeamDetail` kini mensyaratkan permission
  `wfh.monitoring.view` DAN role (admin/kepala_bidang/kepala_tim) —
  pemegang role yang permissionnya dicabut tidak lagi melihat link yang
  setiap bukannya 403. Dipin test di MonitoringPage; mutasi penghapusan
  permission check MERAH.
- **Konsistensi**: literal default `['pagi','siang','sore']` yang
  tersebar di 6 tempat disatukan ke `WfhSessions::configured()` /
  `WfhSessions::DEFAULT` (form absensi, rule validasi, kartu dashboard,
  data PDF, urutan chip detail, guard settings).
- **Test**: pin satu-SELECT per request detail (query log); in-flight
  skeleton untuk perubahan TIM dan jalur rejection in-flight (menutup
  gap arah tim & error window); aktor terautentikasi TANPA
  `wfh.monitoring.view` dijawab middleware 403 sebelum controller.
- **Keputusan throttle**: endpoint detail TIDAK diberi bucket khusus —
  limiter global `api` 60/min sudah berlaku, jawaban uniform-403 tidak
  memberi sinyal enumerasi, dan endpoint read-only 3-query tidak
  berbahaya seperti `remind` (email) atau upload (CPU).

### Fixed (ship review #53 closeout — 2026-12-06)
- Pin default-date endpoint detail kini menggigit seam WIB/UTC:
  `setTestNow` 23:30 (16:30 UTC) menjawab tanggal kalender yang sama di
  kedua zona sehingga mutasi `now()->utc()` tetap hijau — instant
  diganti ke 00:30 WIB (= 17:30 UTC hari sebelumnya) dan mutan UTC kini
  MERAH (ship review #53 F1).
- Sesi yang tidak ada lagi di `wfh_sessions` (baris lama setelah setting
  disempitkan — subset valid) diurutkan PALING AKHIR, bukan seri di
  posisi pertama: `array_search` yang mengembalikan `false` tidak lagi
  diperlakukan sebagai indeks 0 oleh `sortBy`. Dipin test baris legacy
  yang disisipkan lebih dulu (ship review #53 F2).
- Komentar kontrak dikoreksi: unique constraint presensi adalah
  `(user_id, date, session)` (`wfh_attendance_unique`), bukan
  `(report_id, session)`; parameter `int $team` di `showTeam` tidak
  lagi ditimpa hasil destrukturisasi `Team` (kini `$resolvedTeam`).

### Fixed (ship review #52 closeout — 2026-12-06)
- Pin precedence 403-vs-422 di endpoint detail tim kini benar-benar
  menguji urutan di dalam `showTeam()`: aktornya memegang
  `wfh.monitoring.view` (middleware dan `authorize()` lolos) dan timnya
  resolvable di luar cakupan, sehingga satu-satunya sumber 403 adalah
  `monitoringTeamAccess()` — mutasi menukar urutan `validate()`/akses kini
  MERAH (sebelumnya hijau di kedua urutan). Mirror case 422 untuk aktor
  in-scope ditambahkan.
- Halaman detail tim menampilkan skeleton selama refetch berjalan (bukan
  hanya load pertama): `pending` menimpa `query`, sehingga baris tim/tanggal
  lama tampil tanpa indikator selama fetch baru — dipin test in-flight
  D1→D2 yang menahan promise.
- `getTeamMonitoringDetail` menerima baris `Team` hasil pemeriksaan akses
  (hapus SELECT duplikat per request) dan eager load hanya `activities` +
  `attendances` (bukan `activities.links` yang tak pernah dibaca).
- Chip sesi WFH terurut sesuai daftar sesi terkonfigurasi (pagi→siang→sore),
  bukan urutan insert baris presensi.
- `teamId` route di halaman detail divalidasi digit-murni (`/^\d+$/`) —
  `Number.parseInt("12abc")` tadinya diam-diam men-fetch tim 12.
- Default-date endpoint detail dipin nilainya (`data.date` = tanggal WIB
  saat `setTestNow` 23:30) — seam WIB/UTC tak lagi tanpa pin.
- Komentar kontrak kartu kepatuhan dan docblock `canViewTeamDetail`
  kini menyertakan `admin` dan menyatakan keanggotaan tim/bidang tetap
  disyaratkan backend (stale comments ship review #51 B2/B3).

### Added (full-stack, 2026-12-05 — WFH monitoring UX: sticky header, tabs, detail tim, CTA sidebar)
- `GET /api/admin/wfh/monitoring/teams/{team}?date=YYYY-MM-DD` (OpenAPI
  **v6.19.0**, `wfh.monitoring.view`) — detail per anggota satu tim untuk
  satu tanggal: `report_status`, sesi WFH terisi, jumlah kegiatan. Laporan
  yang dipilih aturannya sama dengan PDF laporan tim (`live` menang atas
  `rejected`, draft tidak pernah terpilih), sehingga halaman detail dan PDF
  tidak mungkin berbeda jawaban. Tim tanpa laporan tetap terisi — itu kasus
  "belum lapor" yang memang dicari papan. Tanpa route-model binding dan
  tanpa `exists:teams,id`: id tim tak dikenal menjawab 403 yang sama dengan
  tim di luar cakupan (oracle keberadaan tim tidak dibuka kembali).
- Aturan visibilitas tim diekstrak ke satu helper —
  `ResolvesMonitoringScope::monitoringTeamAccess()` — dan dipakai board
  maupun endpoint detail, sehingga dua permukaan tidak bisa menyimpang.
  Matriks 403/200 board dipin test regresi SEBELUM ekstraksi.
- Halaman `/monitoring/teams/:teamId` (guard `wfh.monitoring.view` yang
  sama dengan `/monitoring`): tabel Nama/NIP/Sesi WFH/Kegiatan/Status
  Laporan, `report_status: null` tampil "Belum lapor", back link membawa
  `?date=` kembali ke papan. Slice `teamDetail` memakai guard
  `latestRequestId` supaya respons lambat tanggal lama tidak menimpa
  tanggal baru.
- Tanggal board pindah ke URL (`?date=`): papan menulisnya saat ganti
  tanggal (`replace: true`) dan membacanya saat mount, sehingga deep-link
  dan alur kartu → detail → kembali bertahan pada tanggal yang dilihat
  supervisor. `?date=` tidak valid jatuh ke hari ini; tab tetap state
  komponen (tanpa `?tab=`, non-goal).
- Footer kartu kepatuhan tim: "N Sudah lapor | N Belum lapor" (angka warna
  `--chart-1`/`--chart-2`) di kiri, `Lihat detail ›` di kanan.
- Tab Papan Harian/Semua Laporan memakai primitif animate-ui base-ui Tabs
  dengan indikator beranimasi; kontrak `data-testid` dan `aria-selected`
  lama tetap.
- Sidebar mendapat kartu CTA "Laporkan WFH sebelum terlewat" (frame Pencil
  `PSiLv`) ber-background `cta-bg.webp` dan tombol "Laporkan sekarang" ke
  `/wfh`, digate `wfh.report.create`; disembunyikan saat sidebar collapse.
- Gate: PHPUnit 1438 tests / 4802 assertions — 4 error `NumberFormatter`
  yang memang baseline lingkungan (ekstensi `intl` tidak terpasang), bukan
  regresi; Pint bersih; Vitest 1144/1144 + `tsc --noEmit` + `vite build`
  hijau. Smoke browser: header tetap di atas saat konten scroll, tab
  beranimasi, `?date=` tertulis/terbaca, kartu → detail (tanggal sama) →
  kembali ke papan tanggal sama, CTA tampil dan menuju `/wfh`, konsol
  bersih.

### Added (frontend, 2026-12-05 — dashboard Pencil + preview link card)
- Beranda kini mengikuti konsep frame "Dashboard Page" di Pencil: judul
  Beranda, satu kartu sambutan berisi sapaan + blok status hari ini
  (absensi, laporan, rekap cakupan), Tren Kepatuhan, lalu baris dua kartu
  "Menunggu Keputusan Anda" dan "Perlu Perhatian" yang berdampingan saat
  keduanya ada, dengan baris pintasan di bawah. Komponen tetap
  animate-ui/shadcn; tidak ada perubahan API.
- `components/ui/link-preview` membungkus animate-ui `PreviewLinkCard`
  (Base UI Preview Card + screenshot Microlink) dan dipakai di seluruh
  tampilan link bukti kegiatan: editor kegiatan (`ActivitiesEditor`) dan
  detail laporan tim (`TeamReportDetailPage`). Hover/fokus pada tautan
  memunculkan kartu pratinjau; klik tetap membuka tab baru.
- Dependency baru: `@base-ui/react` (peer wajib `PreviewLinkCard` animate-ui).
- Gate: `tsc --noEmit` bersih, Vitest 1116/1116 lulus, `vite build` sukses;
  verifikasi browser: dashboard staf/kepala bidang dan popup pratinjau link.

### Fixed (full-stack, 2026-12-05 — closeout ship review #50)
- Route `{team}` kini dibatasi 1-10 digit
  (`Route::pattern('team', '[0-9]{1,10}')`): segmen 20 digit yang tadinya
  lolos router lalu meledak sebagai TypeError 500 di parameter `int $team`
  kini menjawab 404 sebagai id malform. OpenAPI dan contract test
  (`OpenApiMonitoringTeamDetailContractTest`) menyebarkan kontraknya:
  404 malform vs 403 out-of-scope, plus precedence 403 > 422 dipin test
  (`test_403_precedes_date_validation`) dan penolakan tanggal kalender
  mustahil (`2026-02-30` → 422) dipin agar refactor validasi tak
  menghidupkan kembali rollover.
- `LinkPreview` hanya mengirim http(s) ke Microlink: skema lain
  (`javascript:`, `data:`, `mailto:`, `ftp:`) dirender anchor polos tanpa
  kartu pratinjau, sehingga URL bukti berbahaya tidak pernah diteruskan ke
  layanan pihak ketiga saat hover (SecAudit50). React sendiri memblok
  eksekusi `javascript:` dari atribut `href`, tapi guard ini mencegah
  kebocoran URL ke Microlink.
- `TeamMonitoringDetailPage` memakai `resolveUrlDate()` langsung tanpa
  wrapper `resolveDate` sekali-lulus; test baru pin cabang `teamId`
  non-numerik ("ID tim tidak valid." tanpa fetch) dan label sesi tak
  dikenal yang dilewatkan apa adanya.
- Docblock `AttentionCard` diselaraskan dengan implementasi (`self-end`,
  bukan `-mb-7`); kontrak geometri karakter hero `TodayCards`
  (karakter 224px ≈ 167px lebar, reservasi konten 180px) didokumentasikan
  agar perubahan tinggi karakter dan reservasi tetap berpasangan.
- Keputusan triage Microlink (diterima): URL bukti dikirim ke
  `api.microlink.io` hanya setelah interaksi hover/fokus — bukan saat
  mount — dan kini hanya untuk http(s); host dipin CSP
  (`test_csp_allows_the_microlink_preview_image_host`). Risiko tersisa:
  pratinjau membebankan render pihak ketiga; diterima karena hanya
  terjadi atas niat pengguna.
- Triage advisory `ws` GHSA-37g9-w4hg-h9qr (DoS memori, high): paket
  hanya dependensi dev (jsdom → ws 8.22.0, `dev: true`), tidak ada di
  tree produksi. Upgrade lock ke ≥8.22.2 tertahan karena registry npm
  tidak terjangkau dari workstation saat closeout ini; dijalankan saat
  jaringan pulih (`npm update ws` cukup — jsdom menerima `^8.18.0`).

### Fixed (full-stack, 2026-12-05 — closeout ship review #49)
- Detail tim WFH tidak lagi merender baris tim/tanggal lama saat fetch
  query baru GAGAL: guard basi di `TeamMonitoringDetailPage` kini
  membandingkan `query.teamId` DAN `query.date`, dan branch error tidak lagi
  mensyaratkan `!detail.data`. Sebelumnya back/forward ke tim atau tanggal
  lain yang menjawab 403/500 menampilkan tabel tim sebelumnya tanpa satu pun
  indikator error. Cabang skeleton untuk pending pertama dipulihkan
  (`firstLoad`) supaya muat awal tetap ber-skeleton, bukan `null`.
- `monitoringTeamAccess()` memeriksa keberadaan tim SEBELUM cabang role,
  termasuk admin: id tim tak dikenal dulu menjawab 200 dengan `team.id:
  null` (melanggar skema OpenAPI `MonitoringTeamDetail` yang required dan
  non-nullable) dan header halaman kosong. Kini 403 seragam untuk semua
  aktor — oracle keberadaan tim tetap tertutup. Deskripsi OpenAPI mencatat
  bahwa `{team}` dibatasi digit (`Route::pattern('team', '[0-9]+')`), jadi
  id non-numerik menjawab 404 framework dan tidak pernah sampai ke parameter
  `int` controller.
- URL bukti karyawan tidak lagi dikirim ke Microlink saat mount:
  `components/ui/link-preview` memakai primitive `PreviewCard` langsung dan
  `<img loading="lazy">` DI DALAM popup, sehingga request pihak ketiga hanya
  terjadi setelah hover/fokus. `PreviewLinkCard` animate-ui memanggil
  `usePreloadImage` di mount (bocor sebelum interaksi apa pun).
- CSP `img-src` kini mengizinkan `https://api.microlink.io` — tanpa itu
  screenshot pratinjau diblokir di semua environment non-local; test kontrak
  `test_csp_allows_the_microlink_preview_image_host` menjaga host tetap
  sejalan dengan komponen.
- Link "Lihat detail" di kartu kepatuhan tim hanya dirender untuk kepala
  bidang/kepala tim (`canViewDetail`), bukan untuk staf yang selalu
  mendapat 403 dari endpoint detail.
- `?date=` divalidasi ke kalender sungguhan lewat helper bersama
  `resolveUrlDate()` (`lib/utils`): `2026-02-30` lolos regex format lama dan
  ikut dikirim ke API; papan monitoring dan halaman detail tim sekarang
  jatuh ke hari ini untuk tanggal mustahil.

### Fixed (full-stack, 2026-12-04 — closeout ship review #48)
- Docblock kelas `LOCK_TTL_SECONDS` kini menjelaskan DUA rezim lock: tanda
  tangan pointer-only dengan decode di luar, foto dengan kuota + store +
  decode terbatas di dalam. Sebelumnya docblock kelas masih mengklaim
  "decode moved outside" dan kontradiktif dengan komentar metode
  `uploadPhoto` — rot yang sama dengan #47, kali ini di level konstanta.
- `SignatureController` dan `ProfilePhotoController` menjawab 404 (bukan
  500) ketika `resolve()` mengembalikan `''` karena berkas hilang di antara
  `owned()` dan `resolve()` — jendela race delete/prune. Sebelumnya
  `BinaryFileResponse` melempar `FileDoesNotExistException` → 500 generik.
- PDF embedder (`ChangePackagePdfData`, `WfhReportPdfData`) memakai
  `SignaturePath::resolveOwned()`, sehingga baris yang dirusak menunjuk
  berkas pengguna lain tetap tidak di-inline ke PDF yang sah diekspor
  (parity baca dengan endpoint stream).
- Set ekstensi per-direktori kini konstanta tunggal (`SignaturePath::
  EXTENSIONS` = `png`, `ProfilePhotoPath::EXTENSIONS` = `png|jpe?g|webp`)
  yang dipakai `owned()`, `shapeOwned()`, scan kuota, kedua prune command,
  dan klasifikasi erasure. Pola owner-shape dipusatkan di
  `PrivateMediaPath::ownedPathPattern()` sehingga kuota, prune, dan
  predikat tidak bisa menyimpang lagi.
- `SignatureController` dipindah ke `App\Domains\Organization\Http\
  Controllers` (sebelumnya satu-satunya controller media di namespace
  legacy `App\Http\Controllers`).
- Guard test baru: `Storage::put` gagal → 422 `Gagal menyimpan foto
  profil.` (gap-critical #48 — fix #47 sebelumnya tanpa test); kanal
  `dangling_pointer` (info) vs `skipped_tampered_path` (warning) di
  keempat site tersisa (signature upload, photo replace, photo delete,
  user erasure); replace pointer legacy foto `{id}.{ext}` tanpa orphan
  (twin dari sisi tanda tangan); `owned()`/`shapeOwned()` positif untuk
  nama legacy foto dengan berkas nyata (assertion lama lolos karena berkas
  tidak ada, bukan karena bentuk nama ditolak); batas 2MB dua sisi
  (2048 lulus / 2049 tolak) di kedua upload; stream foto non-gambar
  fail-closed ke `application/octet-stream`.
- Kontrak OpenAPI: `GET /api/signatures/{user}` dan
  `GET /api/profile-photos/{user}` mendokumentasikan fallback
  `application/octet-stream`; fixture `profile.test.ts`/`types.test.ts`
  memakai bentuk URL aktif `/api/signatures/{id}?v=…`.
- Gate: `pint --test` bersih, `tsc --noEmit` bersih, Vitest lulus,
  `npm run build` sukses, PHPUnit lulus — 4 kegagalan `NumberFormatter`
  tetap baseline workstation tanpa `ext-intl`.

### Fixed (full-stack, 2026-12-04 — closeout ship review #47)
- Komentar lock `uploadPhoto` tidak lagi menyatakan "decode/store sudah
  berjalan di luar lock" (salah sejak #46 O5): byte store dan cek kuota
  memang berjalan DI DALAM lock, dengan anggaran decode dibatasi
  `preDecodeGuard` (~16 MP) di bawah TTL 30 detik. Komentar sebelumnya
  menyesatkan untuk pass hardening berikutnya.
- `ProfilePhotoController::show` memakai `PrivateMediaPath::imageMimeFor()`,
  bukan salinan inline `getimagesize` + `match` — helper itu dibuat di
  cabang yang sama supaya kedua stream tidak bisa menyimpang.
- `UserController::erasePrivateMedia` memakai set ekstensi per-direktori
  (`png` untuk tanda tangan, `png|jpe?g|webp` untuk foto) alih-alih union
  bentuk foto untuk keduanya: pointer `signatures/{id}.jpg` kini
  terklasifikasi tamper (warning), bukan dangling (info).
- Cek kuota foto menghitung kedua bentuk kepemilikan yang diterima delete
  dan prune — unik `{id}-{token}.{ext}` DAN legacy `{id}.{ext}`;
  sebelumnya pengguna dengan file legacy bisa melewati batas 10 berkas.
- `ProfilePhotoStore::store()` memeriksa hasil `Storage::put()`: disk
  penuh/izin gagal kini menjawab 422 yang jujur, bukan 200 dengan pointer
  ke bytes yang tidak pernah ada.
- `SignatureController::show` me-resolve path sekali (dulu dua kali
  realpath per request: satu untuk body, satu untuk MIME).
- Guard test baru: versi `?v=` pada `SignaturePath::urlFor()` (termasuk
  fallback nama legacy), batas 2000 lulus/2001 tolak pada tanda tangan,
  prune foto mengumpulkan orphan legacy `{id}.{ext}`, kanal log
  `dangling_pointer` (info) vs `skipped_tampered_path` (warning) pada
  hapus tanda tangan, dan klasifikasi per-direktori saat admin menghapus
  pengguna.
- Gate: Pint bersih, `tsc --noEmit` bersih, Vitest lulus, build sukses,
  PHPUnit 1415 lulus + 1 skip — 4 kegagalan `NumberFormatter` tetap
  baseline workstation tanpa `ext-intl`.
### Fixed (full-stack, 2026-12-04 — closeout ship review #46)
- Baca foto dan tanda tangan kini memakai predikat yang sama dengan jalur
  hapus/ganti: `owned()` (bukan hanya `scoped()`), sehingga baris yang
  dirusak menunjuk file pengguna lain DI DALAM direktori yang sama
  (`profile-photos/{id}-...`, `signatures/{id}-...`) tidak lagi di-stream
  ke pemilik baris — sebelumnya terbukti 200 dan membocorkan dokumen
  identitas (R1).
- `urlFor()` kedua jalur kini mem-versi URL dengan token unggahan
  (`?v={token}`): URL per-pengguna yang stabil membuat preview frontend
  basi setelah ganti file. Nama legacy `{id}.{ext}` jatuh ke basename (R2).
- Stream tanda tangan menyatakan MIME dari bytes, bukan `image/png`
  hardcoded — bytes non-gambar gagal-closed ke `application/octet-stream`
  seperti kembaran fotonya (LOW).
- Cek kuota foto (10 berkas) dan penulisan bytes keduanya di dalam lock:
  unggahan yang kalah balapan 409 SEBELUM ada bytes, jadi tidak ada orphan
  baru untuk prune (O5). Jalur hapus memakai `owned()` dengan pemisahan
  log dangling-pointer vs tamper (MED, O1).
- `PruneOrphanProfilePhotos` menerima bentuk legacy `{id}.{ext}` sehingga
  file teratribusi pemilik tidak ter-strand; file tanpa id pemilik tetap
  tidak pernah dihapus (O2). `AttendancePhotoResize` memakai
  `PrivateMediaPath::inDirectory()` (O4).
- Kontrak OpenAPI: POST `/api/profile/photo` mendokumentasikan 403 & 429,
  GET `/api/signatures/{user}` didokumentasikan, PUT `/api/profile`
  mendokumentasikan 403 — dipin contract test (R3).
- Guard test baru: baca lintas-pemilik (RED→GREEN), `urlFor` versioned,
  409 tanpa bytes, prefix-sibling, batas persis 2000 lulus/2001 tolak,
  DELETE 429 shared bucket, komposisi prune×erase, kuota 9-lulus,
  octet-stream tanda tangan; test limiter yang hanya memeriksa keberadaan
  dihapus.
- Gate: Pint bersih, `tsc --noEmit` bersih, Vitest 77 berkas / 1113 test
  lulus, build sukses, PHPUnit 1410 lulus + 1 skip — 4 kegagalan
  `NumberFormatter` adalah baseline workstation tanpa `ext-intl`.

### Fixed (full-stack, 2026-12-04 — closeout ship review #44)
- Jalur foto kini menegakkan kepemilikan seperti jalur tanda tangan:
  `ProfilePhotoPath::owned()` (`profile-photos/{id}-{token}.{ext}`, charset
  token terbuka) dipakai delete dan replace — baris yang dirusak menunjuk
  file pengguna lain dikarantina (bytes tetap, log `skipped_tampered_path`)
  alih-alih terhapus. Regex prune harian diselaraskan dengan bentuk yang
  sama sehingga tidak ada file yang ter-strand.
- `SignaturePath::resolve()` dan `PrivateMediaPath::resolveAny()` kini
  menegakkan containment realpath: symlink in-root yang menunjuk file
  privat sibling tidak lagi bisa di-embed ke PDF atau di-stream. File yang
  hilang tetap terbaca `''` (kontrak is_file pemanggil tidak berubah).
- FormRequest unggah foto dan tanda tangan diawali `bail`: file oversize
  tidak lagi menghasilkan dua pesan validasi (ukuran + pre-decode) dan
  tidak membaca upload dua kali.
- Baca pointer `fresh()` di dalam lock foto/tanda tangan kini null-safe:
  penghapusan user oleh admin yang berlomba dengan unggah/hapus self-service
  tidak lagi fatal — degradasi ke no-op idempoten.
- Kontrak OpenAPI: 409 (lock per-user) terdokumentasi pada POST dan DELETE
  `/api/profile/photo`, dipin contract test — sebelumnya hanya verb tanda
  tangan yang didokumentasikan.

### Fixed (full-stack, 2026-12-04 — closeout ship review #43)
- Jalur foto profil meniru jalur tanda tangan: lock per-user `photo:{id}`
  menyerialisasi commit pointer unggah/hapus, pointer dibaca DI DALAM lock
  dari baris fresh, dan delete yang balapan dengan re-upload mempertahankan
  bytes baru (invariant double-check pointer).
- Decode berat (tanda tangan) dan store foto dijalankan DI LUAR lock;
  unggahan yang 409 karena lock kontensi membersihkan bytes yang sudah
  ditulisnya — tidak ada orphan baru untuk prune harian.
- Guard pra-decode (pixel bomb + stream terpotong) diekstrak menjadi satu
  predikat `ImageStructure::preDecodeGuard()` — dipakai FormRequest foto,
  FormRequest tanda tangan, `ProfilePhotoStore`, dan `ImageSignatureService`;
  empat salinan tidak bisa lagi saling menyimpang.
- Test integritas JPEG ditambahkan (JPEG valid dinormalisasi; JPEG terpotong
  ditolak sebelum decode) — sebelumnya hanya PNG yang dipin.
- Kontrak OpenAPI: contoh `signature_url` dikoreksi dari path
  `storage/…` (tidak terjangkau) ke route ber-otorisasi `signatures.show`.

### Fixed (full-stack, 2026-12-04 — closeout ship review #41)
- Tanda tangan kini lulus guard integritas yang sama dengan foto profil:
  dimensi header dicek dan pixel budget (`PdfImage::maxDecodedPixels()`)
  ditolak di FormRequest, stream terpotong ditolak `ImageStructure` sebelum
  decode, dan sisa kegagalan decode dipetakan 422 — bukan 500 (menutup loop
  amplifikasi CPU via unggahan malformed berulang).
- Nama file unik memakai `Str::random(12)` (bukan `uniqid()`), lock per-user
  `signature:{id}` (TTL 30s). Decode berat dipindah DI LUAR lock (ship review
  #43): critical section kini hanya baca pointer → commit → unlink
  (milidetik), jadi TTL 30s jauh di atas runtime-nya dan bila lock tetap
  kedaluwarsa degradasinya aman — nama unik menjaga bytes, orphan diambil
  prune harian. Pesan 409 `LockTimeoutException` dibuat generik
  ("pada data Anda") karena lock yang sama dipakai unggah foto.
- `SignaturePath::owned()` menerima nama legacy `signatures/{id}.png` (pra-
  v6.18.0): unggah berikutnya membersihkan file lama, dan `signatures:prune`
  mengumpulkan legacy orphan tak-terreferensi — tidak ada lagi file yang
  permanen tak-bisa-diprune.
- Pointer dibaca DI DALAM lock pada delete: baca di luar lock bisa dinullkan
  commit unggah yang balapan (client menerima URL yang langsung 404).
- Path pada log karantina/kegagalan disanitasi `addcslashes`; asumsi
  single-node lock `CACHE_DRIVER=file` didokumentasikan eksplisit.
- ProfilePage: preview tanda tangan memakai hook `useAuthorizedImageObjectUrl`
  (sama dengan foto) — menghapus mesin fetch manual yang tidak menegakkan
  urutan resolusi (respons terlambat bisa menimpa preview lebih baru dan
  merevoke blob baru); helper `fetchSignatureObjectUrl` dihapus karena tak
  lagi dipakai.
- OpenAPI: POST /api/profile/signature kini mendokumentasikan 403/409/429
  (sebelumnya hanya DELETE) + contract test.
- Bukti: PHPUnit 1363 passed / 4 pre-existing env failures
  (`NumberFormatter`, workstation tanpa `ext-intl`) + Pint clean; Vitest
  1111/1111; typecheck + build hijau.

### Fixed (full-stack, 2026-12-03 — closeout ship review #40)
- `DELETE /api/profile/signature` menghapus file melalui guard `scoped`
  (di dalam `signatures/`, realpath) — pointer tampered yang menunjuk ke
  direktori sibling dikarantina sebagai bukti dan dilog, bukan dihapus
  (konsisten dengan `deletePhoto`/`erasePrivateMedia`).
- Jalur hapus vs unggah tanda tangan kini diserialisasi dengan lock
  per-user (`signature:{id}`), dan nama file tanda tangan dibuat unik per
  unggah (`signatures/{id}-{token}.png`) sehingga unggah baru tidak
  mungkin terhapus oleh DELETE yang balapan; unggah gagal (DB) menghapus
  file barunya dan membiarkan pointer + file lama utuh.
- `POST /api/profile/signature` mendapat bucket throttle khusus
  `profile-signature-upload` (10/menit per user) dan tidak lagi menguras
  bucket `api` 60/menit — sejajar dengan unggah foto profil.
- ProfilePage: `<form>` bersarang (invalid HTML, atribut `data-profile-form`
  mati) diganti satu `<form id="profile-form">` dengan tombol submit footer
  terhubung via atribut `form`; "Perbarui Profil" kini men-seed ulang input
  dari nilai `user` terbaru (mencegah nilai usang menimpa perubahan admin);
  lima blok catch error yang duplikat disatukan ke helper `applyUiError`.
- UsersPage: panel hasil import diumumkan ke screen reader (`role="status"`).
- Bukti: PHPUnit 1338 passed / 4 pre-existing env failures
  (`NumberFormatter`, workstation tanpa `ext-intl`) + Pint clean; Vitest
  1110/1110; typecheck + build hijau.

### Added (full-stack, 2026-12-03 — profile self-service & user actions)
- Jabatan kini admin-only: `PUT /api/profile` hanya menerima `phone` dan
  `rank`; payload yang membawa `position` (termasuk `null` eksplisit) dijawab
  422 dengan pesan domain — klien usang melihat perubahan kontrak, bukan
  sukses palsu. Kontrak OpenAPI naik ke **v6.18.0** (breaking removal).
- Endpoint baru `DELETE /api/profile/signature` (idempoten, selalu 200
  `{signature_url: null}`) meniru pola aman `deletePhoto`: pointer
  `signature_path` dinullkan dan di-commit lebih dulu dalam transaksi; unlink
  hanya sesudah commit dan bila pointer masih null (hapus yang balapan dengan
  unggah ulang tidak menghapus bytes baru); path tamper dilog, tidak pernah
  dihapus; file yang sudah hilang ditoleransi.
- Halaman Profil dibangun ulang menjadi satu lembar (layout mengikuti frame
  Pencil `j31QGi`, konsep saja — komponen tetap animate-ui/shadcn): header
  identitas (avatar + nama + peran·tim + NIP), daftar definisi, dua seksi
  media berdampingan (foto + tanda tangan, masing-masing preview, unggah,
  hapus), dan footer aksi. Alur view-then-edit: "Perbarui Profil" mengubah
  HANYA Telepon dan Pangkat/Golongan menjadi input; "Batal" memulihkan nilai
  server terbaru tanpa request; simpan mengirim `{phone, rank}` saja
  (string kosong → `null`).
- Kolom Aksi Manajemen User kini dropdown (pola TeamsPage): "Perbarui"
  (gate `user.update`, navigasi ke form edit) dan "Hapus" (gate
  `user.delete`, dialog konfirmasi yang sama); kolom tampil bila pemegang
  salah satu permission, item hanya bila permissionnya dipegang. Link nama
  ke edit dipertahankan.
- Bukti: PHPUnit 1328 passed / 4 pre-existing env failures (`NumberFormatter`
  tanpa `ext-intl` di workstation) + Pint clean; Vitest 1107/1107,
  typecheck + build hijau.

### Fixed (full-stack, 2026-11-30 — format biaya Rupiah)
- Nilai biaya paket perubahan kini memakai satu helper format Rupiah yang sama
  di detail UI dan PDF implementasi, sehingga `15000000.00` tampil sebagai
  `Rp 15.000.000,00` dan mudah dibaca. Formatnya memakai `NumberFormatter`,
  sehingga image produksi kini meng-install ekstensi `intl` dan composer
  mendeklarasikan `ext-intl`.

### Fixed (full-stack, 2026-12-02 — closeout ship review #39)
- Monitoring payload narrowed: `GET /api/admin/wfh/monitoring` no longer
  returns the `not_checked_in` user roster (the board only used the count in
  `stats.not_checked_in`). This removes an unbounded query and a PII-adjacent
  name+team list per load. OpenAPI bumped to 6.17.8; clients must switch to
  `data.stats.not_checked_in`.
- `POST /api/admin/wfh/remind` now rejects a future `date` with 422
  (`before_or_equal:today`), and `user_ids.*` is bounded to 1..2147483647
  so out-of-range ids answer 422 instead of reaching PostgreSQL as a 22003.
- Reminder dialog: client selection is capped at 100 recipients (matching
  the server limit) with a visible warning, and a `sent=0` result now shows
  a dedicated "already reminded" message instead of "0 reminders sent".
- Date navigation: the board date can no longer move past today (picker
  `maxDate`, next-day disabled, "Hari ini" re-reads today at click time).
- Cron diagnostics: `completed_at` is stamped with the actual completion
  time instead of the claim token.

### Fixed (full-stack, 2026-12-01 — closeout ship review #38)
- Kontrak OpenAPI kini cocok dengan perilaku v6.17.6 (naik ke 6.17.7, docs
  only): blok `403` endpoint remind hanya mendokumentasikan permission dan
  penolakan scope level-aktor, sedangkan `422` mendokumentasikan satu pesan
  penolakan audiens yang seragam; docblock `team_id` monitoring
  mendokumentasikan role gate fail-closed (non-KB/KT → 403 untuk setiap id
  eksplisit).
- Wording "aktor lain jatuh ke cakupan timnya sendiri" dikoreksi di CHANGELOG,
  docblock trait scope, dan komentar test: perilakunya fail closed, bukan
  fallback — papan tim sendiri dicapai dengan mengosongkan filter `team_id`.
- Gap test ship review #38 ditutup: race dua reclaimer klaim yatim (mem-pin
  CAS sebagai satu UPDATE, mutan untuk refactor read-then-update), batas
  keusangan 15 menit persis (strict `<`), `completed_at` pada run audiens
  kosong, uniformity non-admin unknown-vs-out-of-scope di
  `/admin/wfh/reports`, papan tim sendiri positif untuk staf, pin unique
  index `wfh_reminder_dispatches.dispatch_date`, dan guard kontrak
  `ShouldQueue` yang menjadi dasar batas 15 menit.
- `rejectionFor` yang tidak lagi memakai parameternya di-inline ke call-site
  (obral satu query dihapus), dan `clone` redundan pada perhitungan token
  kedaluwarsa dihapus.

### Fixed (full-stack, 2026-12-01 — closeout ship review #37)
- Cron `wfh:send-reminders`: klaim harian kini punya siklus hidup penuh.
  Kolom `completed_at` (migration baru) membedakan hari yang SELESAI dari
  klaim yatim yang ditinggal proses mati keras (OOM/kill -9/restart deploy)
  di antara klaim dan pengiriman — sebelumnya hari itu tertutup permanen
  tanpa kirim dan tanpa error. Klaim yatim (`completed_at` NULL, lebih tua
  dari 15 menit) diambil alih lewat compare-and-swap pada `dispatched_at`,
  sehingga hari tetap terkirim; klaim segar tidak pernah dicuri dan hari
  selesai tidak pernah dibuka ulang. Kegagalan kirim tetap melepas klaim
  (token-scoped) — at-least-once untuk kegagalan terkontrol dipertahankan.
- Klaim SQL dipindah ke `WfhRepositoryInterface::claimDispatchDate`
  (berdampingan dengan `insertOrIgnoreReminderSends`): command tidak lagi
  memegang salinan kedua pola raw-SQL `ON CONFLICT ... RETURNING`.
- `POST /admin/wfh/reports` tidak lagi memakai `exists:teams,id` — oracle
  eksistensi tim terakhir pada permission `wfh.monitoring.view` ditutup
  (endpoint monitoring/remind sudah ditutup di #36). Tim tak-dikenal kini
  menjawab 200 dengan daftar kosong, bukan 422; nilai 0/negatif/di atas
  int4 tetap 422.
- Penolakan guard `POST /admin/wfh/remind` diseragamkan: satu status (422)
  dan satu pesan untuk semua alasan (luar cakupan, tidak aktif, sudah
  mengirim, tidak ditemukan/soft-deleted). Perbedaan status/pesan antar
  cabang sebelumnya adalah oracle state user-id bagi pemegang
  `wfh.monitoring.view`.
- Filter `team_id` eksplisit di monitoring kini di-role-gate sesuai
  docblock: hanya kepala_bidang (tim mana pun di bidangnya) dan kepala_tim
  (tim terpimpin pertamanya) yang boleh menetapkan `team_id`; aktor lain
  mendapat 403 untuk SETIAP `team_id` eksplisit — termasuk timnya sendiri
  (fail closed; papan tim sendiri dicapai dengan mengosongkan filter).
- OpenAPI naik ke 6.17.6 (semantik penolakan remind + rule `team_id`
  reports). `npm audit fix` untuk rantai dev (`cross-spawn`, `minimatch`
  via `shadcn`→`ts-morph`); `npm audit --omit=dev` tetap nol.

### Fixed (full-stack, 2026-11-30 — closeout ship review #36)
- Cron `wfh:send-reminders` single-flight kini klaim atomik pada slot
  `wfh_reminder_dispatches` (`ON CONFLICT DO NOTHING RETURNING`) yang
  ditulis SEBELUM pengiriman, bukan `Cache::lock` ber-TTL 60 detik yang
  host-local dan bisa kadaluarsa di tengah kirim lambat: satu worker
  pemenang pada skala berapa pun dan cache driver mana pun. Klaim dilepas
  bila kirim melempar exception, sehingga run berikutnya mencoba ulang
  audiens (at-least-once untuk kegagalan terkontrol). CATATAN: klaim yang
  ditinggal proses mati keras (OOM/kill -9/restart) TIDAK dilepas pada
  revisi ini — hari tertutup tanpa kirim; diperbaiki di closeout #37
  (`completed_at` + pengambilalihan klaim yatim).
- `team_id` pada monitoring/remind tidak lagi memakai `exists:teams,id`:
  422 untuk tim tak-dikenal vs 403 untuk tim luar-cakupan adalah oracle
  eksistensi tim bagi setiap pemegang `wfh.monitoring.view` (dan remind
  membuang `team_id`-nya). Tim tak-dikenal kini menjawab sama dengan tim
  luar-cakupan (403 non-admin, admin mengabaikan filter); nilai 0/negatif/
  di atas bigint tetap 422.
- Guard regresi kebocoran payload monitoring kini dipin di level respons
  (`assertArrayNotHasKey` atas nip/email/phone/is_active pada baris
  papan), plus asersi identitas penerima pada test race parsial remind,
  dan test validasi `team_id` tanpa oracle.
- Dependency: `laravel/framework` 12.74.0, `symfony/http-foundation`
  7.4.25, `symfony/yaml` 8.1.13 — `composer audit` dan `npm audit` nol
  advisory (sebelumnya 14 advisory composer, termasuk CVE-2026-135802
  host-header http-foundation).

### Fixed (full-stack, 2026-11-30 — closeout ship review #35)
- `POST /admin/wfh/remind` kini membangun `sent` dari baris yang insert-nya
  sendiri tulis (`ON CONFLICT DO NOTHING RETURNING user_id`), bukan dari
  re-query existence: pada race parsial dua aktor, pihak yang kalah tidak
  lagi mengirim ulang email ke penerima yang sudah dikirim pihak pemenang
  (per-recipient cap kini benar-benar tertutup). Test race parsial kini
  mematerialisasi baris pemenang sehingga implementasi lama gagal, dan
  kontrak `insertOrIgnoreReminderSends` dipin di level repositori.
- Deklarasi `getUsersWithoutReport` di `WfhRepositoryInterface` kembali
  terikat kontrak — docblock yang tidak tertutup sebelumnya menelan
  signature method secara diam-diam.
- Klaim "eligibility dalam transaksi menutup race submit" dikoreksi: READ
  COMMITTED hanya mengecilkan window, tidak menutupnya (didokumentasikan
  di komentar produksi).
- `team_id` pada monitoring/remind kini `exists:teams,id` + `min:1` —
  tim tidak dikenal menjawab 422, bukan 403.
- Cron `wfh:send-reminders` memakai `Cache::lock` single-flight sehingga
  dua worker yang menyala bersamaan tidak lagi mengirim audiens penuh dua
  kali (aktif penuh saat cache store bersama; saat ini per-proses).
- Delta tren sisi window sebelumnya kini satu query grouped, bukan tujuh
  query per hari.
- Payload monitoring kini minimal: `MonitoringUser` hanya `id`, `name`,
  `team_id`, `team` — email, telepon, NIP, pangkat, jabatan, dan
  `is_active` tidak lagi dikirim karena daftar ini mengidentifikasi orang
  sebagai belum patuh (data minimization, ship review #35 Medium). Kontrak
  naik ke OpenAPI v6.17.5; field yang dihapus tidak pernah dirender UI.
- Test: guard `formatLongDate`/`initials`, fallback "Laporan Terbaru"
  gagal, subtitle non-hari-ini, guard respons board basi, dan header
  kontrak dialog pengingat dikoreksi ke perilaku B4.

### Fixed (full-stack, 2026-11-30 — closeout ship review #34 wfh monitoring)
- Insert baris audit pengingat kini `insertOrIgnore` terhadap unique
  `(user_id, report_date)`: pada race dua aktor konkuren, pihak yang kalah
  dilewati senyap (batch berkurang ke pemenang), bukan gagal 500 via 23505.
- Email pengingat kini dikirim SETELAH transaksi audit commit — jaminan
  audit "satu pengingat per penerima per tanggal" tidak lagi bergantung pada
  queue driver transaksional (redis/sqs tidak lagi meninggalkan email
  yatim tanpa baris audit). Kegagalan dispatch setelah commit adalah
  over-recording yang disengaja (baris tetap, email mungkin tidak keluar).
- `user_ids` pada `POST /admin/wfh/remind` kini menolak duplikat (422,
  `distinct`) alih-alih diam-diam dedup, sehingga batas 100 terdokumentasi
  menghitung penerima unik.
- `trend_delta` kini memakai ukuran yang sama di kedua sisi (jumlah
  distinct-user harian), konsisten dengan bar chart; sebelumnya numerator
  per-hari dibanding denominator distinct seluruh window sehingga persen
  tidak apples-to-apples.
- `rejectionFor` memakai predicate scope bersama (`userInMonitoringScope`)
  yang sama dengan query eligibility — klasifikasi 403/422 tidak bisa
  drift dari aturan eligibility.
- Kontrak diperbarui ke OpenAPI v6.17.4: `uniqueItems: true` pada
  `RemindWfhRequest.user_ids`, deskripsi `sent` mencakup cap konkurensi,
  dan catatan dispatch-after-commit.

### Added (full-stack, 2026-11-29 — dashboard monitoring WFH)
- Tab "Papan Harian" halaman Monitoring WFH dibangun ulang mengikuti desain
  Pencil: kartu navigasi tanggal (ringkasan, prev/next, "Hari ini"), tren
  kepatuhan 7 hari kerja dengan delta, donut Patuh vs Tidak Patuh, kartu
  "Perlu Perhatian" dengan dialog pengingat, kartu kepatuhan per tim dengan
  progress bar dua segmen, dan tabel Laporan Terbaru (≤10 baris) dengan
  hand-off "Lihat semua" yang membawa tanggal terpilih ke tab Semua Laporan.
- Kepatuhan kini berarti laporan tersubmit (pending/approved); absensi hanya
  informasional di baris ringkasan tanggal dan statistik "Tidak absen".
  Semua angka hanya menghitung user aktif.
- `GET /admin/wfh/monitoring` diperkaya dengan `teams`, `stats`, `trend`,
  `trend_delta`, dan `attention_total`; `no_report` kini berarti "belum
  submit" (draft/rejected/tanpa laporan) dan menjadi sumber tunggal dialog
  perhatian. Field lama tetap.
- Endpoint baru `POST /admin/wfh/remind`: kirim pengingat per-baris atau
  bulk (≤100 user) dengan guard scope lintas bidang (403) dan guard audiens
  all-or-nothing (user yang sudah submit menolak seluruh seleksi); bebas
  waktu (jendela waktu tetap milik cron `wfh:send-reminders`); audit ke
  tabel baru `wfh_reminder_sends`; email reason-free yang menyebut tanggal.
- Kontrak diperbarui ke OpenAPI v6.17.0 (skema `MonitoringTeam`,
  `MonitoringStats`, `MonitoringTrendDay`, perluasan
  `WfhMonitoringResponse`, operasi `remindWfhUsers`).

### Fixed (backend, 2026-11-30 — temuan ship #33: resize foto presensi legacy)
- `media:resize-attendance` kini memproses baris legacy yang filenya hanya
  ada di disk `public`: `PrivateMediaPath::resolveExistingAny()` membaca
  file di disk tempat ia benar-benar ada, dan `scopedExistingAny()`
  mempertahankan guard anti-escape (realpath) tanpa menolak realpath milik
  disk publik. Sebelumnya `scoped()` menolak baris tersebut sehingga command
  melewatkan (dan melaporkan sukses); `resolveAny()` plus `put()` pada disk
  privat dengan `throw => false` diam-diam tidak menulis apa pun.
- `AttendancePhotoResize::store()` kini melempar `InvalidArgumentException`
  saat disk menolak penulisan (`put()` return false) — kegagalan simpan tidak
  lagi dilaporkan sebagai sukses.
- Tes regresi: `PrivateMediaPathLegacyTest` (5 kasus, termasuk symlink
  escape) dan `test_store_throws_when_the_private_disk_rejects_the_write`.

### Fixed (frontend, 2026-11-30 — temuan ship #33: jam kegiatan + timeout suite)
- `formatDisplayTime` (editor kegiatan) mengekstrak jam tersimpan dari string
  (`H:i` kontrak maupun timestamp ISO legacy) tanpa konversi `Date`/zona
  proses — jam tampil konsisten di mesin UTC maupun Asia/Jakarta.
- Vitest `testTimeout` dinaikkan ke 20 dtk: test formulir/tabel menjalankan
  interaksi user-event sungguhan lewat portal Radix (pemilih tanggal
  menavigasi bulan satu klik sekaligus), 6–14 dtk per test pada mesin
  berbeban — melewati default 5 dtk sehingga seluruh file gagal padahal
  kodenya benar. Suite penuh kini 1072/1072 hijau.
- Tes regresi: `formatDisplayTime tidak bergantung zona waktu proses`.

### Fixed (full-stack, 2026-11-30 — closeout ship review wfh monitoring)
- Kontrak `date` pada `GET /admin/wfh/monitoring` dan `POST /admin/wfh/remind`
  kini ketat `Y-m-d` (`date_format:Y-m-d`); format lain menjawab 422, bukan
  menabrak kolom date PostgreSQL (500).
- `POST /admin/wfh/remind` dibatasi 6 permintaan/menit per aktor (429) —
  satu permintaan mengantre hingga 100 email; tanpa bucket khusus satu aktor
  bisa membanjiri kotak masuk rekan lewat replay.
- Guard all-or-nothing berurutan: di luar cakupan (403) → tidak aktif (422)
  → sudah submit (422); id tak ditemukan/terhapus menjawab 422 "tidak
  ditemukan", bukan salah diklasifikasi "sudah mengirimkan". Duplikat id
  dalam satu permintaan dideduplikasi. Audit + dispatch dibungkus transaksi.
- Agregat kepatuhan mengecualikan user soft-deleted di semua seksi:
  `stats.non_compliant` selalu = `attention_total`.
- `trend_delta` dibulatkan 1 desimal; kartu tren menampilkan placeholder
  saat jendela hari kerja kosong.
- Dialog pengingat: konfirmasi "N pengingat terkirim" kini terlihat (tetap
  terbuka, `role="status"`), semua jalur tutup (Esc/overlay/X/Tutup) me-reset
  state, dan klik ganda saat pengiriman in-flight diabaikan.
- Kontrak diperbarui ke OpenAPI v6.17.1.

### Fixed (full-stack, 2026-11-30 — closeout ship review #32 wfh monitoring)
- Dialog pengingat anti double-submit kini benar-benar tertutup di semua
  jalur: state direset juga saat dialog dibuka, respons in-flight dari sesi
  yang sudah ditutup dibuang (token sesi), dan setelah batch sukses tombol
  kirim tetap disabled sampai dialog ditutup — re-select baris tidak lagi
  bisa mengirim batch kedua dengan label "Terkirim" yang basi.
- Hand-off "Lihat semua" ke tab Semua Laporan kini ikut mereset `per_page`
  agar select footer tidak menampilkan nilai yang tidak dipakai server.
- `wfh_reminder_sends` + dispatch email dibungkus transaksi dengan test
  regresi: dispatch yang gagal me-roll-back baris audit dan menjawab 500
  generik; endpoint remind kini teruji menolak aktor tanpa permission
  `wfh.monitoring.view` (staf).
- Predicate "belum lapor" (report_date + status LIVE) diekstrak ke satu
  helper bersama agar daftar perhatian dan seleksi remind tak bisa drift.
- Helper `todayLocal` direname `formatLocalYmd` — ia memformat tanggal
  arbitrer, bukan hanya hari ini.
- Kontrak diperbarui ke OpenAPI v6.17.2: `RemindWfhResponse.sent`
  dideskripsikan sebagai jumlah user unik (konsisten dengan dedupe v6.17.1),
  response `429` dideklarasikan pada operasi remind, dan deskripsi 422
  mencakup cabang "tidak ditemukan".

### Fixed (frontend, 2026-11-29 — affordance sort selalu terlihat)
- Header kolom sortable kini menampilkan chevron netral (`ChevronsUpDown`)
  sejak awal, tanpa perlu mengklik kolom dulu. Sebelumnya indikator arah
  hanya muncul setelah kolom aktif, sehingga user tidak tahu kolom mana
  yang mendukung sorting. Chevron arah (`ChevronUp`/`ChevronDown`) tetap
  menggantikan chevron netral pada kolom aktif.

### Fixed (full-stack, 2026-11-29 - tuntas temuan ship review #28)
- `Terapkan` filter di halaman Laporan WFH tidak lagi membuang sort aktif:
  sebelumnya mengurutkan lalu memfilter mengembalikan urutan default sementara
  header kolom tetap menampilkan indikator sort (chevron + `aria-sort`).
- Memilih "Per halaman" lalu paginate atau sort tidak lagi diam-diam kembali
  ke default 15 di halaman Monitoring dan Laporan Tim; nilai terpilih kini
  terbawa (desinkronisasi kelas #22/#23).
- `?sort[]=x` / `?direction[]=asc` pada lima endpoint yang tervalidasi (WFH pribadi,
  monitoring, laporan tim, paket perubahan, users) kini jatuh diam ke default
  endpoint dengan 200, bukan 422 — konsisten dengan spesifikasi "invalid
  input never 4xx" di semua endpoint sort.
- Test initial-state `changePackageSlice` dikembalikan asersi `current` dan
  `changeTypes` yang terhapus saat wiring sort; tambah coverage wajib SPEC:
  sort pada hasil kosong tetap 200 + list kosong.

### Added (full-stack, 2026-11-29 — sort server-side lintas modul daftar)
- Tujuh endpoint daftar kini menerima `sort` + `direction`: WFH pribadi,
  monitoring admin, laporan tim, paket perubahan, users, tim, dan anggota tim
  (detail tim mengurutkan `members[]` lewat endpoint yang sama). Kolom di luar
  whitelist dan arah selain `asc`/`desc` jatuh diam ke default endpoint (200,
  bukan 422); `id` jadi tie-breaker agar urutan stabil lintas halaman. Default
  tidak berubah bagi pemakai yang tidak menyentuh sort.
- Tujuh halaman mendapat header kolom sortable (`aria-sort` + indikator arah);
  mengubah sort mereset halaman ke 1 dan filter aktif tetap terbawa.
- Kontrak diperbarui ke OpenAPI v6.16.0 dengan param baru pada kedelapan
  operasi list/detail plus enum `sort` per endpoint; setiap repository
  me-recheck pair `sort`/`direction` lewat `safeOrder` di boundary SQL, dan
  `SortByContractTest` menjaga drift kontrak (enum OpenAPI = whitelist).
### Fixed (full-stack, 2026-11-29 — tuntas temuan ship review #31)
- `ProfilePhotoPath::scoped()` kini memverifikasi `realpath()` terhadap direktori
  yang diminta, bukan hanya root disk. Tautan simbolik di `profile-photos/`
  yang mengarah ke `signatures/` tidak lagi bisa dibaca, dihapus, atau dihapus
  saat akun dihapus. `PrivateMediaPath::scoped()` mendapat pemeriksaan yang
  sama untuk penghapusan media privat.
- Pemeriksaan struktur JPEG kini memvalidasi panjang segmen SOF sebelum
  menerimanya; berkas dengan SOF terpotong ditolak 422 sebelum GD decode.
  Komentar validasi PNG tidak lagi mengklaim pemeriksaan CRC yang tidak ada.
- Test REGRED baru: symlink sibling (unit + stream + delete + erasure), SOF
  terpotong, pixel bomb ber-byte lengkap, grace window prune, jadwal harian,
  pengecualian bucket limiter hanya untuk POST, dan fallback MIME GIF. Test
  double-submit `ProfilePage` kini memanggil handler secara langsung dan
  dibuktikan gagal saat guard dihapus (mutasi RED).
- Bukti: Pint + tsc hijau; test backend terfokus hijau (semua file yang diubah);
  PHPUnit penuh 1 gagal pre-existing di `ResizeAttendancePhotosTest.php:109`
  (`getimagesize` pada fixture yang tidak dibuat), gagal sama di base `a0db5a1`;
  Vitest Profil 27/27, Dashboard 19/19 isolasi; dua file FE (ChangePackageFormPage,
  DashboardPage) tetap flake saat suite penuh dan terverifikasi sama di base.


### Fixed (full-stack, 2026-11-29 — tuntas temuan ship review #29/#30)
- `InvalidArgumentException` generik kembali dipetakan 500 dengan pesan
  generik; tidak ada class/path internal yang bocor ke klien. Semua kegagalan
  input foto profil memakai `ValidationException` ber-`errors.photo`, sehingga
  UI menampilkan `FieldError` per field. Kontrak OpenAPI naik ke v6.15.2.
- Gambar terpotong/rusak ditolak lebih awal oleh pemeriksaan struktur byte
  (PNG/JPEG/WebP lengkap) sebelum GD decoding; pixel bomb tetap ditolak lebih
  dulu berdasarkan dimensi yang dideklarasikan.
- Penghapusan foto mengubah pointer DB lebih dulu, baru menghapus berkas:
  kegagalan DB tidak lagi meninggalkan pointer ke berkas yang sudah hilang.
- Upload foto profil memakai bucket limiter khusus 10/menit tanpa ikut
  memakai bucket `api` 60/menit; kuota per-user berhenti lebih awal saat batas
  tercapai.
- Streaming foto hanya melayani path berskema `profile-photos/` dan
  menentukan `Content-Type` dari byte gambar (fail-closed ke
  `application/octet-stream` untuk data bukan gambar).
- Penghapusan akun menghapus pointer media privat pada baris soft-deleted,
  sehingga `profile-photos:prune` dapat mengambil berkas yatim. Perintah prune
  kini punya `--dry-run`, filter nama berkas milik pengguna, grace window 60
  detik, dan dijadwalkan harian.
- Bukti: test REGRED baru untuk 500 generik, 422 per-field, bucket terpisah,
  delete gagal, sibling path, MIME dari byte, erasure soft-delete, dry-run,
  polyglot, route-param, double-submit FE, dan 401/403 tanpa console.warn.

### Fixed (full-stack, 2026-11-29 — tuntas temuan ship review #28)
- Unggah dengan header gambar terpotong/rusak kini ditolak 422 dengan pesan
  domain, bukan 500: validasi dan `ProfilePhotoStore` memeriksa struktur byte
  gambar sebelum GD decoding (lihat entri #29/#30 untuk pemetaan exception).
- `ProfilePhotoPath` kini memverifikasi `realpath()` di bawah disk privat dan
  menolak symlink yang keluar dari root; hapus foto hanya menerima path
  berskema `profile-photos/`, sehingga baris yang dimanipulasi tidak bisa
  membaca atau menghapus berkas di direktori lain.
- Upload foto profil punya pembatas khusus 10/menit per user dan kuota 10
  berkas; `Content-Type` stream ditentukan dari ekstensi tersimpan.
- Penghapusan akun kini menghapus berkas foto/tanda tangan privat;
  `profile-photos:prune` membersihkan berkas yatim. Gagal replace/delete DB
  tidak lagi meninggalkan berkas yatim atau pointer ke berkas terhapus.
- Race Redux foto profil tidak lagi menimpa edit profil bersamaan; hook object
  URL membatalkan fetch usang, validasi WebP tidak bergantung identitas objek,
  dan kontrak OpenAPI diperbarui ke v6.15.1.
- Bukti tambahan: test REGRED untuk 500 gambar rusak, symlink, traversal,
  kuota/throttle, erasure, kompensasi gagal, JPEG/WebP, ratio, dan race FE;
  seluruh gate hijau setelah perbaikan.

### Added (2026-11-29 — profile-photo + webp-evaluation)
- Modul **`profile-photo`**: pengguna dapat mengunggah, mengganti, dan
  menghapus foto profil dari halaman profil; gambar disimpan privat di disk
  `local`, diturunkan ke sisi terpanjang 256 px tanpa mengubah format sumber,
  dan dibaca lewat `GET /api/profile-photos/{user}` ber-otorisasi (self atau
  `user.manage`, `no-store`). `UserResource` mengirim `photo_url` hanya untuk
  viewer yang berhak; header menampilkan foto dengan fallback inisial.
- Kontrak API `postman/specs/openapi.yaml` v6.15.1 mendokumentasikan
  `POST|DELETE /api/profile/photo` dan `GET /api/profile-photos/{user}`.
- Modul **`webp-evaluation`**: `WEBP-RESEARCH.md` memuat pengukuran ukuran,
  encode, PSNR, alpha, dan render PDF untuk empat fixture; rekomendasi akhir
  **JANGAN** mengubah format tersimpan. Ringkasan ada di `PERF-LEDGER.md`.
- Bukti: PHPUnit 1109 tests / 3531 assertions OK (2 deprecations), Pint clean,
  typecheck + build hijau; Vitest 957/959 dengan 2 timeout pre-existing
  `ChangePackageFormPage` (42/42 lolos isolasi); smoke browser unggah PNG →
  blob 256 px lalu hapus → fallback inisial (lihat `CAPABILITY-MAP.md`).

### Fixed (full-stack, 2026-11-28 — tuntas temuan ship review #27)
- `is_leader` pada `/api/admin/organization/teams/{id}` kini benar: resource
  detail menyuntikkan `leader_id` ke baris anggota, sama seperti endpoint
  anggota. Sebelumnya lencana "Ketua" dan tombol aksi mengikuti field yang
  selalu `false`.
- Laporan tim terarsip tetap terbaca setelah timnya di-soft-delete:
  `WfhTeamReport::team()` memakai `withTrashed()`, jadi halaman detail/ekspor
  tidak 500 dan filter bidang tidak kehilangan baris.
- Update tim dengan `leader_id: null` benar-benar melepas ketua tanpa
  mengeluarkan user dari tim; sebelumnya null dianggap "tidak berubah".
- `users.team_id` menolak tim yang sudah dihapus (create + update), dan
  `team_id`/`leader_id`/`head_id` non-skalar dijawab 422, bukan 500.
- Offboarding tidak lagi bisa dilewati dengan `is_active` berbentuk `0` /
  `"false"`: flag dinormalisasi sebelum guard cabut-token dan demosi ketua.
- Picker `/api/users` tidak lagi memuat user terhapus, dan `%` / `_` pada `q`
  dicocokkan literal (escape LIKE), bukan wildcard.
- `organization.manage` masuk daftar permission kritis untuk role terproteksi:
  admin tidak bisa mengunci dirinya keluar dari halaman perbaikan organisasi.
- **Scoping tulis** (security Medium #1): `POST/PUT` tim, `PUT` bidang, dan
  bulk-assign anggota memakai `ScopedLiveUserRule` — ketua/anggota/kepala
  bidang hanya bisa dipilih dari bidang pemanggil (atau tanpa tim). Sebelumnya
  kepala bidang bisa menarik admin bidang lain menjadi ketua timnya. Pemanggil
  tanpa bidang tidak bisa menetapkan siapa pun (scope kosong ≠ akses penuh).
- Frontend Tim/Detail Tim: hapus tim kembali ke daftar, tombol "Lepas ketua",
  refresh memuat ulang daftar tim sehingga peringatan pindah tidak memakai data
  basi, dan tombol "Jadikan ketua" tidak lagi dirender untuk ketua aktif.

### Fixed (full-stack, 2026-11-28 — tuntas temuan ship review #26)
- Semua perubahan `users.team_id` dan offboarding (hapus user, hapus tim,
  import) kini lewat `TeamMembershipService` dalam satu transaksi — invarian
  "ketua selalu anggota timnya" tidak bisa sobek oleh aksi admin paralel.
  Dikunci test `TeamMembershipServiceTest` + `OrganizationTeamTest`.
- Endpoint picker `/api/users` kini ter-batas: `q` (cari nama/NIP,
  case-insensitive), `limit` (1..100, default 100, urut nama) — halaman
  organisasi memfilter di server, bukan memuat seluruh user lalu memilah di
  browser. Kandidat tanpa tim hanya untuk pemegang `organization.manage`.
  Kontrak di OpenAPI v6.13.0.
- Response bulk-assign anggota kini membawa `is_leader` seperti daftar
  anggota biasa (proyeksi tidak lagi membaca route request).
- Validasi diperketat: ketua/anggota tim harus user aktif non-terhapus,
  hapus admin transaksional, field tanpa baris menjawab 404 ramah, update
  tanpa perubahan tidak menggeser `updated_at`, nama bidang unik antar
  bidang hidup.
- Cakupan uji baru: tamu 401 di 9 route organisasi, urutan alfabetis
  daftar anggota, migrasi rename bidang no-op di tabel kosong, import
  nama tim yang di-recreate mengarah ke tim baru (nama tim terhapus tetap
  dilaporkan tak dikenal), alur tambah anggota + toast error di FE.

### Added (full-stack, 2026-11-28 — organization-management)
- Modul **Organisasi** untuk admin (permission `organization.manage`):
  kelola bidang, tim, dan keanggotaan tim lewat sidebar "Organisasi"
  (submenu Bidang dan Tim).
  - Halaman **Bidang** (`/organization/field`): rename bidang dan tunjuk /
    kosongkan kepala bidang. Picker admin kini juga memuat user aktif yang
    belum punya tim (kandidat kepala bidang / ketua tim).
  - Halaman **Tim** (`/organization/teams`) + **Detail Tim**
    (`/organization/teams/:id`): buat, rename, ganti ketua (dengan peringatan
    pindah tim), keluarkan anggota, dan bulk move anggota antar tim. Ketua
    selalu anggota timnya; memindahkan ketua keluar mengosongkan
    kepemimpinan tim lamanya.
  - Hapus tim bersifat **soft delete**: anggota dan ketua dilepas, tetapi
    arsip laporan WFH tim tetap utuh; nama tim yang terhapus boleh dipakai
    lagi (import user memetakan tim berdasarkan nama).
- Kontrak API tercatat di `postman/specs/openapi.yaml` v6.12.0 (tag
  `Organization`); pesan error import tim tak dikenal kini mengarahkan admin
  membuat tim terlebih dahulu.
### Fixed (backend + frontend, 2026-11-28 — tuntas temuan ship review #26)
- Trim tanda tangan kembali memindai tiap piksel. Eksperimen grid scan 4 px
  melewatkan goresan di luar grid (299 dari 300 fixture) dan mengubah hasil
  crop; karena total waktu `normalize()` praktis tidak berubah, optimasi
  dibatalkan. Test `ImageSignatureServiceTest` sekarang mengunci titik
  off-grid yang gagal pada implementasi grid scan.
- Foto presensi PNG kini mempertahankan kanal alpha saat diperkecil (sebelum
  ini alpha 127 menjadi 0). Format sumber JPEG/PNG/WebP tetap dipertahankan;
  konten rusak tetap disimpan apa adanya dan foto sudah ≤600 px tidak
  di-encode ulang.
- `media:resize-attendance` kini hanya menyentuh path berprefix
  `attendances/`, memproses data per chunk, mengisolasi baris pixel-bomb
  (baris berikutnya tetap diproses), dan melaporkan `diubah`/`dilewati`/
  `gagal` secara jujur; `--dry-run` tidak lagi mengklaim "diubah".
- Upload foto presensi dengan header dimensi di atas budget dekode kini
  ditolak 422 oleh rule validasi bersama, bukan 500 dari helper. Kedua jalur
  upload (create report dan append attendance) memakai rule yang sama.
- Test yang sebelumnya vacuous diperkuat: query-count admin kini membuktikan
  log query tidak kosong, memuat leader lewat `IN (...)`, dan memeriksa
  payload; assertion konstanta 16_000_000 diganti uji batas N/N+1.

### Changed (frontend, 2026-11-28 — ship review #26)
- Chunk `TrendChart` (recharts) kini dimuat hanya saat data trend tersedia,
  dengan skeleton berukuran tetap saat chunk sedang dimuat — sebelumnya chunk
  diminta pada setiap mount halaman beranda.

### Fixed (backend, 2026-11-28 — tuntas temuan ship review #25)
- Memindah `report_date` draft via `PUT /api/wfh/reports/{report}` kini
  menyinkronkan `date` baris absensinya dalam transaksi yang sama — sebelumnya
  baris absensi tetap pada tanggal lama, sehingga lookup `(user_id, date)`
  meleset, papan monitoring menghitung user "punya absensi" di hari tanpa
  laporan, dan PDF approved mencetak bukti bertanggal salah. Invarian
  "attendance.date = report_date" kini dijaga di kedua jalur tulis (copy
  prefill sudah melakukannya). Dikunci test `ReportStoreUpdateTest`.
- Copy prefill koreksi kini menolak menyalin link non-https dari arsip
  rejected — jalur copy adalah write path ketiga selain POST/PUT, dan aturan
  boundary https-only tidak boleh dilewati link warisan. Dikunci test
  `RejectedReportCorrectionTest`.
- Cakupan uji baru: fail-fast migrasi kunci tanggal (dua laporan aktif satu
  (user, tanggal) → `RuntimeException` dengan daftar pasangan —
  `SchemaRelationshipTest`), cabang `pending` jawaban tanggal terkunci via
  PUT (`ReportStoreUpdateTest`), dan guard submit lintas-laporan vs sibling
  `approved` di level HTTP (422 + pesan domain + draft tetap draft —
  `SubmitContentGuardTest`).

### Added (frontend, 2026-11-28 — wfh-ux-remediation, report actions)
- Shortcut "Buat Laporan Perbaikan" di halaman detail laporan WFH berstatus
  `rejected` (hanya pemilik): membuat draft koreksi via `POST /api/wfh/reports`
  dengan `report_date` laporan rejected, lalu langsung menavigasi ke draft
  hasil prefill. Pesan 422 dari server (tanggal terkunci) tampil sebagai pesan.
- Kolom "Aksi" opt-in di daftar laporan WFH personal (`/wfh`): dropdown per
  baris berisi Detail, Edit (draft + `wfh.report.update`), Hapus (draft +
  `wfh.report.delete`), Unduh PDF (`pending|approved` +
  `wfh.report.export_pdf`). Item yang tak diizinkan tidak dirender; klik baris
  tetap membuka detail; papan Monitoring tidak berubah.

### Changed (backend, 2026-11-28 — wfh-ux-remediation, correction prefill)
- Absensi laporan WFH kini dimiliki per-laporan: unique index
  `(report_id, session)` menggantikan `(user_id, date, session)`; index
  partial laporan diperluas ke `status IN ('draft','pending','approved')`
  sehingga satu tanggal hanya boleh punya satu laporan non-rejected (arsip
  rejected tidak mengunci). Migration fail-fast dengan daftar collision dan
  menghapus baris absensi yatim (`report_id` NULL).
- `POST /api/wfh/reports` kini menyalin (copy, bukan move) kegiatan + link
  dan absensi + file foto dari laporan rejected terbaru untuk (user, tanggal)
  yang sama — draft koreksi terisi penuh tanpa mengetik ulang; arsip rejected
  tetap utuh. Konflik sesi menolak pembuatan tanpa file yatim.

### Fixed (backend, 2026-11-28 — ship review #24)
- Menghapus draft WFH kini membebaskan tanggalnya: unique index
  `wfh_reports_active_draft_unique` mengecualikan baris soft-deleted
  (`deleted_at IS NULL`), sehingga hapus-draft → buat-ulang untuk tanggal yang
  sama tidak lagi tertahan 422 "sudah terkunci" selamanya. Regresi dikunci
  test di `WfhReportDeleteTest`.
- Absensi hasil salinan koreksi memakai `report_date` draft tujuan (bukan
  tanggal upload baris sumber), sehingga baris hasil copy selalu cocok dengan
  laporannya pada lookup `(user_id, date)`.
- Suite test yang memakai `Carbon::setTestNow` tanpa reset kini me-reset di
  `tearDown` (`RejectedReportCorrectionTest`,
  `ReportAttendanceSubResourceTest`) — tidak lagi menggeser tanggal "hari ini"
  bagi test lain dalam satu proses.
- Deklarasi `namespace` yang terhapus di
  `tests/Unit/WfhReportStateMachineTest.php` dan
  `tests/Feature/Wfh/SchemaRelationshipTest.php` dipulihkan.

### Fixed (backend, 2026-11-28 — wfh-ux-remediation, locked-date messages)
- Pelanggaran kunci satu-laporan-aktif-per-tanggal (SQLSTATE 23505) tidak lagi
  bocor sebagai 500. `POST /api/wfh/reports` menjawab 200 dengan draft yang
  selamat saat race, atau 422 dengan pesan yang membedakan tiga keadaan:
  ada `pending` yang masih menunggu keputusan atasan, ada `approved` yang
  sudah final, atau tanggal terkunci tanpa draft yang bisa dikembalikan.
  `PUT /api/wfh/reports/{report}` menjawab 422 dengan pesan yang sama saat
  `report_date` dipindah ke tanggal terkunci, dan laporan tetap pada tanggal
  asalnya. Foto absensi yang tersimpan sebelum transaksi tetap dibersihkan
  di semua jalur gagal. Kontrak OpenAPI naik ke v6.10.0 → v6.11.0.

### Removed (backend+frontend, 2026-11-28 — wfh-ux-remediation, QR cut-off)
- Fitur verifikasi dokumen QR dihapus total: Dompdf 3.x tidak merender SVG
  inline sehingga QR tidak pernah muncul di PDF manapun dan tidak ada konsumen
  token. Task 1–2 menghapus service, kolom token (3 tabel), endpoint, dan
  dependency; task ini melengkapi sisi SPA dan kontrak dokumen:
  - Halaman publik `/verify/:token` (`VerifyPage` + test) dan route-nya
    dihapus dari SPA.
  - Modul API `verifyQrToken` (`api/verification.ts` + test) dan tipe
    `QrVerification` dihapus.
  - OpenAPI: tag `Verification`, path `GET /api/verify/{token}` (termasuk
    redirect 302 `Accept: text/html`), dan schema `QrVerificationResponse`
    dihapus; versi kontrak naik ke v6.10.0.
  - Guard test baru (`verification-removal.test.ts`) mengunci keempat sisi
    agar tetap terhapus.

### Fixed (backend+frontend, 2026-11-27 — tuntas temuan ship review #23)
- **Security (config, benar-benar ini kali):** hardening
  `allowed_protocols` dari ship #22 ternyata NO-OP — kuncinya ditaruh di level
  atas `config/dompdf.php` padahal provider paket hanya membaca
  `dompdf.options`. Opsi EFEKTIF Dompdf tetap memuat `file://` dan `http://`.
  Kunci dipindah ke `options.allowed_protocols`; `DompdfConfigTest` mengunci
  opsi efektif (bukan `config()` mentah), dan sudah dibuktikan RED pada
  bentuk nesting lama.
- Respons error yang dirender SETELAH pipeline terurai (`RequestHandled`
  listener) kini ikut memuat upgrade `Cache-Control: no-store, private`,
  bukan hanya header keamanan dasar. Parameter `applyNoStore` diganti nama
  `mayContainPrivateData` agar semantiknya tidak menyiratkan "hanya auth".
- `approve`/`reject` laporan tim memakai batas baca yang sama dengan
  list/detail: kepala bidang yang BUKAN kepala bidang-terkait tidak lagi bisa
  menyetujui/menolak laporan tim saudara (403); kepala bidang-terkait tetap
  bisa. `approve` mempertahankan gerbang field (admin lintas bidang tetap 403)
  lalu menambah scope baca di atasnya.
- Pencarian "bidang yang dipimpin, jika tidak bidang tim sendiri" disatukan
  di `App\Support\Organization\FieldLeadership` — dipakai dashboard,
  papan monitoring, dan scope laporan tim, sehingga tidak mungkin lagi
  saling menyimpang (`headIdOf` untuk otorisasi, `ledFieldId` untuk scope).
- `AdminUserSeeder` tidak lagi menyemai akun admin di luar `local`/`testing`
  (paritas `DemoUsersSeeder`); password tetap fail-closed.
- `StoreReportRequest`: `activities.*.links` kembali memakai aturan `array`
  sehingga nilai skalar gagal 422 dengan pesan yang benar.
- Halaman detail laporan tim: selama foto absensi masih diunduh tampil
  placeholder, bukan kilasan palsu "Foto tidak dapat dimuat."
- Tautan bukti identik dalam satu kegiatan dirender sebagai dua baris
  (`key` per indeks — `key={link}` memicu peringatan key ganda React).
- Tabel daftar laporan tim: `Terapkan` mereset kontrol per halaman ke default
  (15) dan mengganti query (bukan merge) — `per_page` tidak lagi tertinggal
  dari nilai yang dikirim.
- Kontrak API: `verification_token` dihapus dari skema `WfhTeamReport`
  (OpenAPI + tipe FE) — resource memang tidak pernah mengirimkannya.
- Konfigurasi `ThemeProvider` produksi diekstrak ke
  `resources/js/lib/theme-provider-config.ts` dan diimpor oleh `app.tsx` serta
  tes toggle; tes paritas mengunci keselarasan dengan skrip anti-flash blade.
- Uji cakupan baru: renderer PDF gagal → envelope JSON 500 (personal & tim),
  badan PDF diawali `%PDF`, opsi dompdf efektif, approve/reject kepala bidang
  vs anggota bidang, error pasca-pipeline `no-store`, guard `AdminUserSeeder`.

### Fixed (backend+frontend, 2026-11-27 — tuntas temuan ship review #22)
- PDF tim tidak lagi mencetak draf pribadi anggota: `getTeamReportData`
  memilih laporan live terbaru (fallback rejected) memakai aturan yang sama
  dengan halaman detail. Foto presensi kini diambil dari laporan yang SAMA
  dengan tautannya — presensi lepas milik draf/laporan lain tidak ikut
  tercetak. Urutan staf deterministik (nama).
- Filter laporan tim bertahan saat kembali ke halaman: mount hanya membuang
  sisa paginasi (kembali ke halaman 1) dan me-refetch filter terapan, sehingga
  kontrol dan daftar selalu menunjukkan query yang sama.
- `submitReject` memakai guard ref sinkron (`busyRef`) seperti `submitApprove`
  — dua klik beruntun sebelum re-render tidak mengirim reject dua kali.
- PDF tim: `team_report_id` tanpa `date` memakai tanggal laporan itu sendiri
  (roster, tanda tangan, dan `isApproved` tidak lagi dari hari yang berbeda);
  unduhan tim sendiri untuk tanggal lampau mensyaratkan
  `wfh.monitoring.view` (papan hari ini tetap tak bergerbang untuk staf).
- Migrasi data `null`→kosong: tautan bukti kerja lama yang bukan `https://`
  (mis. `javascript:`, `data:`) di-null-kan (kolom `url` NOT NULL, dipakai
  string kosong) agar tidak lagi dirender ke `href`/PDF.
- `config/dompdf.php`: `allowed_protocols` dipersempit ke `data://` +
  `https://` — `file://`/`http://` (footgun bila `enable_remote` dinyalakan
  kelak) dicabut; semua gambar PDF saat ini data-URI/chroot lokal.
- `Cache-Control: no-store` kini hanya untuk request ber-kredensial atau
  respons error — health check `/up` (tanpa sesi) tidak lagi dibekukan.
  Regresi uji memastikan `/up` tetap tanpa `no-store`.
- `team_id` pada filter laporan tim tidak lagi memakai `exists:teams,id`
  (oracle keberadaan tim lintas bidang untuk non-admin): id tak dikenal
  menghasilkan halaman kosong yang sama untuk semua peran.
- Template PDF tim: variabel loop tautan dalam di-rename (`$linkIndex`) agar
  tidak menutupi indeks staf.
- Uji cakupan baru: HTTP show tim kosong, `meta.total` filter, `status=draft`
  → kosong, rentang hari tunggal, KT menyempit dalam timnya sendiri,
  `http://`/`HTTPS://` ditolak 422, foto gagal dimuat, tema Sistem gelap,
  detail basi (rejected), toast gagal Unduh PDF di halaman detail, pesan
  server 403 pada unduhan PDF tim.

### Fixed (backend+frontend, 2026-11-27 — tuntas temuan ship review #21)
- Tautan kegiatan jalur bulk `POST/PUT /wfh/reports` kini juga dibatasi
  https (`starts_with:https://` di `StoreReportRequest`) — `url` saja masih
  menerima `file://`/`about://` yang lolos FILTER_VALIDATE_URL dan dirender
  ke `href` di halaman detail laporan tim. Uji 422 + uji positif https.
- `phpunit.xml` mem-pin `APP_ENV=testing` dengan `force="true"`: docker
  compose menyetel `APP_ENV=local` sehingga perintah uji bawaan repo
  menjalankan suite sebagai `local` (CSP terlewati) dan uji hash CSP RED.
- Respons detail laporan tim tidak lagi memuat isi draf pribadi anggota —
  draf bersifat privat penulis; anggota yang hanya punya draf tampil
  "belum ada laporan" (konsisten dengan halaman daftar). Anggota yang hanya
  punya laporan rejected tetap tampil sebagai `rejected`, dan urutan kartu
  anggota kini deterministik (nama).
- Guard `latestRequestId` pada thunk detail (`wfhTeamSlice`) — respons basi
  akibat navigasi detail-ke-detail tidak lagi menimpa detail terbaru atau
  menyisipkan pesan error laporan lama; selaras guard daftar.
- `setTeamListQuery` kini reset penuh (bukan merge) — sisa `page`/`per_page`
  navigasi sebelumnya tidak lagi selamat saat mount dan refetch mutasi.
- Header `Cache-Control: no-store, private` untuk semua respons API yang
  membawa konteks `private` (data pribadi tidak tersimpan cache browser/
  proxy; paritas endpoint foto).
- Toast error Unduh PDF di halaman daftar kini selaras halaman detail;
  `pdfErrorMessage` diberi uji langsung (termasuk fallback non-Error).
- `openapi.yaml`: gate ganda (`wfh.team_report.view` + `wfh.monitoring.view`)
  pada show dan admin lintas-tim pada PDF tim terdokumentasi.
- Uji unit `TeamReportScope` (fail-closed `1 = 0` tanpa field, admin tanpa
  batasan, kunci tim sendiri, kepala bidang lintas tim, 403/`null` denial).

### Fixed (backend+frontend, 2026-11-27 — ship review: tuntas temuan review)
- Skrip anti-flash tema di `app.blade.php` kini diizinkan CSP melalui hash
  sha256 eksplisit di `script-src` (`SecurityHeaders`); sebelumnya skrip inline
  diblokir di semua env selain local sehingga kilatan tema kembali saat
  deploy. Regresi uji membandingkan hash skrip yang dirender dengan hash CSP.
- `GET /admin/wfh/team-reports/{report}` kini menuntut `wfh.monitoring.view`
  selain `wfh.team_report.view` (payload memuat konten grade monitoring);
  cabang positif kepala bidang lintas tim dalam bidang dipin uji 200, ditambah
  uji 404 dan uji role tanpa `wfh.monitoring.view`.
- Aturan tautan kegiatan dibatasi https di boundary (`starts_with:https://`);
  `url` saja menerima skema `javascript:` yang kemudian dirender ke `href`.
- Scope baca laporan tim (admin/kepala bidang/anggota) disatukan ke
  `TeamReportScope` — `index()` dan `show()` kini memakai satu implementasi;
  anggota detail diselesaikan di controller dan diinjeksikan ke
  `TeamReportDetailResource` (tanpa service location di serializer).
- Enum status laporan WFH disatukan: konstanta `WfhReportStatus` (backend,
  termasuk `LIVE`) dan modul `lib/wfh-report-statuses` (frontend) menggantikan
  daftar literal terduplikasi; pesan error PDF dibagi lewat
  `lib/pdf-error-message`.
- FE: kontrol filter daftar laporan tim kini terinisialisasi dari query redux
  aktif (tidak lagi menampilkan "Semua status" padahal daftar terfilter),
  pindah antar laporan menampilkan skeleton alih-alih isi laporan lama, dan
  permukaan error Unduh PDF di halaman detail diselaraskan dengan daftar
  (banner inline + toast memakai pesan yang sama). Uji tambahan: approve
  gagal + guard double-submit, reject me-refetch detail aktif, toggle tema di
  Header.
- `openapi.yaml`: field `session` pada detail anggota diberi enum
  `[pagi, siang, sore]` dan deskripsi roster diperjelas (keanggotaan saat
  ini, bukan per tanggal laporan). `phpunit.xml` mem-pin `memory_limit=1G`
  untuk render PDF dompdf.

### Added (backend+frontend, 2026-11-27 — Laporan Tim: detail, filter, toggle tema)
- Daftar Laporan Tim (`/team-reports`) mendapat filter berlapis di atas scope
  peran (status, rentang tanggal, tim) yang hanya mempersempit hasil; kepala
  tim yang memilih tim lain melihat data kosong, bukan kebocoran data.
- Halaman detail `GET /admin/wfh/team-reports/{report}` + `/team-reports/:id`
  menyusun konten laporan per anggota (absensi + foto, kegiatan) dengan aksi
  approve/reject ber-alasan wajib dan unduh PDF; guard `exportTeam` kini
  menerima admin lintas bidang (sebelumnya 403 di depan tombol yang sudah
  tampil), tanpa mengubah isi PDF.
- Header mendapat toggle tema Terang/Gelap/Sistem (`next-themes`, storageKey
  `theme`, default Sistem) dengan class `dark` di `<html>`; script inline di
  blade mencegah kilatan tema saat reload; toast mengikuti tema.
- Smoke 2026-11-27 (browser, stack dev localhost:8000): filter status
  approved menyaring 3→2 baris; detail laporan 2026-11-06 ditolak dengan
  alasan tampil di detail; PDF tim via endpoint mengembalikan 200
  `application/pdf` (~0.9 MB); tema Gelap/Terang/Sistem terverifikasi termasuk
  persist setelah reload tanpa kilatan dan toast mengikuti tema. Guard admin
  lintas bidang dibuktikan test (`PdfExportGuardsTest`, 29 passed). Gate:
  backend 920 passed, FE 829 passed, Pint bersih, typecheck + build hijau.

### Fixed (backend, 2026-11-25 — ekspor PDF laporan tim WFH)
- Kolom "Link Bukti Kerja" pada PDF rekap tim kini menampilkan seluruh tautan
  dari semua kegiatan anggota dengan penomoran berurutan (`1.`, `2.`, …),
  bukan daftar tanpa nomor; placeholder `-` untuk anggota tanpa tautan tetap
  dipertahankan.

### Fixed (backend+frontend, 2026-11-24 — ship review #20 dashboard)
- `today.scope` kini diberi gate eksplisit pada `wfh.monitoring.view` (plus
  scope riil), bukan sekadar efek samping role seeding — sesuai kontrak
  openapi; role yang kehilangan permission tersebut tidak lagi menerima rekap
  monitoring di beranda (dengan regresi uji + verifikasi mutasi).
- `trend` dan `attention` kini gagal-tertutup: pemegang `wfh.monitoring.view`
  tanpa tim/bidang yang dipimpin tidak lagi menerima tren kepatuhan dan daftar
  perhatian seluruh organisasi — seksi dihilangkan, konsisten dengan kontrak
  deny-by-default `DashboardScope` (sebelumnya setengah builder memperlakukan
  scope `null` sebagai "tanpa filter").
- Numerator kepatuhan `attention` hanya menghitung laporan pada tanggal hari
  kerja (`whereIn` pada jendela kerja, bukan `whereBetween` kalender), sehingga
  laporan di hari libur di tengah rentang tidak lagi menaikkan rasio di atas
  100% dan menyembunyikan ketidakpatuhan.
- Scope dashboard di-resolve sekali per request di `DashboardService` dan
  diwariskan ke semua builder (tidak ada lagi empat kali resolusi per request
  atau dua definisi scope yang bisa berbeda); lookup tim/bidang deterministik
  (`orderBy('id')`).
- Daftar perhatian eager-load nama tim (`with('team:id,name')`) — bukan satu
  query lazy-load per user.
- Refetch-on-focus beranda tidak lagi berkedip jadi skeleton: data lama tetap
  tampil dengan redup opacity di semua seksi; respons fetch yang lebih lama
  (`generated_at` basi) tidak lagi menimpa data yang lebih segar.
- Seeder demo mengikuti konvensi rotasi kredensial `DemoUsersSeeder`
  (password selalu ditulis ulang + wajib ganti saat login pertama).

### Added (backend+frontend, 2026-11-24 — dashboard beranda)
- Beranda `/` kini adalah dashboard per-permission, bukan placeholder: satu
  endpoint `GET /api/dashboard` (domain `app/Domains/Dashboard/`) dan satu
  halaman SPA (`pages/dashboard/`) yang menjawab "apa yang harus saya kerjakan
  hari ini dan bagaimana kepatuhan WFH?" sesuai peran peminta.
- Seksi hanya dikirim/dirender bila peminta berhak: `today` (semua role),
  rekap `scope` Tim/Bidang/Organisasi (`wfh.monitoring.view`), `queue` per
  permission keputusan (`change.initiation.approve`,
  `change.implementation.review`, `wfh.team_report.approve`), `trend` 14 hari
  kerja terakhir dari setelan `wfh_allowed_days`, dan `attention` maksimal
  5 user kepatuhan < 60% urut terendah dulu.
- Semua angka kepatuhan memakai pembilang + penyebut ("3 dari 12 belum
  absen"); penyebut hanya menghitung user aktif; hari non-kerja menampilkan
  status netral tanpa angka menyesatkan; user nonaktif dikecualikan dari
  rekap, tren, dan daftar perhatian.
- Skeleton per seksi saat loading, refetch saat tab kembali fokus tanpa
  blank, chart dari shadcn `chart` (`recharts@3.8.0`), dan seeder demo
  `DashboardDemoSeeder` (local/testing saja, idempoten) yang mengisi data
  contoh agar keempat role langsung terlihat hidup.

### Fixed (frontend, 2026-11-24 — UX lampiran paket perubahan)
- Input unggah lampiran kini tetap menampilkan "Tambah lampiran" setelah
  berkas dipilih: daftar berkas tampil di bawah input, sehingga tombol
  selalu jelas sebagai aksi untuk menambah berkas berikutnya.
- Tombol hapus pada berkas antrean kini memakai "Hapus Lampiran#N" dan tidak
  lagi menyertakan nama berkas (lebih rapi untuk nama panjang); berkas yang
  dihapus tetap berkas pada nomor urut tersebut.
### Fixed (backend+frontend, 2026-11-24 — ship-review #19 closeout)
- Log tamper path lampiran kini satu-baris (`addcslashes`): path DB yang
  tertamper memuat karakter kontrol tidak lagi bisa memalsukan baris log
  di sekelilingnya (CWE-117 — formatter Monolog mengembalikan `\n` pada
  konteks inline). Ditutup dengan test regresi yang mutation-verified.
- Coverage ship#19: penghapusan optimistis lampiran (baris hilang saat
  DELETE in-flight, dikembalikan bila ditolak, TIDAK dihidupkan kembali
  saat refetch gagal), retry Submit memakai draft yang SAMA, dan unduhan
  PDF tim tetangga oleh pemegang `wfh.monitoring.view` (positif) kini
  punya test yang mutation-verified.
### Fixed (backend+frontend, 2026-11-24 — ship-review #18 closeout)
- PDF laporan tim WFH kini butuh `wfh.monitoring.view` bila pengunduh bukan
  anggota tim itu: staf dengan `wfh.report.export_pdf` saja tidak lagi bisa
  mengunduh PDF tim tetangga dalam bidang yang sama — dokumen itu memuat
  nama+NIP seluruh anggota, foto absensi, identitas pembuat laporan, dan
  (bila disetujui) tanda tangan kepala bidang. Unduh tim sendiri tetap bebas.
- Retry "Simpan Draft"/"Submit" setelah gagal unggah antrean kini memakai
  paket draft yang SAMA (bukan membuat draft kedua — orphan dengan nomor
  dokumen baru yang tidak pernah terlihat user).
- Memilih berkas saat Simpan/Submit in-flight kini diblokir (input disabled +
  guard `busy || uploading`), menutup race lintas-alur yang sebelumnya hanya
  ditutup di sisi hapus lampiran.
- Hapus "Hapus" pada berkas antrean dinonaktifkan saat unggah in-flight:
  batch yang sudah terkirim tidak bisa dibatalkan dari UI (dulu klik terlihat
  berhasil tapi berkas tetap terunggah).
- Hapus lampiran kini optimistis: baris hilang dari daftar seketika; refetch
  yang gagal tidak lagi menghidupkan kembali baris yang sudah terhapus di
  server (klik kedua hanya menghasilkan 404 yang menimpa pesan sukses).
- Path lampiran tertamper (di luar `change-attachments/`) yang dihapus kini
  tercatat sebagai `Log::warning` — dulu baris terhapus diam-diam tanpa jejak;
  gagal unlink (disk penuh/izin bergeser) juga memunculkan warning karena
  kedua disk non-throwing dan tidak ada lagi baris untuk atribusi.
- Test isolation: bucket rate-limit (`throttle:auth`, api 60/menit) kini
  di-flush per test di `TestCase` — dulu kelas yang menghujam login/verify
  meracuni kelas lain dengan 429 sesuai urutan file.

### Fixed (frontend, 2026-11-24 — ship-review #18)
- Gagal unggah antrean lampiran saat Submit (create) kini MENGABORT submit:
  paket tidak lagi terkunci status submitted tanpa bukti, dan state form
  (berkas antrean) tidak hilang bersama navigasi. "Simpan Draft" gagal-unggah
  tetap menyimpan draft dan TIDAK menavigasi — pesan error tampil di kartu
  Lampiran agar bisa dicoba ulang.
- Klik "Hapus Lampiran" diabaikan saat simpan/submit masih in-flight: DELETE
  yang mendarat di tengah alur itu bisa menghapus baris yang baru diunggah,
  atau refetch menghidupkan lagi baris yang terhapus.
- Pesan error server (mis. "Hanya inisiator yang dapat menghapus lampiran.")
  kini tampil apa adanya di kartu Lampiran, bukan pesan generik.

### Fixed (backend+frontend, 2026-11-24 — ship-review #17)
- Hapus attachment kini menolak path baris di luar `change-attachments/`:
  baris yang tertamper menunjuk `signatures/...` atau `../` tidak lagi
  menghapus berkas di luar direktori lampiran (baris tetap terhapus, berkas
  lain aman). Berlaku juga untuk pembacaan snapshot lama saat delete.
- Klik ganda pada "Hapus Lampiran" saat DELETE masih in-flight tidak lagi
  menembak DELETE kedua (404 palsu yang menimpa pesan sukses).
- Dialog "Buat laporan tim" yang dibuka ulang setelah create gagal tidak lagi
  menampilkan pesan error 422 dari percobaan sebelumnya.
- Antrean lampiran (create) memakai kunci React unik: dua berkas bernama sama
  dari folder berbeda tidak lagi bentrok.
- Kolom pembuat PDF tim tanpa laporan kini memakai em-dash `—` sesuai spec.

### Fixed (backend+frontend, 2026-11-24 — perbaikan lintas modul)
- PDF laporan WFH tim: kop surat & tanggal kini sejajar dengan PDF individu;
  kolom "Yang Membuat Laporan" diisi `created_by` laporan tim (lookup tim+tanggal
  bila `team_report_id` tak dikirim) — bukan admin pengunduh; tanpa laporan
  maker `—` dan PDF tetap 200.
- Detail WFH: tombol Kembali mengarah ke `/monitoring` bila dibuka dari papan
  monitoring, fallback `/wfh` bila state hilang. `/team-reports` kini tombol
  "Buat laporan" + dialog (bukan section card form).
- Label role human-friendly ("Admin", "Kepala Bidang", "Kepala Tim", "Staf")
  di form user, tabel users, dan halaman roles; `aria-label` checkbox tetap
  nilai mentah.
- Lampiran paket perubahan: thumbnail + lightbox sejak pemilihan file (create),
  hapus berkas pending, hapus/ganti attachment existing saat draft via endpoint
  `DELETE /changes/{id}/attachments/{attachment}` (204, draft+inisiator only,
  file dihapus dari disk `local` dan `public`); input unggah hanya di form
  create/edit, halaman detail read-only. Label "Hasil implementasi" seragam
  menjadi "Tanggapan Perubahan" di form & detail; PDF Implementasi dapat caption
  "Tanda Tangan" di atas 3 image tanda tangan.

### Fixed (backend+frontend, 2026-11-23 — tindak lanjut ship-review #15)
- Slot absensi terkunci permanen: unique index `wfh_attendance_unique`
  mencakup baris yang di-soft-delete, sehingga sesi yang dihapus dari laporan
  draft tidak pernah bisa diunggah ulang (guard aplikasi hanya membaca baris
  hidup → INSERT menabrak index → 500). Index kini parsial
  `WHERE deleted_at IS NULL` (migration 2026_11_23_000003).
- Jalur koreksi laporan rejected kini aman terhadap baris absensi yang
  di-soft-delete: relink tetap memindahkan baris hidup, baris terhapus tetap
  sebagai riwayat laporan rejected (tidak memblokir unggahan baru).
- Race 23505 pada `POST /wfh/reports` yang rethrow (tanpa draft selamat)
  kini menghapus foto absensi yang sudah tersimpan — invarian "tidak ada
  file yatim" berlaku di semua jalur gagal, bukan hanya jalur konflik relink.
- Batas 10 lampiran paket perubahan kini TOTAL per implementasi (server
  menghitung baris yang ada; sebelumnya hanya per request `files.max:10`,
  sehingga batch kedua lolos). Pre-check klien menghitung antrean + yang
  sudah terpasang dengan batas yang sama.
- Submit (create mode) kini mengunggah antrean lampiran ke paket baru
  SEBELUM POST /submit — sebelumnya lampiran tertinggal bersama state form
  saat navigasi, meski kartu menjanjikan "terunggah otomatis".
- Regresi ditambahkan: reject-on-rejected ditolak state machine, route
  `/revise` terverifikasi tidak ada (404), PDF evaluator (posisi & bidang)
  di-assert dari inisiator, negative type test `PackageSubmitInput`
  dipulihkan.

### Changed (backend+frontend, 2026-11-23 — penutupan flow WFH & paket perubahan)
- **Revisi laporan WFH personal dihapus.** Laporan `rejected` kini terminal &
  immutable (PUT/DELETE/submit/approve ditolak); koreksi = laporan baru untuk
  tanggal yang sama — absensi laporan rejected ikut berpindah ke laporan baru.
  Route `POST /wfh/reports/{report}/revise`, method controller, thunk FE, dan
  op OpenAPI dihapus bersih.
- **Evaluator paket perubahan otomatis = inisiator.** Input evaluator dihapus
  dari form; kolom `evaluator_id`/`evaluator_signed_at` di-drop dari DB
  (migration 2026_11_23_000002); payload lama yang masih mengirim
  `evaluator_id` diabaikan (bukan 422); blok tanda tangan evaluator di PDF
  implementasi tetap dicetak dari data inisiator.
- Konsumen FE `GET /users` (picker evaluator) dilepas — endpoint backend tetap;
  `resources/js/api/users.ts` dihapus, `Combobox` tetap sebagai primitif umum.
- Kontrak & dokumen diperbarui: `postman/specs/openapi.yaml` (tanpa op revise,
  tanpa field evaluator), `SPEC-wfh-reports.md`, `SPEC-change-package.md`.
  Rujukan: `docs/superpowers/specs/2026-11-23-wfh-change-flow-closeout-design.md`.

### Fixed (frontend+PDF, 2026-11-22 — umpan balik UX)
- PDF WFH personal: label "Yang Membuat Laporan" dan "Atasan Langsung" kini
  berada di satu baris tabel yang sama (sejajar horizontal); tanggal
  "Surabaya, …" menempati baris terpisah di atas kolom Atasan Langsung.
- Form Implementasi (create & edit): input Lampiran (hasil pengujian
  implementasi) tersedia sejak awal — tidak lagi menunggu draft tersimpan;
  label "Effort yang dibutuhkan" → "Upaya/Tindakan", plus penyelarasan label
  lain dengan `form-implementasi-example.pdf`.
- `/changes/new`: opsi evaluator berformat "Nama - NIP"; kolom "Tanggal
  dibutuhkan" dan "Evaluator" sejajar horizontal (`sm:grid-cols-2`,
  responsif).
- Kartu Absensi WFH: tombol X (hapus file) digroup satu baris dengan Hapus &
  Unggah; root cause overflow diperbaiki di `FileInput` (`w-full` →
  `flex-1 min-w-0` karena tombol X adalah sibling di baris yang sama).
- Navigasi: "Profil Saya" pindah dari sidebar ke dropdown avatar (di atas
  Keluar).

### Fixed (backend+frontend, 2026-11-22 — tindak lanjut ship-review #14)
- `TeamReportsPage`: `pending` salah dipakai sebagai gate disable pada tombol
  "Tolak laporan" — dialog selalu menampilkan spinner saat dibuka padahal tak
  ada aksi in-flight (melanggar S2). Kini `pending={rejecting}` +
  `disabled={alasan kosong}`; tombol Setujui baris juga kembali men-disable
  global saat ada mutasi berjalan (gate symmetry approve/reject).
- Kegagalan 422 dengan kunci field yang tak dirender halaman (Profil, Form
  User) tidak lagi senyap: toast error selalu dikirim, banner inline tetap.
- Seam `toUiError` kini menerjemahkan kunci field internal ke label Indonesia
  (S6 tuntas): `files.0` → "Lampiran 1", kunci tak dikenal dijatuhkan;
  `fieldErrorsByKey` memetakan balik ke kunci server untuk state per-field
  halaman. `fieldMessage` + duplikasi label di `api/client.ts` dihapus.
- Envelope `message` tidak lagi bocor ke cache resource: matcher mutasi
  `wfhSlice`, `syncRolePermissions` di `adminSlice`, dan `setUser` pasca
  `updateProfile` kini melepas `message` (invarian yang sebelumnya hanya
  dipatuhi 2 dari 5 site).
- `PdfImage`: guard bom dekompresi — header gambar dengan dimensi > 16M px
  (bitmap ~64MB) ditolak SEBELUM GD dipanggil; tanpa guard, header palsu
  meng-OOM-kan worker PDF (exit 137, bukan exception).
- Dockerfile: `php.ini-production` (bukan development — `display_errors=On`,
  `expose_php=On`), `expose_php=Off`, log PHP ke `/dev/stderr`.

### Fixed (backend+frontend, 2026-11-22 — tindak lanjut ship-review #13)
- `ChangePackageFormPage`: `handleSaveDraft` kehilangan `finally { setBusy(false) }`
  (terhapus saat refactor T7a) — gagal simpan draft membiarkan tombol
  "Simpan Draft" + "Submit" nonaktif permanen sampai reload. `finally`
  dipulihkan; regresi dikunci test "Simpan Draft gagal → kedua tombol aktif
  kembali" (diverifikasi gagal tanpa fix via mutasi).
- Toast sukses hapus paket dirender kosong: `DELETE /changes/{id}` membalas
  204 tanpa body sementara UI membaca `res.message` dari envelope. Thunk kini
  menyisipkan pesan statis "Paket perubahan berhasil dihapus." (pola yang sama
  dengan fallback user-delete); komentar kontrak di `admin.ts`/`change-package.ts`/
  `wfh.ts` dikoreksi (204, bukan envelope).
- Export PDF OOM pada test suite: `PdfImage::dataUri` semula menyematkan
  bitmap 1400×1960 penuh (~1.8MB PNG internal dompdf per logo); kini bitmap
  diturunkan ke lebar render (2× dari 74px) via GD — data URI ~12KB. MIME
  diambil dari isi (`getimagesize`), symlink keluar root `public/` ditolak
  (`realpath` containment), dan Dockerfile menetapkan `memory_limit=256M`
  plus `php.ini-development` (sebelumnya tanpa config file, default 128M).
- Test `POST /api/profile/signature` ditambahkan (sebelumnya tanpa test sama
  sekali): PNG valid dinormalisasi + persist, PHP tersamar `.png` ditolak
  (sniff isi, bukan nama), pesan Indonesia untuk oversize (2MB) dan dimensi
  (>2000px), file kosong ditolak. Pesan `files.*.max` (10MB) dan `photo.max`
  (2MB) juga dikunci test.
- Pre-check upload client kini menolak file dengan MIME palsu di luar
  allowlist walau ekstensinya benar (`application/x-httpd-php` bernama
  `.png` tidak lolos); MIME kosong tetap diterima lewat ekstensi.
- `SettingsPage.doSave` diberi guard double-submit (`savingRef` sinkron) —
  satu-satunya jalur mutasi tanpa guard.
- `VerifyPage` melalui seam `toUiError` (T10); `MonitoringPage.pdfErrorMessage`
  didokumentasikan sebagai pemakai `ApiError` yang sudah terkurasi.
- `decodeBlobEnvelope` + `firstMessages` memvalidasi bentuk `errors`
  (harus array of string) — body malformed tidak lagi diindeks sebagai
  karakter; branch degraded (body kosong, JSON non-object, errors malformed,
  blob 5xx) dikunci test.
- `Button pending`: spinner memakai slot `data-icon="inline-start"` — lebar
  tombol tidak bergeser saat pending toggles.
- Test Toaster mount diganti dari baca teks sumber `app.tsx` menjadi mount
  React nyata + toast sampai DOM; copy `conflict`/409 dikunci test.
- `composer:latest` di Dockerfile dipin ke `composer:2`.

### Changed (frontend, 2026-11-10 — inisiatif ui-feedback T1–T10)
- Seam error tunggal `UiError` (`lib/ui-errors.ts`) dengan tabel copy per
  kind (validation/auth/forbidden/notFound/conflict/rateLimited/server/
  network/unknown); semua slice dan halaman melalui `toUiError` — teks
  teknis axios tidak pernah sampai ke UI (T1, T10).
- Mutasi API mengembalikan envelope berpesan (`Messaged<T>`, T4); decode
  blob untuk respons PDF/upload 4xx/5xx dengan fallback copy per status
  (T2); `Button` prop `pending` + `<Toaster/>` global sonner (T3); spinner
  pending + toast di seluruh halaman mutasi (T7a/b); pre-check upload
  client (ukuran/tipe/jumlah) sebelum request (T9); pesan validasi mimes
  Indonesia di FormRequest (T10). Lihat `SPEC-ui-feedback.md`.

### Changed (backend+frontend, 2026-11-08 — rebuild layout PDF)
- Tiga template PDF dibangun ulang dengan kop surat + logo dokumen WebP:
  laporan WFH personal & tim (legal clause digugurkan), form inisiasi dan
  implementasi paket perubahan (checkbox grid per opsi, kolom identitas
  3-kolom, tanda tangan di dalam box tanpa trik `top:-55px`, form implementasi
  dua halaman). `PdfImage::dataUri` menyematkan logo; `productionImpact`
  dirender pada form implementasi. Lihat `SPEC-pdf-signature.md`.

### Fixed (backend, 2026-11-20 — dukungan WebP pada GD container)
- Gambar logo dokumen (`logo-doc.webp`) disematkan sebagai data URI `image/webp`
  ke PDF; runtime `eoffice-app` sebelumnya membangun ekstensi GD **tanpa** WebP,
  sehingga DOMPDF melempar `Dompdf\Exception: Function imagecreatefromwebp() not
  found` dan export PDF gagal (HTTP 500). `Dockerfile` kini memasang `libwebp-dev`
  dan mengonfigurasi GD dengan `--with-webp` (paritas dengan dukungan JPEG/FreeType
  yang sudah ada). Regresi dikunci di `PdfImageTest::test_webp_logo_renders_as_an_embedded_pdf_image`
  (merender logo ke PDF dan menegaskan image XObject benar-benar tertanam).

### Changed (frontend, 2026-11-10 — preview gambar lampiran & penataan detail paket)
- `ChangePackageDetailPage`: lampiran kini dirender `AttachmentList` baru — gambar
  ditampilkan sebagai thumbnail proporsional (`object-contain`) dengan lightbox
  zoom/swipe di seluruh lampiran (library `react-photo-view`, kompatibel React 19);
  berkas non-gambar tetap berlabel "Berkas" + tombol Unduh ber-bearer. Deskripsi
  kartu Lampiran tidak lagi memuat detail teknis "endpoint ber-otorisasi (bearer)
  — bukan tautan /storage". Tombol aksi (Ubah Draft/Submit/Unggah/Hapus serta
  Setujui/Tolak) dipindah ke bawah kartu Lampiran.

### Changed (frontend, 2026-11-10 — paritas UX header tabel + tombol aksi)
- `UsersPage`: tombol "Buat User" pindah ke kanan-atas header halaman
  (sejajar judul, `space-between`) dengan ikon di dalam tombol; input import
  spreadsheet dipindah ke `CardAction` header kartu "Daftar User" dengan label
  ringkas "Import file" (input `aria-label`/`inputLabel` "Pilih file import"
  dipertahankan untuk aksesibilitas & test).
- `ChangesPage`: filter status menjadi dropdown tunggal "Filter" di
  `CardAction` header kartu "Daftar Paket" (pola `WfhReportsPage`/`Monitoring`;
  guard `onInteractOutside` untuk portal `Select`); kontrol "Per halaman"
  pindah ke footer tabel (`Pagination.rightSlot`); ikon `GitBranch` masuk ke
  dalam tombol "Buat Paket"; card filter terpisah dan span duplikat
  "Halaman N · per halaman" di footer dihapus (footer kini identik halaman WFH).
- `TeamReportsPage`: kontrol "Per halaman" pindah dari card filter terpisah
  ke footer tabel (`Pagination.rightSlot`); card filter dihapus.

### Changed (frontend, 2026-11-09 — paritas UX tabel "Semua Laporan" monitoring)
- Tab "Semua Laporan" di `MonitoringPage` diselaraskan dengan `WfhReportsPage`:
  form filter (status, tim, rentang tanggal) dipecah ke dropdown tunggal
  "Filter" di header kartu tabel "Daftar Laporan WFH" (ikon `ListFilter`);
  card filter terpisah dihapus; kontrol "Per halaman" pindah ke footer tabel
  lewat slot `rightSlot` komponen `Pagination`. Dropdown bersifat controlled
  dengan guard `onInteractOutside` agar popover kalender `DateInput` dan opsi
  `Select` (portal Radix terpisah) tidak menutup dropdown saat dipakai.
- Label "Cakupan: … · Tanggal efektif …" pada kartu Papan Harian dihapus.

### Changed (frontend, 2026-11-08 — rework daftar WFH personal & monitoring)
- `WfhReportsPage`: form filter (rentang tanggal) dipecah ke dropdown tunggal
  di kanan atas header tabel "Daftar Laporan" (ikon `ListFilter`) — card filter
  terpisah dihapus; kontrol "Per halaman" pindah ke footer tabel lewat slot
  `rightSlot` komponen `Pagination`. Kolom "Status WFH" ditambahkan sebagai
  ringkasan absensi per sesi aktif (`GET /wfh/session-config`, fallback kosong)
  menggunakan pill "Pagi/Siang/Sore" (sudah/belum absen). Ikon dekoratif ganda
  pada header halaman dihapus — hanya ikon pada tombol aksi yang tersisa.
- Tabel "Semua Laporan" di `MonitoringPage` ikut memakai kolom "Status WFH"
  (sesi dari konfigurasi yang sama), menjaga baris `WfhReportRow` satu sumber.

### Fixed (frontend, 2026-11-08)
- `listWfhReports` tidak meneruskan `date_from`/`date_to` ke query params,
  sehingga filter rentang tanggal di `/wfh` (personal) tidak pernah sampai ke
  backend (list selalu diambil tanpa filter). Kini diteruskan; regresi dikunci
  di `api/wfh.test.ts`.

### Fixed (frontend+backend, 2026-11-03 — tindak lanjut ship-review #12)
- `PUT /api/admin/settings/{key}`: `wfh_allowed_days`/`wfh_sessions`
  menerima array kosong (= WFH/sesi nonaktif, fail-closed di attendance &
  reminder); rule `value` kini `present` (key wajib ada) bukan `required`
  yang menolak `[]`. Non-list/assoc tetap 422 (test baru 4 kasus).
- Filter laporan WFH: `date_to` tanpa `date_from` kini teruji (batas atas
  saja), plus suite baru `AdminDateRangeWiringTest` menutup wiring rentang
  di endpoint admin (from+to, to-only, date_from cacat → 422).
- A11y: tombol hapus (`X`) `DateInput`/`MonthInput`/`TimeInput` kini
  `Button` sibling trigger — bukan `role="button"` nested di dalam
  `<button>` (ARIA-in-ARIA) — dedup via `ClearButton` bersama
  (`clear-button.tsx`), setara pola Combobox/FileInput.
- Keamanan: redirect QR `GET /api/verify/{token}` memancarkan `Location`
  relatif (Symfony `RedirectResponse` langsung) — Laravel `redirect()`
  mengabsolutkan via header Host yang bisa dipalsukan di belakang proxy
  yang salah konfigurasi. Test mengunci Location relatif.
- Keamanan: picker `GET /api/users` tidak lagi eager-load
  `roles.permissions`/`permissions` (dead weight — `PickerUserResource`
  tidak pernah menyerialisasi keduanya); test pivot kini mengunci 0 query.
- `POST /wfh/reports`: `report_date` dibatasi `<= hari ini` dan
  `>= 2020-01-01` — foto absensi ditulis sebelum cek unique-key, jadi
  tanggal tak terbatas sebelumnya memungkinkan autentik user menyebarkan
  direktori arbitrer di disk (ship #12; menutup temuan pre-existing).
- Performa: route-level code splitting (`React.lazy` per halaman +
  `Suspense` di AppShell & route publik) — bundle utama 1.002 kB → 396 kB
  (gzip 122 kB), halaman berat (admin/WFH/changes) termuat on-demand.

### Changed (frontend+backend, 2026-11-03 — inisiatif ux-fixes: pengaturan, WFH personal, RBAC)
- `WfhReportsPage`: filter pasangan date+month diganti rentang
  `date_from`–`date_to` (kalender popover, inklusif); Monitoring tab "Semua
  Laporan" idem (rentang mencakup hari tunggal via from=to). UI tak pernah
  mengirim `month` lagi; backend tetap menerimanya (kompatibel). Tombol
  "Buat Laporan" (pilih tanggal → get-or-create → navigate) kini tampil
  untuk semua pemegang `wfh.report.create`.
- Halaman Pengaturan dinamis: label Indonesia + kontrol sesuai jenis nilai
  dari kamus `settings-meta.ts` — 7 checkbox hari kerja (ISO 1..7), 3
  checkbox sesi fixed, `TimeInput` adapter `HH:mm` non-native (Popover 24
  jam × langkah menit 5), password tetap masked + dialog konfirmasi; key tak
  dikenal tetap tampil sebagai teks. Nilai array dikirim apa adanya
  (sebelumnya JSON string read-only).
- `PUT /api/admin/settings/{key}` memvalidasi format per key di server:
  `wfh_notify_start_time` `H:i` 24-jam, `wfh_allowed_days` array integer
  1..7, `wfh_sessions` subset {pagi,siang,sore}; `password_default_*`
  tetap 8..255 karakter. Input cacat → 422 dengan pesan Indonesia.
- Peran & Permission: nama permission programatik tak lagi menjadi label
  checkbox; kamus `permissions-meta.ts` (38 permission seeder) merendernya
  sebagai label Indonesia dikelompokkan per section modul (Manajemen
  Pengguna / RBAC / WFH / Manajemen Perubahan / Pengaturan) di dalam tiap
  card role. Permission tak dikenal tetap tampil di "Lainnya" — grid RBAC
  selalu mencerminkan daftar server. Sync penuh, dialog lockout, dan gate
  tidak berubah.

### Changed (frontend, 2026-11-02 — inisiatif form-consistency)
- Seluruh kontrol native SPA (~24 di 12 file: select, date, month,
  checkbox, radio, file) diganti komponen bergaya animate-ui.com di
  `resources/js/components/ui/*` (`Select`, `Checkbox`, `DateInput`,
  `MonthInput`, `FileInput`, `Combobox`) — kanvas form konsisten,
  audit grep kontrol native = nol.
- Form change-package: picker evaluator baru (Combobox) dari
  `GET /api/users` (field-scoped, active-only) untuk issue backend #1;
  tanggal dibutuhkan/eksekusi/rilis memakai calendar popover, bukan
  `input type=date`.

### Added
- Health probe `GET /up`: tanpa autentikasi, memeriksa koneksi database,
  menjawab `503` bila database tidak tercapai (sebelumnya orchestrator hanya
  bisa menebak kesehatan dari traffic).
- Endpoint lampiran berotorisasi `GET /api/changes/{id}/attachments/{attachment}`
  (S2): bukti perubahan tidak lagi di-serve sebagai URL statis `/storage/*`.
- `DocNumberGenerator` membaca prefix dokumen dari `config('change-mgmt.doc_prefix')`
  (`CHANGE_DOC_PREFIX`), bukan literal yang di-hard-code.
- `GET /api/users` — daftar user aktif read-only untuk dropdown picker
  (mis. evaluator pada form change-package), di-scope bidang: non-admin hanya
  melihat user aktif di bidang sendiri; admin/`user.manage` boleh `?field_id=`.
  User non-aktif dan user tanpa tim tidak pernah dikembalikan (konsisten
  dengan aturan validasi evaluator lintas-bidang). Payload memakai proyeksi
  lean `PickerUserResource` (`id`, `name`, `nip`, `team`) — email/roles/
  permissions/must_change_password tidak lagi bocor ke picker (ship #10 SEC-01);
  `team.leader` ikut eager-load sehingga daftar tetap flat walau tim ber-pemimpin.
- Redirect QR lama (`GET /api/verify/{token}` → SPA) kini hanya untuk Accept
  yang secara eksplisit meminta `text/html` dengan q>0 (wildcard `*/*`, absent,
  dan `text/html;q=0` tetap menerima JSON), dan hanya untuk token berformat
  64-hex — token cacat selalu menjawab 404 JSON yang sama (ship #10 SEC-02).
- Kontrol select hasil migrasi animate-ui kembali punya opsi reset ("Semua
  status", "Semua tim", "—" di draft prioritas/dampak) sehingga filter form
  bisa dikembalikan ke kosong tanpa reload (ship #10 M2).
- Kalender popover: atribut `data-day` locale-dependent di tombol hari dihapus;
  kontrak query deterministik memakai `data-day` ISO milik gridcell
  react-day-picker (ship #10 M3).
### Changed
- `DemoUsersSeeder` gagal tertutup (fail closed): menolak berjalan di luar
  `local`/`testing` dan tidak pernah menulis kata sandi yang terdokumentasi
  publik; kata sandi dibuat acak dan dicetak sekali bila tidak disetel.
- `SettingsSeeder` menyemai `password_default_admin`/`password_default_user`
  hanya di `local`/`testing`. Sebelumnya `admin123`/`user1234` ikut ter-seed di
  produksi, dan `UserController` store/impor memberikannya ke setiap akun baru.
  Di produksi kini kata sandi dibuat acak per akun (dicetak sekali) sampai
  operator menyetelnya sendiri.
- Bukti dipindahkan seragam ke disk privat: foto absensi WFH dan lampiran paket
  perubahan kini disimpan di disk `local`, sama seperti tanda tangan, dan dibaca
  lewat endpoint berotorisasi (`.../attendances/{attendance}/photo` dan
  `.../attachments/{attachment}`) yang memeriksa ulang hak akses per request.
- Perintah cutover `signatures:migrate-private` digeneralisasi menjadi
  `media:migrate-private` (menangani signatures, attendances, change-attachments
  dan membersihkan `public/storage/*`); perintah lama dihapus.
- `ApiException` 4xx tidak lagi dicatat sebagai "Unhandled exception": hanya
  status >= 500 yang dibawa ke log, sehingga 422 domain (jawaban normal) tidak
  lagi mengotori alert operator.
- `PUT /api/admin/settings/{key}` menolak nilai `password_default_*` yang lebih
  pendek dari 8 karakter: nilai itu diterapkan apa adanya ke setiap akun yang
  dibuat massal, sehingga satu karakter di sini menjadi kredensial lemah massal.
- Endpoint verifikasi QR publik `GET /verify/{token}` kini di-rate-limit
  (`throttle:60,1`) — token tetap 256-bit, limiter mencegahnya dipakai sebagai
  oracle/amplifier bila QR bocor.
- QR pada PDF kini mengarah ke halaman SPA `/verify/{token}` (bukan
  `/api/verify/{token}` yang memunculkan JSON mentah saat discan). QR pada
  dokumen yang sudah tercetak tetap berfungsi: `GET /api/verify/{token}` dengan
  `Accept: text/html` di-redirect (302) ke halaman SPA yang sama; kontrak JSON
  untuk klien non-HTML tidak berubah.
- `.env.example` memakai `LOG_LEVEL=warning`, bukan `debug`.
- `ChangePackageController::destroy` memakai permission route-nya
  (`change.initiation.delete`), bukan `update`; `authorize()` ditambahkan
  sebagai defence-in-depth di controller WFH update/destroy/submit/revise dan
  unduhan lampiran agar guard tidak hanya bergantung pada middleware route.
- `SignatureController` menambahkan pemeriksaan permission
  (`wfh.monitoring.view`) di atas pemeriksaan nama peran (SEC-02), sehingga
  sekadar memegang `kepala_tim`/`kepala_bidang` tidak lagi cukup.
- Header `Cache-Control` pada aliran lampiran & tanda tangan kini konsisten
  `no-store, private`; sebelumnya Symfony menyisipkan `public`, menghasilkan
  `no-store, public` yang kontradiktif.
- `ImplementationResource` memakai URL endpoint berotorisasi, menyamai
  `AttachmentResource` (keduanya sebelumnya tidak konsisten dan salah satunya
  masih mempublikasikan `/storage/...`).
- `react-router-dom` 7.18.1 → 7.18.5 (menutup GHSA-qwww-vcr4-c8h2, RSC-mode
  CSRF bypass). `composer audit` dan `npm audit --omit=dev` kini bersih.
- `DocNumberGenerator`: `CHANGE_DOC_PREFIX=""` kini jatuh ke default, tidak lagi
  menghasilkan nomor rusak seperti `001//2026`.

### Fixed
- **Laporan Tim** (`/team-reports`) menampilkan "Total 0 laporan" padahal baris
  ada. `GET /api/admin/wfh/team-reports` mengirim envelope
  `ApiResponse::paginated` (`{success, data[], meta}`), tetapi klien membaca
  `res.data` sebagai paginator raw (`current_page`, `last_page`, …) sehingga
  `reports` selalu kosong; skema `TeamReportListResponse` di `openapi.yaml`
  ikut salah mendokumentasikannya sebagai "raw paginator tanpa success wrapper".
  `listWfhTeamReports` kini memetakan `res.data` → baris dan `res.meta` →
  `PaginationMeta`; skema openapi dikoreksi. Ditemukan lewat E2E manual 3 peran
  di browser, dikunci test pemetaan (RED→GREEN).
- **Ship review #5** Laporan Tim: (1) pesan gagal reject kini dirender *di dalam*
  dialog agar tidak terkurung di belakang overlay `DialogOverlay`; (2) query
  redux list di-reset saat mount (`setTeamListQuery({})`) supaya fetch ulang
  benar-benar bersih dari sisa navigasi sebelumnya; (3) `rejectWfhTeamReport`
  kini memakai `RejectTeamReportInput` (tipe kontrak yang sebelumnya diekspor
  tak terpakai). Ketiganya dikunci test RED→GREEN (refetch non-fatal, pesan
  reject dalam dialog).
- Pesan error mutasi WFH (422) kini benar-benar terlihat: `WfhReportDetailPage`
  memanggil refetch detail tanpa syarat setelah setiap mutasi, dan
  `fetchWfhReport.pending` membersihkan `current.error` sebelum render
  berikutnya — submit laporan kosong menjawab 422 "Setidaknya satu kegiatan atau
  satu absensi harus diisi sebelum submit." yang tak pernah tampil ke pengguna.
  Refetch kini hanya berjalan saat mutasi sukses (`runMutation`,
  `persistActivities`), dan pesan dari matcher `rejected` dibiarkan di layar.
- **SEC-01** — filter `status`/`team_id` pada `/api/admin/wfh/reports` divalidasi;
  input sampah sebelumnya diteruskan ke Postgres dan memicu 500 (22P02).
- **C2** — baris duplikat dalam satu berkas impor kini dilewati dan dilaporkan,
  tidak lagi menggagalkan seluruh impor dengan 500.
- Pemulihan `23505` (unique violation) pada pembuatan laporan & absensi
  mengembalikan jawaban domain 422, bukan 500 — dan foto yang tersimpan dibersihkan.
- Endpoint foto absensi memakai `resolveAny()`/`existsAny()` sehingga baris
  lama (publik, pra-`media:migrate-private`) tetap terlayani — sama seperti jalur
  PDF yang sudah toleran.
- Baris kosong sebelum `<?php` di `routes/api.php` memberi prefiks byte `\n`
  pada setiap respons API. JSON tetap ter-parse dan menyembunyikan cacat ini,
  tetapi respons biner (`GET /api/signatures/{user}`) rusak — browser menolak
  PNG-nya sehingga preview tanda tangan tampil kosong. Baris kosong dihapus;
  `SignatureAccessTest::test_application_bootstrap_emits_no_stray_output`
  mengunci invarian: bootstrap Laravel tidak boleh menulis byte apa pun ke stdout.
- Parity guard route↔controller dikunci oleh test: setiap route mutating yang
  mendeklarasikan `permission:<name>` wajib memanggil `$this->authorize('<name>')`
  di controllernya (drift inilah yang membuat `destroy` memakai `update`).
- Pemulihan `23505` yang sama pada pembuatan laporan tim (`wfh_team_reports`
  unique `(team_id, report_date)`): dua request bersamaan kini menjawab 422,
  bukan 500.
- Token verifikasi tidak lagi dibuat ulang saat approval ulang: QR pada PDF yang
  sudah dicetak tetap bisa diverifikasi.
- **`media:migrate-private`** kini membersihkan salinan web secara rekursif.
  Sebelumnya `public/storage/{signatures,attendances,change-attachments}` disapu
  dengan `glob()` satu level, sedangkan bukti tersimpan bersarang
  (`attendances/{user}/{tanggal}/x.jpg`). Pada deployment yang menyalin direktori
  (bukan symlink) setiap berkas tetap terunduh di `/storage/<tree>/...` sementara
  perintah melaporkan sukses; sekarang direktori salinan dihapus seluruhnya dan
  hasilnya dilaporkan per-tree.

### Tests
- Test pemetaan list Laporan Tim: `listWfhTeamReports` wajib membaca envelope
  `ApiResponse::paginated` (`data` → baris, `meta` → `PaginationMeta`) — RED bila
  klien kembali memperlakukan `res.data` sebagai paginator raw.
- E2E manual modul `wfh-team-reports` 3 peran di browser nyata: admin — buat
  laporan (status `pending`, `created_by`=aktor) + duplikat `(team_id,
  report_date)` menjawab 422 "Laporan untuk tim dan tanggal ini sudah ada." yang
  tampil dan tetap ada setelah refetch; admin membuat tim di luar bidangnya
  ditolak 403 "Tim tidak ditemukan dalam bidang Anda."; kepala bidang — Setujui
  (`supervisor_id` terisi, tombol hilang) dan Tolak via dialog alasan wajib
  (tombol mati saat alasan kosong, `reject_reason` tersimpan); kepala tim —
  view-only pada timnya (tanpa form buat, tanpa tombol aksi); staf — menu
  "Laporan Tim"/"Monitoring WFH" hilang dari sidebar, akses URL langsung
  menjawab 403 dengan pesan Indonesia "Anda tidak memiliki izin untuk aksi ini."
  E2E menemukan + memicu perbaikan cacat bentuk list (lihat bagian Fixed).
- Bootstrap tanpa output liar (`test_application_bootstrap_emits_no_stray_output`):
  bootstrap Laravel dalam proses terisolasi wajib menulis 0 byte ke stdout —
  RED bila ada baris kosong/BOM/"echo" sebelum `<?php` pada file yang dimuat
  (menutup kelas bug prefiks-byte pada respons biner).
- Preview tanda tangan FE teruji unit: request preview wajib membawa header
  `Authorization: Bearer ...` (RED bila helper kembali memakai URL polos).
- E2E manual 3 role `DemoUsersSeeder` di browser (staf vs kepala_tim vs
  kepala_bidang: sidebar berbeda sesuai permission, must_change_password
  memaksa /change-password, profil + upload signature persist setelah refresh,
  logout menghapus token, 401 memicu auto-logout + redirect /login).
- E2E manual modul WFH 3 role `DemoUsersSeeder` di browser nyata (wfh-reports
  Phase 4, CP4): staf — login → must_change_password → daftar/filter
  `/wfh` → detail → unggah absensi sesi (siang) → Ajukan (draft→pending) →
  Unduh PDF (blob `WFH-1-2026-11-01.pdf`, valid PDF 1.7, butuh tanda tangan
  pemilik: tanpa itu endpoint menjawab 422 sesuai `SignatureGuard`); kepala
  bidang — Setujui (pending→disetujui, tombol aksi hilang) dan Tolak via
  dialog alasan wajib (alasan tampil ke pemilik); staf — Revisi laporan
  (rejected→draft) → tambah kegiatan → Ajukan ulang (→pending); kepalatim
  melihat nav Monitoring/Laporan Tim tanpa Setujui/Tolak (approve/reject =
  kepala bidang, kontrak `RolePermissionSeeder`). 403 DAN 422 tampil sebagai
  pesan Indonesia ke pengguna. E2E menemukan + memicu perbaikan bug visibilitas
  pesan 422 (lihat bagian Fixed) — regresi dikunci test unit halaman detail.
  Catatan lingkungan: E2E hari Minggu butuh `wfh_allowed_days` [1..7] sementara
  (dikembalikan ke [1..5] setelahnya); database `kominfo_wfh` dibiarkan berisi
  data demo E2E — suite PHPUnit memakai `eoffice-pgtest` terpisah.
- Rate limit `/verify/{token}` dikunci test (RED bila `ThrottleRequests:api`
  dilepas dari grup `api`) — sebelumnya tak ada test yang gagal tanpanya.
- Test fallback render non-JSON memakai probe `POST`: probe `GET` tertutup
  catch-all SPA, sehingga ia hanya menguji view SPA dan menjadi merah palsu
  begitu `public/build` ada.
- Otorisasi baca foto absensi (`/wfh/reports/{report}/attendances/{attendance}/photo`):
  pemilik boleh, `kepala_*` hanya bila bidangnya sama, kolega lain 403. Rute ini
  sengaja tanpa `permission:` (tidak bisa menyatakan "pemilik ATAU atasan"), jadi
  sebelumnya seluruh jalur baca tak teruji — mencopot guard-nya membuat suite
  tetap hijau.
- Matriks 403 untuk seluruh rute ber-permission (38 kasus) — menghapus satu
  `permission:` middleware sekarang menggagalkan suite.
- Pemulihan duplikat `23505` via HTTP dengan double repository yang menjaga
  kode SQLSTATE berupa *string* (PDOException mengubahnya jadi int).
- Penguncian baris (`lockForUpdate`) pada transisi paket perubahan.
- Guard PDF: status draft, lintas bidang, tanda tangan belum ada,
  `team_report_id` milik tim lain diabaikan.
- Meta paginasi pada halaman > 1 dan penjepitan `per_page` (1..100, default 15
  untuk input non-numerik).
- Logging `Handler::register` — pengecualian tak tertangani tercatat; error
  klien (401/403/422) tidak membanjiri log "Unhandled exception".
