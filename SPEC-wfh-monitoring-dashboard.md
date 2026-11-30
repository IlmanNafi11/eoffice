# SPEC: Monitoring WFH Dashboard (eoffice)

> Modul: `wfh-monitoring-dashboard`. **Catatan rotasi:** dipindah dari root
> `SPEC.md` pada 2026-11-30 saat closeout initiative ini (isi tidak berubah
> selain catatan ini).
>
> Rujukan yang disetujui (2026-11-29):
> - `docs/superpowers/specs/2026-11-29-wfh-monitoring-dashboard-design.md` (design)
> - `docs/superpowers/plans/2026-11-29-wfh-monitoring-dashboard.md` (rencana TDD, 10 task)
> - `tasks/plan.md` (plan eksekusi, T1–T10) · `tasks/todo.md` (checklist)
>
> Status: **diimplementasikan sesuai rencana; CLOSED 2026-11-30** (T1–T10,
> gate penuh + smoke browser di commit closeout; review human closeout
> DISETUJUI 2026-11-30).

## Capability Map (Phase 0)

| Module id | Responsibility | Depends on |
|---|---|---|
| `wfh-monitoring-overview` | Endpoint `GET /admin/wfh/monitoring` diperkaya: agregat per tim, stats kepatuhan, tren 7 hari kerja + delta, semantik "belum lapor" berbasis laporan tersubmit, filter user aktif | — |
| `wfh-reminder-endpoint` | Endpoint `POST /admin/wfh/remind`: kirim pengingat per-baris/bulk dengan guard scope + guard audiens, audit `wfh_reminder_sends`, email reason-free | `wfh-monitoring-overview` |
| `wfh-monitoring-ui` | Tab "Papan Harian" dibangun ulang sesuai desain Pencil: navigasi tanggal, tren, donut, Perlu Perhatian + dialog pengingat, kartu kepatuhan per tim, Laporan Terbaru + hand-off "Lihat semua" | `wfh-monitoring-overview`, `wfh-reminder-endpoint` |

**Build order:** `wfh-monitoring-overview` → `wfh-reminder-endpoint` →
`wfh-monitoring-ui` (urutan ini juga urutan plan T1 → T2 → T3..T10).

**Mengapa tiga modul, bukan satu.** Ketiganya punya konsumen/data berbeda dan
bisa diverifikasi terpisah: overview mengubah kontrak read dengan salah satu
perubahan semantik yang merambat ke cron (`getUsersWithoutReport`), reminder
adalah kontrak write dengan guard audit sendiri, dan UI hanya mengonsumsi
keduanya. `wfh-reminder-endpoint` butuh definisi "belum lapor" dari overview;
UI butuh kedua kontrak. Tidak ada siklus, arah dependensi satu arah.

## Objective

Halaman Monitoring WFH (`/monitoring`) saat ini menyajikan dua daftar telanjang
(siapa belum absen, siapa belum membuat laporan) yang dikelompokkan per tim —
tidak sesuai desain Pencil `Monitoring Page` (frame `M4Th5S` di
`pencil-new.pen`) yang menggambarkan dashboard: kartu filter tanggal dengan
ringkasan, tiga kartu statistik (tren 7 hari, donut Patuh vs Tidak Patuh,
Perlu Perhatian), grid kartu kepatuhan per tim, dan tabel Laporan Terbaru.

Owner ingin implementasi menyamai susunan layout dan konsep desain tersebut,
mendukung data yang disajikan desain, dan memakai komponen yang sama (card,
progress bar, pie chart, tabel) — dengan warna/gaya mengikuti komponen
animate-ui sistem ini, bukan pariti piksel.

**Kebenaran kepatuhan (keputusan owner 2026-11-29):** "sudah lapor" = user
mempunyai laporan tersubmit (`pending`/`approved`) untuk tanggal itu. Satu
submission cukup — hanya absen, hanya kegiatan, atau keduanya. Draft, laporan
`rejected`, atau tanpa laporan = belum lapor. Absensi **tidak** masuk
perhitungan kepatuhan; ia hanya angka informasional.

