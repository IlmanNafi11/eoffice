/**
 * DashboardPage — beranda SPA (modul dashboard).
 *
 * Konsep & layout mengikuti frame "Dashboard Page" di Pencil: judul Beranda,
 * satu kartu sambutan/status hari ini (TodayCards), Tren Kepatuhan, lalu
 * baris dua kartu keputusan + perhatian, dan baris pintasan di bawah.
 * Komponen tetap animate-ui/shadcn yang sudah dipakai proyek.
 *
 * Alur:
 * - mount → `fetchDashboard` sekali (satu endpoint `GET /dashboard`; seksi
 *   per-permission diputuskan backend — FE merender apa yang ada);
 * - tab kembali terlihat (`visibilitychange` → visible) → refetch; selama
 *   refetch data lama tetap dirender dengan skeleton halus (opacity) di atas
 *   data lama, bukan blank (design §Refresh, keputusan 4);
 * - fetch gagal → pesan error siap tampil; data lama (bila ada) tetap
 *   dirender di atasnya (refetch halus).
 */
import { lazy, Suspense, useEffect } from "react";
import { Card, CardContent } from "@/components/ui/card";
import { fetchDashboard, selectDashboard } from "@/store/dashboardSlice";
import { useAppDispatch, useAppSelector } from "@/store/hooks";
import { useRefetchOnFocus } from "@/hooks/use-refetch-on-focus";
import { TodayCards } from "@/pages/dashboard/sections/TodayCards";
const TrendChart = lazy(() => import("@/pages/dashboard/sections/TrendChart").then((m) => ({ default: m.TrendChart })));
import { QueueCard } from "@/pages/dashboard/sections/QueueCard";
import { AttentionCard } from "@/pages/dashboard/sections/AttentionCard";
import { ShortcutsRow } from "@/pages/dashboard/sections/ShortcutsRow";
import { selectUser } from "@/store/authSlice";

export function DashboardPage() {
  const dispatch = useAppDispatch();
  const { data, status, error } = useAppSelector(selectDashboard);
  const user = useAppSelector(selectUser);

  useEffect(() => {
    void dispatch(fetchDashboard());
  }, [dispatch]);

  // Refetch saat tab kembali fokus; thunk terbaru dipakai lewat ref di hook.
  useRefetchOnFocus(() => void dispatch(fetchDashboard()));

  // Skeleton halus: refetch berjalan di atas data lama (bukan fetch pertama).
  const refetching = status === "loading" && data != null;
  // Dua kartu berdampingan hanya bila keduanya ada; satu kartu sendirian
  // mengambil lebar penuh agar tidak menyisakan kolom kosong.
  const sideBySide = Boolean(data?.queue && data?.attention);

  return (
    <div className="space-y-6">
      <div>
        <h1 className="text-2xl font-semibold tracking-tight">Beranda</h1>
        <p className="text-sm text-muted-foreground">Ringkasan hari ini sesuai peran Anda.</p>
      </div>

      {error && (
        <Card className="border-destructive/50" data-testid="dashboard-error" role="alert">
          <CardContent className="text-sm text-destructive">{error}</CardContent>
        </Card>
      )}

      <div className={refetching ? "space-y-6 opacity-60 transition-opacity" : "space-y-6"}>
        <TodayCards section={data?.today} status={status} user={user} />
        {data?.trend && (
          <Suspense
            fallback={<div data-testid="trend-chart-skeleton" className="h-64 animate-pulse rounded-lg bg-muted/50" />}
          >
            <TrendChart trend={data.trend} />
          </Suspense>
        )}
        <div className={sideBySide ? "grid gap-6 lg:grid-cols-2" : "grid gap-6"}>
          <QueueCard queue={data?.queue} />
          <AttentionCard attention={data?.attention} />
        </div>
      </div>

      <ShortcutsRow user={user} />
    </div>
  );
}
