export { cn } from "cn"

/**
 * `yyyy-MM-dd` menurut jam lokal (default: sekarang). Format manual (bukan
 * `toISOString`) agar tidak tergeser timezone — dipakai `DateInput` dan
 * papan monitoring (default tanggal, label "Hari ini").
 */
export function formatLocalYmd(date: Date = new Date()): string {
  const m = String(date.getMonth() + 1).padStart(2, "0");
  const day = String(date.getDate()).padStart(2, "0");
  return `${date.getFullYear()}-${m}-${day}`;
}

/**
 * Nilai `?date=` yang dipercaya: format `YYYY-MM-DD` DAN tanggal kalender
 * yang sungguhan ada (`2026-02-30` ditolak — regex saja menerimanya). Nilai
 * tidak valid jatuh ke `fallback` (default: hari ini) — kontrak sama untuk
 * papan monitoring dan halaman detail tim (ship review #49 B6).
 */
export function resolveUrlDate(raw: string | null, fallback = formatLocalYmd()): string {
  // Year bound 1000–9999: every 4-digit string otherwise round-trips
  // (e.g. `0000-01-01`), but WFH dates live in real calendar years — the
  // board and detail pages never show year 999 or earlier.
  if (raw === null || !/^[1-9]\d{3}-\d{2}-\d{2}$/.test(raw)) return fallback;
  const [y, m, d] = raw.split("-").map(Number) as [number, number, number];
  const parsed = new Date(y, m - 1, d);
  return parsed.getFullYear() === y && parsed.getMonth() === m - 1 && parsed.getDate() === d
    ? raw
    : fallback;
}

/** Inisial nama untuk avatar fallback ("Budi Santoso" → "BS"). */
export function initials(name: string): string {
  return name
    .split(/\s+/)
    .filter(Boolean)
    .slice(0, 2)
    .map((part) => part[0]?.toUpperCase() ?? "")
    .join("");
}

/**
 * `2026-11-28` → "28 November 2026" (gaya panjang id-ID). Input kosong
 * atau tidak valid dikembalikan apa adanya agar UI tidak pernah merender
 * "Invalid Date" saat tanggal board belum termuat.
 */
export function formatLongDate(date: string): string {
  const parsed = new Date(`${date}T00:00:00`);
  if (date === "" || Number.isNaN(parsed.getTime())) return date;
  return new Intl.DateTimeFormat("id-ID", { dateStyle: "long" }).format(parsed);
}