**Target users:** pemegang `wfh.monitoring.view` — admin (semua user), kepala
bidang (satu bidang), kepala tim (tim sendiri). Staf tidak melihat halaman.

**Success = semua kondisi ini benar:**

1. `GET /admin/wfh/monitoring` mengembalikan, di samping field lama
   (`date`, `team_id`, `field_id`, `not_checked_in`, `no_report`), field
   `teams[]` (`id`, `name`, `member_count`, `submitted`, `not_submitted`),
   `stats` (`total_members`, `compliant`, `non_compliant`, `not_checked_in`),
   `trend[]` (7 hari kerja terakhir berakhir pada tanggal terpilih,
   `{date, count}`), `trend_delta` (persen vs 7 hari kerja sebelumnya, `null`
   bila tidak ada pembanding), dan `attention_total` (= `stats.non_compliant`
   = `no_report.length`).
2. `no_report` berarti "belum lapor" pada definisi di atas; `not_checked_in`
   dan `no_report` serta seluruh agregat hanya berisi user **aktif**
   (`is_active = true`). `teams[]` tidak memuat kartu sintetis untuk user
   tanpa tim; mereka tetap terhitung di `stats`, `trend`, dan perhatian.
3. `trend[]` dihitung dari laporan `pending`/`approved` dan mengikuti setting
   `wfh_allowed_days`.
4. `POST /admin/wfh/remind` menerima `{user_ids: int[] (1..100), date?: date}`
   dengan middleware `permission:wfh.monitoring.view`; menolak (tanpa
   mengirim mail apa pun) user di luar scope aktor (403) dan user yang sudah
   submit/inaktif (domain error); sukses → satu `WfhReminderNotification`
   ter-queue per penerima (email reason-free menyebut tanggal, tanpa klaim
   status absen), satu baris audit `wfh_reminder_sends`
   (`user_id`, `report_date`, `sent_by`, `sent_at`) per penerima, respons
   `{success, data: {sent: n}}`. Tidak ada guard waktu (bebas kapan saja).
   **Batas per penerima:** satu pengingat per (user, tanggal) — baris audit
   unik di level DB; pengiriman ulang ke penerima yang sama mengembalikan
   `sent: 0` dan mengirim nol email, sehingga atasan tidak bisa menumpuk
   pengingat di satu kotak masuk. Scope fail-closed: akun tanpa tim/bidang
   ditolak 403 (bukan scope organisasi), dan kepala tim hanya boleh membuka
   tim yang ia pimpin.
5. Cron `wfh:send-reminders` tetap memakai guard waktu/weekend/idempotensi
   miliknya sendiri; audiensnya ikut melebar sesuai definisi "belum lapor" +
   active-only. Baris guard ditulis setelah kirim berhasil: audiens kosong
   tetap menutup hari, kegagalan kirim tidak (run berikutnya mengulang,
   at-least-once); deskripsi/testnya diperbarui.
6. Tab "Papan Harian" merender: kartu navigasi tanggal (ringkasan
   "N belum absen · M belum lapor", prev/next hari, pemilih tanggal, tombol
   "Hari ini", label dinamis "Hari ini" vs format `id-ID` panjang), kartu
   Tren 7 Hari (bar chart + delta), kartu Patuh vs Tidak Patuh (donut dengan
   persen di tengah + legenda), kartu Perlu Perhatian (maks 5 baris, badge
   `N orang`, tag "Belum lapor", tombol "Lihat detail"), section Kepatuhan per
   Tim (legenda Sudah/Belum lapor, kartu per tim dengan "N anggota", progress
   bar **2 segmen**, stat "N Sudah lapor" dan "N Belum lapor" saja, tombol
   Unduh PDF per tim tetap ada di header kartu bila ber-`wfh.report.export_pdf`),
   dan kartu Laporan Terbaru (≤10 baris, subjudul `N laporan masuk
   <label tanggal>`).
