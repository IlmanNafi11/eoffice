/**
 * Pre-check upload di sisi client (plan Task 9 bagian 1 — upload-errors).
 *
 * Rule disalin SECARA LITERAL dari FormRequest backend:
 * - `AppendAttendanceRequest`        → ATTENDANCE_RULE (jpg/jpeg/png, 2MB)
 * - `UploadChangePackageAttachmentsRequest` → ATTACHMENT_RULE (10 berkas, 10MB)
 * - kontrak signature (`StoreSignatureRequest` / deskripsi Profil) → SIGNATURE_RULE
 *
 * Tujuan: menolak file yang sudah pasti salah SEBELUM request network dikirim;
 * server tetap otoritas final (magic-byte, dimensi, dsb.). Tipe dicek via
 * `file.type` + ekstensi nama file (jsdom tidak punya decoder magic-byte).
 */
export interface UploadRule {
  /** Batas ukuran per berkas dalam byte (inklusif). */
  maxBytes: number;
  /** MIME yang diterima; ekstensi nama file dipetakan dari tipe ini. */
  mimeTypes: string[];
  /** Batas jumlah berkas (hanya rule multi-file). */
  maxCount?: number;
  /** Label Indonesia untuk pesan ("Tanda tangan", "Foto absensi", …). */
  label: string;
}

/** Tanda tangan profil: PNG/JPG/JPEG, maksimal 2MB. */
export const SIGNATURE_RULE: UploadRule = {
  maxBytes: 2 * 1024 * 1024,
  mimeTypes: ["image/png", "image/jpeg"],
  label: "Tanda tangan",
};

/** Foto absensi per sesi: JPG/JPEG/PNG, maksimal 2MB. */
export const ATTENDANCE_RULE: UploadRule = {
  maxBytes: 2 * 1024 * 1024,
  mimeTypes: ["image/jpeg", "image/png"],
  label: "Foto absensi",
};

/** Foto profil: JPG/JPEG/PNG/WebP, maksimal 2MB. */
export const PROFILE_PHOTO_RULE: UploadRule = {
  maxBytes: 2 * 1024 * 1024,
  mimeTypes: ["image/jpeg", "image/png", "image/webp"],
  label: "Foto profil",
};

/** Lampiran paket perubahan: JPG/JPEG/PNG, maksimal 10MB, maksimal 10 berkas. */
export const ATTACHMENT_RULE: UploadRule = {
  maxBytes: 10 * 1024 * 1024,
  mimeTypes: ["image/jpeg", "image/png"],
  maxCount: 10,
  label: "Lampiran",
};

const ACCEPTED_EXTENSIONS: Record<string, true> = {
  png: true,
  jpg: true,
  jpeg: true,
};
const PROFILE_PHOTO_EXTENSIONS: Record<string, true> = {
  ...ACCEPTED_EXTENSIONS,
  webp: true,
};

/** MB untuk pesan (`maxBytes` selalu kelipatan MB di rule yang ada). */
function maxMb(maxBytes: number): number {
  return maxBytes / (1024 * 1024);
}

/** Ekstensi nama file tanpa titik, huruf kecil; "" bila tak ada. */
function extensionOf(name: string): string {
  const dot = name.lastIndexOf(".");
  if (dot <= 0 || dot === name.length - 1) return "";
  return name.slice(dot + 1).toLowerCase();
}

/**
 * Validasi daftar berkas terhadap satu rule.
 * Returns `null` bila lolos; `string` pesan Indonesia siap tampil untuk
 * pelanggaran PERTAMA (jumlah → ukuran → tipe) — pesan sudah memakai
 * `rule.label`, jadi kunci field internal tidak pernah bocor ke UI.
 */
export function validateUploads(files: File[], rule: UploadRule): string | null {
  if (rule.maxCount !== undefined && files.length > rule.maxCount) {
    return `Maksimal ${rule.maxCount} ${rule.label.toLowerCase()}.`;
  }

  for (const file of files) {
    if (file.size > rule.maxBytes) {
      return `Ukuran ${rule.label.toLowerCase()} maksimal ${maxMb(rule.maxBytes)}MB.`;
    }
    const ext = extensionOf(file.name);
    const allowed = rule === PROFILE_PHOTO_RULE ? PROFILE_PHOTO_EXTENSIONS : ACCEPTED_EXTENSIONS;
    const extOk = ext !== "" && allowed[ext] === true;
    // MIME hadir tapi di luar allowlist → tolak (bisa dibuat-buat klien,
    // `application/x-httpd-php` bernama .png tidak boleh lolos pre-check).
    // MIME kosong (beberapa browser/agent) → ekstensi jadi satu-satunya
    // sinyal. Mirror server: `mimes` sniff isi, otoritas final tetap server.
    const mimePresent = file.type !== "";
    const mimeOk = mimePresent && rule.mimeTypes.includes(file.type.toLowerCase());
    if (!extOk || (mimePresent && !mimeOk)) {
      return `Format ${rule.label.toLowerCase()} harus ${formatLabel(rule)}.`;
    }
  }

  return null;
}

/** Daftar format yang disebut dalam pesan error, sesuai allowlist rule. */
function formatLabel(rule: UploadRule): string {
  if (rule === PROFILE_PHOTO_RULE) return "JPG, JPEG, PNG, atau WebP";
  return "JPG, JPEG, atau PNG";
}
