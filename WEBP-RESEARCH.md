# Evaluasi WebP — bukti keputusan (2026-11-29)

Modul `webp-evaluation`. Riset ini mengukur apakah konversi format tersimpan ke
WebP layak. **Tidak ada file produksi, jalur upload, atau data lama yang diubah.**
Semua angka berasal dari fixture sintetis; probe bersifat sementara dan sudah
dihapus. Rincian rencana: `docs/superpowers/plans/2026-11-29-profile-photo-and-webp-research.md`.

## Lingkungan pengukuran

- PHP/GD 8.4.28, `imagecreatefromwebp`/`imagescale` tersedia; `memory_limit=1G`
  saat pengukuran (suite memakai 1G lewat `phpunit.xml`).
- dompdf/dompdf v3.1.6; render minimal menyematkan gambar dua kali pada 60 px
  memakai data URI (`data:image/...;base64,...`).
- Chromium 156.0.8078.114 (headless, Debian 13) — `canvas.toDataURL('image/webp')`
  menghasilkan `data:image/webp`, jadi encode WebP didukung.
- Image Docker `eoffice-app:latest`: GD dengan JPEG + WebP; dompdf v3.1.6;
  render WebP berhasil (PDF 60.892 byte vs JPEG 24.572 byte untuk fixture
  attendance).