7. Dialog "Lihat detail" menyajikan seluruh `no_report` sebagai tabel dengan
   checkbox per baris + select-all, tombol "Kirim Pengingat (N)" (disabled
   saat 0 dipilih), konfirmasi jumlah terkirim, dan pesan error server yang
   tetap terlihat tanpa menutup dialog.
8. "Lihat semua" berpindah ke tab "Semua Laporan" dan menerapkan tanggal
   terpilih sebagai `date_from`/`date_to`; kontrol filter tab itu tetap bisa
   diubah.
9. Statistik harian mengikuti tanggal terpilih (default hari ini); semua label
   tanggal dinamis.
10. `postman/specs/openapi.yaml` (versi `6.17.0`) mendokumentasikan field baru
    dan operation `remindWfhUsers`; `resources/js/api/types.ts` mengikuti.
11. Gate penuh hijau: `php artisan test --compact`, `vendor/bin/pint --test`,
    `npx tsc --noEmit`, `npm run build`, `npm test`, plus browser smoke admin
    dan kepala tim terdokumentasi di commit.

## Tech Stack

- PHP 8.4.5 (host), constraint `^8.2`; Laravel `^12.69`; PostgreSQL 15;
  Laravel Sanctum (bearer); Spatie Permission (`wfh.monitoring.view`,
  `wfh.report.export_pdf`).
- Domain folder `app/Domains/Wfh/` (controller → `WfhRepositoryInterface`),
  envelope `App\Support\Http\ApiResponse`, `WorkdayWindow` pattern
  (`app/Domains/Dashboard/Services/WorkdayWindow.php`) untuk jendela hari kerja.
- Notifikasi: `App\Notifications\WfhReminderNotification` (`ShouldQueue`, mail),
  view `resources/views/emails/wfh-reminder.blade.php`.
- React `^19.2.7` + Redux Toolkit `^2.13.0` + react-router-dom; recharts via
  `components/ui/chart.tsx` (`ChartContainer`); primitif Radix melalui
  `@animate-ui/react/primitives/radix-ui`; ikon `lucide-react`; `date-fns`
  (sudah terpasang). TypeScript `^5.9.3`, Vitest `^5.0.5` + jsdom + RTL.
- **Tanpa dependency Composer/npm baru.**

## Commands

Dari root repo:

```bash
# Backend — per task
php artisan test --compact tests/Feature/Wfh/WfhMonitoringTest.php
php artisan test --compact tests/Feature/Wfh/WfhReminderCommandTest.php
php artisan test --compact tests/Feature/Wfh/WfhRemindEndpointTest.php
php artisan test --compact tests/Feature/Wfh            # suite WFH utuh

# Frontend — per task
npx vitest run resources/js/api/wfh-monitoring.test.ts
npx vitest run resources/js/store/wfhMonitoringSlice.test.ts
npx vitest run resources/js/components/wfh/monitoring/date-navigation.test.tsx
npx vitest run resources/js/components/wfh/monitoring/trend-chart.test.tsx
npx vitest run resources/js/components/wfh/monitoring/compliance-donut.test.tsx
npx vitest run resources/js/components/wfh/monitoring/attention-card.test.tsx
npx vitest run resources/js/components/wfh/monitoring/attention-dialog.test.tsx
npx vitest run resources/js/components/wfh/monitoring/team-compliance-card.test.tsx
npx vitest run resources/js/pages/wfh/MonitoringPage.test.tsx

# Kontrak OpenAPI (parse saja; tidak ada validator khusus di CI)
php -r 'require "vendor/autoload.php"; Symfony\Component\Yaml\Yaml::parseFile("postman/specs/openapi.yaml"); echo "valid\n";'

# Gate penuh
php artisan test --compact
vendor/bin/pint --test
npx tsc --noEmit
npm run build
npm test

# Browser smoke (stack lokal)
npm run dev            # vite dev + backend lokal
```

