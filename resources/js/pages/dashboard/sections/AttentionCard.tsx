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
 * - Karakter Raka adalah item flex in-flow (118px) yang duduk di dasar
 *   konten kartu (`items-end` + `-mb-7`): bagian bawahnya terpotong rapi
 *   oleh padding/border kartu, tanpa keluar dari sisi kanan. Bukan
 *   absolute — tidak ada overflow ke luar kartu.
 *   Murni dekoratif (`aria-hidden`), disembunyikan di layar sempit.
 */
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/components/ui/card";
import type { DashboardAttention } from "@/api/types";
import karakterRaka from "@/pages/dashboard/assets/karakter-raka.webp";

export function AttentionCard({ attention }: { attention: DashboardAttention | undefined }) {
  if (!attention) return null;

  return (
    <Card data-testid="attention-card" className="overflow-hidden">
      <CardHeader>
        <CardTitle>Perlu Perhatian</CardTitle>
        <CardDescription>{attention.threshold_note}</CardDescription>
      </CardHeader>
      <CardContent className="flex items-end justify-between gap-4">
        {attention.users.length === 0 ? (
          <p className="text-sm text-muted-foreground" data-testid="attention-empty">
            Semua user memenuhi target kepatuhan.
          </p>
        ) : (
          <ul className="min-w-0 flex-1 space-y-2 pb-1">
            {attention.users.map((user) => (
              <li key={user.user_id} data-testid="attention-row" className="text-sm">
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
          data-testid="attention-character"
          className="hidden h-[118px] w-auto shrink-0 self-end sm:block"
        />
      </CardContent>
    </Card>
  );
}
