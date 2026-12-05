/**
 * AttentionCard — user dengan kepatuhan di bawah threshold (modul dashboard).
 *
 * Kontrak:
 * - Hanya dirender bila backend mengirim `attention` (pemegang
 *   `wfh.monitoring.view`); urutan sudah dari backend (terendah dulu) — FE
 *   merender apa yang ada, tidak mengurut ulang.
 * - `threshold_note` ditampilkan apa adanya; `users: []` → empty state satu
 *   kalimat (bukan daftar kosong menyesatkan).
 * - Tiap baris dua baris: nama · tim di atas, "x/y hari" sebagai meta di
 *   bawah — mengikuti frame Pencil, dan tetap terbaca saat kolom sempit.
 * - Karakter Raka menempel di tepi bawah kanan kartu (bagian bawah terpotong
 *   oleh `overflow-hidden`), bukan mengambang di tengah baris.
 *   Murni dekoratif (`aria-hidden`), disembunyikan di layar sempit.
 */
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/components/ui/card";
import type { DashboardAttention } from "@/api/types";
import karakterRaka from "@/pages/dashboard/assets/karakter-raka.webp";

export function AttentionCard({ attention }: { attention: DashboardAttention | undefined }) {
  if (!attention) return null;

  return (
    <Card data-testid="attention-card" className="relative overflow-hidden">
      <CardHeader>
        <CardTitle>Perlu Perhatian</CardTitle>
        <CardDescription>{attention.threshold_note}</CardDescription>
      </CardHeader>
      <CardContent className="relative sm:pr-[132px]">
        {attention.users.length === 0 ? (
          <p className="text-sm text-muted-foreground" data-testid="attention-empty">
            Semua user memenuhi target kepatuhan.
          </p>
        ) : (
          <ul className="space-y-2">
            {attention.users.map((user) => (
              <li key={user.user_id} data-testid="attention-row" className="min-w-0 text-sm">
                <span className="block truncate">
                  {user.name}
                  {user.team ? <span className="text-muted-foreground"> · {user.team}</span> : null}
                </span>
                <span className="block text-xs text-muted-foreground tabular-nums">
                  {user.compliant}/{user.total} hari
                </span>
              </li>
            ))}
          </ul>
        )}
        <img
          src={karakterRaka}
          alt=""
          aria-hidden="true"
          className="pointer-events-none absolute -right-2 -bottom-6 hidden h-[150px] w-auto sm:block"
          data-testid="attention-character"
        />
      </CardContent>
    </Card>
  );
}