Rencana task-by-task ada di
`docs/superpowers/plans/2026-11-29-wfh-monitoring-dashboard.md`; plan eksekusi
eoffice di `tasks/plan.md` + `tasks/todo.md`.

## Project Structure

| Path | Peran |
|---|---|
| `app/Domains/Wfh/Repositories/WfhRepositoryInterface.php` | + `getMonitoringOverview(date, teamId, fieldId)`; `getUsersWithoutReport` berubah semantik |
| `app/Domains/Wfh/Repositories/EloquentWfhRepository.php` | Agregat per tim, stats, tren ber-window (`wfh_allowed_days`), delta; `monitoringUserQuery` + `is_active` |
| `app/Domains/Wfh/Http/Controllers/WfhMonitoringController.php` | Merge overview ke payload `ApiResponse::ok`; resolver scope tetap satu sumber |
| `app/Domains/Wfh/Http/Controllers/WfhReminderController.php` | `POST /admin/wfh/remind`: validasi, guard scope + audiens all-or-nothing, queue notifikasi, audit |
| `app/Domains/Wfh/Models/WfhReminderSend.php` | Model audit `wfh_reminder_sends` |
| `database/migrations/2026_11_29_000001_create_wfh_reminder_sends_table.php` | Tabel audit: `user_id`, `report_date`, `sent_by`, `sent_at`, timestamps |
| `app/Notifications/WfhReminderNotification.php` | + parameter `reportDate`; pesan reason-free |
| `resources/views/emails/wfh-reminder.blade.php` | Body menyebut tanggal, tanpa klaim status absen |
| `app/Console/Commands/SendWfhReminders.php` | Call site meneruskan tanggal (perilaku guard tidak berubah) |
| `routes/api.php` | Route `POST /admin/wfh/remind` (gate `wfh.monitoring.view`) |
| `postman/specs/openapi.yaml` | Skema `MonitoringTeam`/`MonitoringStats`/`MonitoringTrendDay`, perluasan `WfhMonitoringResponse.data`, op `remindWfhUsers`, versi `6.17.0` |
| `resources/js/api/types.ts` | Tipe baru + perluasan `WfhMonitoringData` + `RemindWfhQuery` |
| `resources/js/api/wfh-monitoring.ts` | `remindWfhUsers(query)` (envelope `{sent}`) |
| `resources/js/store/wfhMonitoringSlice.ts` | Thunk `remindWfhUsers` + `board.lastRemindSent` |
| `resources/js/components/wfh/monitoring/date-navigation.tsx` | Kartu tanggal: ringkasan, prev/next, `DateInput`, "Hari ini", helper `dateLabel` |
| `resources/js/components/wfh/monitoring/trend-chart.tsx` | Bar chart 7 hari + delta |
| `resources/js/components/wfh/monitoring/compliance-donut.tsx` | Donut Patuh vs Tidak Patuh + persen tengah + legenda |
| `resources/js/components/wfh/monitoring/attention-card.tsx` | ≤5 baris perhatian, badge total, tombol "Lihat detail" |
| `resources/js/components/wfh/monitoring/attention-dialog.tsx` | Tabel checkbox + select-all + kirim pengingat |
| `resources/js/components/wfh/monitoring/team-compliance-card.tsx` | Kartu tim: anggota, progress bar 2 segmen, 2 stat, PDF gate |
| `resources/js/pages/wfh/MonitoringPage.tsx` | Komposisi board + Laporan Terbaru + hand-off "Lihat semua" |
| `CAPABILITY-MAP.md`, `CAPABILITY-MAP-frontend.md`, `CHANGELOG.md` | Pembaruan status modul + entri rilis |

## Code Style

