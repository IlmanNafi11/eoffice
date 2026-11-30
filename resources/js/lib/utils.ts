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