- WebView/Safari lama **tidak diuji**. Safari 14+/iOS 14+ dan Firefox 65+
  mendukung WebP (lossy/lossless/alpha) menurut
  [FAQ WebP Google](https://developers.google.com/speed/webp/faq); Safari <14,
  iOS <14, dan WebView lama tidak memiliki dukungan penuh. Fallback browser
  tidak dibangun dalam riset ini.

## Fixture (sintetis, tidak dari data produksi)

| Kategori | Dimensi | Format sumber | Byte sumber | Isi |
|---|---|---|---:|---|
| attendance | 600×450 | JPEG q85 | 23.230 | gradasi + teks + 12 blok hijau |
| avatar | 256×256 | PNG | 3.069 | gradasi + elips wajah/baju |
| signature | 2000×2000 | PNG alpha | 16.061 | transparan + 64.600 piksel goresan gelap 1 px (horizontal vertikal) |
| attachment | 1600×1200 | JPEG q85 | 95.037 | grid 20×20 berwarna + 50 label teks |

Waktu encode adalah **median 10 kali encode** pada bitmap fixture yang sama.
PSNR dihitung pada piksel tidak-transparan (alpha < 100 dari 127); nilai
99,00 dB berarti bitmap identik. `alpha identik` berarti channel alpha sumber
dan kandidat sama persis di setiap piksel. `≤10%` pada PDF berlaku untuk waktu
median dan memori puncak terhadap format sumber pada kategori yang sama.

## Ukuran, waktu encode, dan kualitas

### Attendance (600×450, sumber JPEG 23.230 byte)

| Format | Byte | Hemat | Encode (ms) | PSNR (dB) | Alpha identik |
|---|---:|---:|---:|---:|---|
| JPEG q85 (sumber) | 23.230 | — | 0,60 | 99,00 | ya |
| JPEG q88 | 24.877 | −7,1% | 0,70 | 42,41 | ya |
| PNG lossless | 3.883 | 83,3% | 5,28 | 34,51 | ya |
| WebP q80 | 6.546 | 71,8% | 13,81 | 41,12 | ya |
| WebP q85 | 7.258 | 68,8% | 13,91 | 41,33 | ya |
| WebP lossless | 10.788 | 53,6% | 12,59 | 42,33 | ya |

### Avatar (256×256, sumber PNG 3.069 byte)

| Format | Byte | Hemat | Encode (ms) | PSNR (dB) | Alpha identik |
|---|---:|---:|---:|---:|---|
| PNG (sumber) | 3.069 | — | 1,52 | 99,00 | ya |
| JPEG q85 | 5.613 | −82,9% | 0,16 | 37,67 | ya |
| JPEG q88 | 6.183 | −101,5% | 0,16 | 38,21 | ya |
| WebP q80 | 2.498 | 18,6% | 3,46 | 38,46 | ya |
| WebP q85 | 2.890 | 5,8% | 3,69 | 38,86 | ya |
| WebP lossless | 5.540 | −80,5% | 4,33 | 39,59 | ya |

### Signature (2000×2000, sumber PNG alpha 16.061 byte)

| Format | Byte | Hemat | Encode (ms) | PSNR (dB) | Alpha identik | Goresan 1 px bertahan |
|---|---:|---:|---:|---:|---|---:|
| PNG (sumber) | 16.061 | — | 114,71 | 99,00 | ya | 64.600/64.600 (100%) |
| JPEG q85 | 63.188 | −293,4% | 7,81 | 99,00 | **tidak** | alpha hilang |
| WebP q80 | 7.548 | 53,0% | 154,21 | 99,00 | ya | 64.600/64.600 (100%) |
| WebP q85 | 7.546 | 53,0% | 159,98 | 99,00 | ya | 64.600/64.600 (100%) |
| WebP lossless | 7.506 | 53,3% | 158,65 | 99,00 | ya | 64.600/64.600 (100%) |

PSNR 99 dB pada tanda tangan muncul karena perbandingan hanya pada piksel
opaque; alpha dan goresan tipis diperiksa terpisah.

### Attachment (1600×1200, sumber JPEG 95.037 byte)

| Format | Byte | Hemat | Encode (ms) | PSNR (dB) | Alpha identik |
|---|---:|---:|---:|---:|---|
| JPEG q85 (sumber) | 95.037 | — | 4,23 | 99,00 | ya |
| JPEG q88 | 102.613 | −8,0% | 4,82 | 44,78 | ya |
| PNG lossless | 23.847 | 74,9% | 37,68 | 39,67 | ya |
| WebP q80 | 43.160 | 54,6% | 66,88 | 42,18 | ya |
| WebP q85 | 47.872 | 49,6% | 69,03 | 42,75 | ya |
| WebP lossless | 64.812 | 31,8% | 67,93 | 43,49 | ya |

## Biaya render PDF

Dua penyematan per dokumen, 10 render, waktu median dan memori puncak proses.

| Kategori / format | Waktu (ms) | Memori puncak (MB) | Δ vs sumber |
|---|---:|---:|---:|
| attendance JPEG (sumber) | 7,09 | 20,0 | — |
| attendance WebP q80 | 125,27 | 32,0 | +1.667% / +60% |
| attendance WebP q85 | 118,26 | 42,0 | +1.568% / +110% |
| attendance WebP lossless | 106,03 | 50,0 | +1.396% / +150% |
| avatar PNG (sumber) | 10,07 | 22,0 | — |
| avatar WebP q80 | 53,76 | 32,0 | +434% / +45% |
| signature PNG (sumber) | 1.377,35 | 60,0 | — |
| signature WebP q80 | 1.563,78 | 70,0 | +13,5% / +16,7% |
| signature WebP q85 | 1.484,89 | 80,0 | +7,8% / +33,3% |
| signature WebP lossless | 1.564,08 | 90,0 | +13,6% / +50% |
| attachment JPEG (sumber) | 12,36 | 42,0 | — |
| attachment WebP q80 | 842,61 | 59,5 | +6.717% / +41,7% |

Pada image Docker yang di-ship, render WebP attendance berhasil (PDF 60.892
byte vs JPEG 24.572 byte), tetapi lebih lambat 132,4 ms vs 41,1 ms — arah yang
sama dengan pengukuran host.

## Penerapan aturan keputusan

Aturan: hemat ukuran median **≥25% di setiap kategori**, PSNR **≥35 dB** pada
piksel tidak-transparan, alpha identik untuk tanda tangan dan goresan tipis
tidak hilang, kenaikan waktu/memori render PDF **≤10%** terhadap format sumber.

| Kategori | Hemat terbaik WebP | PSNR | Alpha + goresan | PDF ≤10% | Verdict |
|---|---:|---:|---|---|---|
| attendance | 71,8% (q80) | 41,12 dB | ya | **tidak** (+1.667% waktu, +60% memori) | **JANGAN** |
| avatar | **18,6% (q80)** | 38,46 dB | ya | **tidak** (+434% waktu, +45% memori) | **JANGAN** |
| signature | 53,3% (lossless) | 99,00 dB | ya (100% goresan) | **tidak** (waktu +13,6% lossless, +13,5% q80; memori +50%/+16,7%) | **JANGAN** |
| attachment | 54,6% (q80) | 42,18 dB | ya | **tidak** (+6.717% waktu, +41,7% memori) | **JANGAN** |

Catatan tambahan: avatar tidak memenuhi ambang ukuran 25% (18,6% pada WebP
q80 yang paling hemat). Tanda tangan lolos ukuran/kualitas/alpha tetapi gagal
ambang PDF pada konfigurasi lossless maupun q80; q85 lolos waktu (+7,8%) tapi
memori tetap +33,3%. PNG lossless pada attendance dan attachment memang
lebih kecil, tetapi PSNR 34,51/39,67 dB dan biaya encode 5–9× lebih tinggi;
ini bukan pengganti WebP dan tidak mengubah aturan keputusan.

## Rekomendasi akhir

**JANGAN** menjalankan migrasi format tersimpan ke WebP. Tidak ada kategori
fixture yang lulus keempat kriteria sekaligus: dua kategori gagal pada biaya
render PDF, avatar juga gagal pada ambang ukuran, dan tanda tangan tetap lebih
lambat/lebih berat di PDF meski hemat byte dan alpha utuh. Status quo
(JPEG/PNG sesuai format sumber, dengan downscale di upload) dipertahankan.

Ruang lingkup migrasi yang diusulkan: **tidak ada**. Jika reviewer membuka
kajian ulang, itu harus menjadi initiative terpisah dengan (1) fixture foto
nyata, (2) pengukuran PDF pada template WFH/Change sebenarnya, dan (3)
pertimbangan HTML `<picture>`/`Accept: image/webp` untuk klien. Perubahan
tersebut memerlukan persetujuan SPEC baru; riset ini tidak mengubah kode
produksi, tidak menjalankan backfill, dan tidak menambah dependency.

## Keterbatasan

- Fixture sintetis dipilih untuk menyerupai empat kategori, bukan pengganti
  foto absensi, wajah, atau lampiran produksi. Ukuran dan PSNR dapat bergeser
  pada konten nyata.
- Pengukuran PDF memakai dokumen minimal; template produksi memiliki layout,
  font, dan beberapa gambar tambahan yang dapat mengubah rasio biaya.
- Memori puncak dibaca per proses dengan `memory_get_peak_usage(true)`; OCSP/
  cache antar-proses tidak dimodelkan.
- WebView/Safari lama tidak diuji; tidak ada fallback browser dalam riset ini.
- Semua angka adalah median 10 run pada satu mesin host; tidak ada interval
  kepercayaan lintas mesin.