Ikuti gaya existing: pesan domain dan UI berbahasa Indonesia; `api.*` resolve
`Unwrapped<T>` dengan `requireData`; controller memvalidasi lalu mendelegasikan
ke repository; helper murni sebagai method static; tanpa `any` di TypeScript.
Interface yang dikunci untuk modul ini:

```php
// WfhRepositoryInterface
/** @return array{teams: list<array{id:int,name:string,member_count:int,submitted:int,not_submitted:int}>, stats: array{total_members:int,compliant:int,non_compliant:int,not_checked_in:int}, trend: list<array{date:string,count:int}>, trend_delta: float|null} */
public function getMonitoringOverview(string $date, ?int $teamId = null, ?int $fieldId = null): array;

/** Hanya user tanpa laporan LIVE (pending/approved); aktif saja. */
public function getUsersWithoutReport(string $date, ?int $teamId = null, ?int $fieldId = null): array;
```

```php
// WfhReminderNotification — reason-free, menyebut tanggal
public function __construct(
    private string $currentTime,
    private string $currentDate,
    private ?string $reportDate = null,
) {}
```

```ts
export interface MonitoringTeam {
  id: number;
  name: string;
  member_count: number;
  submitted: number;
  not_submitted: number;
}

export function remindWfhUsers(
  query: RemindWfhQuery,
): Promise<{ sent: number }>; // api.post + requireData
```

```tsx
// Pola komposisi board: setiap kartu menerima data murni, tanpa akses store.
<AttentionCard users={board.data.no_report.slice(0, 5)} total={board.data.attention_total} onOpenDetail={openAttention} />
```

## Testing Strategy

- **Framework:** PHPUnit 11 (`RefreshDatabase`, `Notification::fake()`,
  seeder `RolePermissionSeeder`/`SettingsSeeder`) dan Vitest + jsdom (RTL,
  `resources/js/test/portal.ts` untuk primitif portal Radix/animate-ui).
- **Feature PHP:** bentuk payload agregat per scope peran (admin/KB/KT);
  semantik belum-lapor (draft/rejected/tanpa laporan → belum lapor;
  laporan tersubmit berisi absen saja / kegiatan saja → sudah lapor); user
  inaktif tidak muncul di seksi mana pun termasuk audiens cron; jendela tren
  menghormati `wfh_allowed_days`; `trend_delta` null-safe; endpoint remind
  (403 lintas scope, tolakan user yang sudah submit all-or-nothing, validasi
  422, mail ter-queue per penerima, baris audit, default tanggal, tanpa guard
  waktu).
- **Vitest:** client `remindWfhUsers` (body persis, `date` opsional), slice
  (payload diperkaya utuh, thunk remind fulfilled/rejected), komponen
  (label tanggal dinamis, cap 5 + badge total, donut/persen, seleksi + bulk
  dialog, kartu tim 2 segmen tanpa label "Tidak absen", PDF gate), halaman
  (semua seksi dari payload, hand-off "Lihat semua" membawa tanggal, refetch
  saat tanggal berubah, gate `monitoring.view`/`export_pdf` tetap utuh).
- **Test lama yang kontraknya berubah** (board lama, `WfhReminderCommandTest`)
  diperbarui di task yang sama yang mengubah kontraknya — tidak ada test yang
  dihapus demi hijau.
- **Urutan:** RED → GREEN → commit per task. Gate penuh dijalankan sekali di
  closeout; flake vitest ditriase dengan rerun solo (`--maxWorkers=1`)
  sebelum dianggap regresi.
- **Kontrak:** parse YAML + `npx tsc --noEmit` sebelum dan sesudah edit
  OpenAPI/tipe.

## Boundaries

**Always:**

- Samakan path, query, dan bentuk respons dengan `openapi.yaml` +
  `routes/api.php` sebelum menulis kode; perbarui kontrak bersamaan dengan
  perubahan.
- Pertahankan otorisasi di server: scope monitoring dan guard audiens
  reminder tidak pernah diganti asumsi UI; gate UI hanya menyembunyikan.
