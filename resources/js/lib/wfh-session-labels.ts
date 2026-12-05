import type { WfhSession } from "@/api/types";

/**
 * Label bahasa Indonesia per sesi absensi WFH — satu sumber untuk editor
 * absensi, ringkasan baris daftar, detail laporan tim, dan detail
 * monitoring per tim (sebelumnya tiga salinan literal hidup berdampingan).
 */
export const WFH_SESSION_LABELS: Record<WfhSession, string> = {
  pagi: "Pagi",
  siang: "Siang",
  sore: "Sore",
};
