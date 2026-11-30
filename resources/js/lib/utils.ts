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