- Pakai `ApiResponse` untuk envelope dan `toUiError` untuk error UI; pesan
  domain server diteruskan apa adanya.
- Jalankan test yang relevan sebelum setiap commit dan seluruh gate sebelum
  closeout.
- Semua angka kepatuhan memakai definisi "laporan tersubmit" + user aktif;
  jangan mencampur absensi ke donut/kartu tim/perhatian.

**Ask first:**

- Mengubah keputusan semantik kepatuhan (misal memasukkan `draft` sebagai
  sudah lapor), menambah alasan perhatian di luar "belum lapor", atau
  memberikan kartu sintetis "Tanpa Tim".
- Mengubah guard cron `wfh:send-reminders` (waktu/weekend/idempotensi) atau
  menambah dedup per-user di endpoint remind.
- Menambah dependency baru, mengubah `api/client.ts`/`nav-registry.ts`, atau
  menyentuh modul di luar `wfh-monitoring-*`.

**Never:**

- Mengirim reminder ke user yang sudah submit, user inaktif, atau user di
  luar scope aktor — termasuk pengiriman parsial sebelum penolakan.
- Menghitung absensi sebagai kepatuhan atau menampilkan label "Tidak absen"
  pada kartu tim/segmen.
- Mengisi statistik dari perhitungan client-side yang tidak didukung
  endpoint, atau mengirim `field_id`/scope apa pun dari client.
- Menyembunyikan/menghapus test yang gagal agar hijau, atau mengklaim hasil
  browser smoke yang belum dijalankan.

## Risks

| Risiko | Dampak | Mitigasi |
|---|---|---|
| Semantik `no_report` baru diam-diam mengubah pemanggil lain | Data/reminder salah | Grep pemanggil di T1; hanya cron + monitoring; `WfhReminderCommandTest` diperbarui di task yang sama |
| Kirim pengingat parsial sebelum menolak seleksi campuran | Inkonsistensi terlihat user | Guard all-or-nothing sebelum `Notification::send`; test assert nol mail saat ditolak |
| Jendela tren melenceng dari `wfh_allowed_days` | Bar tren salah | Test jendela mengunci terhadap setting |
| Dialog + checkbox Radix flake di jsdom | Suite flaky | Reuse `test/portal.ts`; triase rerun solo |
| Kontrak openapi drift | Kontrak busuk | Kontrak + tipe + client satu task; closeout re-check |

## Assumptions (minta koreksi bila salah)

1. **Tiga modul** adalah pemecahan yang benar dari satu request — bukan satu
   modul monolitik; build order overview → reminder → UI.
2. Scope monitoring tidak berubah (admin/KB/KT); tidak ada permission baru —
   endpoint remind memakai gate `wfh.monitoring.view` yang sudah ada.
3. Tabel audit baru `wfh_reminder_sends` terpisah dari
   `wfh_reminder_dispatches` milik cron; tidak ada backfill.
4. Email pengingat tetap reason-free (tidak menyebut apakah user sudah absen
   atau belum); cron dan endpoint memakai template yang sama.
5. Laporan Terbaru memakai state lokal halaman, bukan slice list tab "Semua
   Laporan"; hand-off menerapkan tanggal terpilih sebagai
   `date_from`/`date_to`.
6. Rotasi root: `profile-photo` + `webp-evaluation` pindah ke
   `SPEC-profile-photo.md` (isi tidak berubah); `CAPABILITY-MAP.md` dan
   `CHANGELOG.md` tetap akumulatif.

## Open Questions

Tidak ada keputusan terbuka — semuanya terkonfirmasi owner 2026-11-29 (opsi A
backend diperluas; pengingat bebas waktu; kepatuhan = laporan tersubmit;
active-only; tanpa kartu Tanpa Tim; 2 segmen; email reason-free; audit table;
hand-off tanggal). Assumptions di atas adalah panggilan asisten yang perlu
dikonfirmasi saat review.
