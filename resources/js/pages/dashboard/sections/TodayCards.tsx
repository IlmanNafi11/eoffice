/**
 * TodayCards — kartu sambutan + status hari ini (modul dashboard).
 *
 * Konsep mengikuti hero "Dashboard Page" di Pencil: satu kartu berisi sapaan
 * dan ringkasan hari ini, bukan tiga kartu terpisah — lengkap dengan asset
 * background samar dan karakter di sisi kanan kartu (versi proyek, bukan
 * mascot Pencil yang dipakai mentah).
 *
 * Kontrak:
 * - Selama `status === "loading"` TANPA data lama, kartu diganti Skeleton.
 *   Saat refetch-on-focus berjalan di atas data lama, kartu tetap dirender
 *   (opacity halus di `DashboardPage`), bukan berkedip jadi skeleton
 *   (design §Refresh, keputusan 4; ship review #20 Required #4).
 * - Hari non-kerja (`is_workday:false`) → satu status netral tanpa blok
 *   absensi/rekap (menampilkan "semua orang belum absen" saat libur
 *   menyesatkan, design §Resolved Questions 5).
 * - Blok rekap (`scope`) hanya ada bila backend mengirimnya; angka selalu
 *   pembilang + penyebut ("3 dari 12 belum absen"), bukan persen telanjang.
 * - Badge status laporan memakai `WfhStatusBadge` — satu peta label + warna
 *   (draft=muted, pending=warning, approved=success, rejected=error).
 * - Geometri karakter hero: gambar `h-[224px]` (aset nadia 254×340 → lebar
 *   ter-render ±167px) melayang absolut di kanan-bawah; konten kartu
 *   menyisihkan `sm:max-w-[calc(100%-180px)]` — 13px slack. Naikkan tinggi
 *   karakter dan sesuaikan reservasi ini bersamaan, agar teks tidak pernah
 *   berada di bawah gambar (ship review #50, cek geometri).
 */
import { CalendarCheck2, FileText, Users } from "lucide-react";
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/components/ui/card";
import { Skeleton } from "@/components/ui/skeleton";
import { WfhStatusBadge } from "@/components/wfh/status-badge";
import type { DashboardFetchStatus } from "@/store/dashboardSlice";
import type { AuthUser, DashboardScopeRecap, DashboardToday } from "@/api/types";
import karakterNadia from "@/pages/dashboard/assets/karakter-nadia.webp";
import heroBg from "@/pages/dashboard/assets/hero-bg.webp";

interface TodayCardsProps {
  section: DashboardToday | undefined;
  status: DashboardFetchStatus;
  user?: AuthUser | null;
}

/** Sapaan sesuai jam lokal: pagi (04–10), siang (10–15), sore (15–18), malam. */
export function dayGreeting(date: Date): string {
  const hour = date.getHours();
  if (hour >= 4 && hour < 10) return "Selamat pagi";
  if (hour >= 10 && hour < 15) return "Selamat siang";
  if (hour >= 15 && hour < 18) return "Selamat sore";
  return "Selamat malam";
}

/** Blok status di dalam kartu sambutan: label kecil + isi. */
function StatusBlock({
  testId,
  icon,
  label,
  children,
}: {
  testId: string;
  icon: React.ReactNode;
  label: string;
  children: React.ReactNode;
}) {
  return (
    <div data-testid={testId} className="rounded-lg bg-muted/40 px-3 py-2.5">
      <p className="flex items-center gap-1.5 text-xs text-muted-foreground">
        {icon}
        {label}
      </p>
      <div className="mt-1 text-sm font-medium">{children}</div>
    </div>
  );
}

/** Blok absensi diri: "2/3 sesi" + sesi berikutnya (atau lengkap). */
function AttendanceBlock({ attendance }: { attendance: NonNullable<DashboardToday["me"]>["attendance"] }) {
  const { sessions_done, sessions_total, next_session } = attendance;
  return (
    <StatusBlock
      testId="today-attendance"
      icon={<CalendarCheck2 aria-hidden="true" className="size-3.5" />}
      label="Absensi hari ini"
    >
      <span className="tabular-nums">
        {sessions_done}/{sessions_total} sesi
      </span>
      <span className="block text-xs font-normal text-muted-foreground">
        {next_session ? `Sesi berikutnya: ${next_session}` : "Semua sesi selesai"}
      </span>
    </StatusBlock>
  );
}

/** Blok status laporan WFH hari ini (badge). */
function ReportBlock({ report }: { report: NonNullable<DashboardToday["me"]>["report"] }) {
  return (
    <StatusBlock
      testId="today-report"
      icon={<FileText aria-hidden="true" className="size-3.5" />}
      label="Laporan WFH"
    >
      {report ? (
        <WfhStatusBadge status={report.status} />
      ) : (
        <span className="font-normal text-muted-foreground">Belum ada laporan hari ini</span>
      )}
    </StatusBlock>
  );
}

/** Blok rekap cakupan (hanya pemegang `wfh.monitoring.view` pada hari kerja). */
function ScopeBlock({ scope }: { scope: DashboardScopeRecap }) {
  const pending = scope.team_reports_pending;
  return (
    <StatusBlock
      testId="today-scope"
      icon={<Users aria-hidden="true" className="size-3.5" />}
      label={`Rekap ${scope.label}`}
    >
      <span className="block">
        {scope.absent} dari {scope.users_total} belum absen
      </span>
      <span className="block text-xs font-normal text-muted-foreground">
        {scope.no_report} dari {scope.users_total} belum membuat laporan
        {pending != null ? ` · ${pending} laporan tim menunggu persetujuan` : ""}
      </span>
    </StatusBlock>
  );
}

/** Skeleton — bentuk kartu sambutan selama fetch berjalan. */
function TodaySkeleton() {
  return (
    <Card data-testid="today-skeleton">
      <CardHeader>
        <Skeleton className="h-5 w-56" data-testid="today-card-skeleton" />
        <Skeleton className="h-3 w-80" data-testid="today-card-skeleton" />
      </CardHeader>
      <CardContent className="grid gap-3 sm:grid-cols-3">
        {[0, 1, 2].map((i) => (
          <Skeleton key={i} className="h-14 w-full" data-testid="today-card-skeleton" />
        ))}
      </CardContent>
    </Card>
  );
}

export function TodayCards({ section, status, user }: TodayCardsProps) {
  if (status === "loading" && section === undefined) return <TodaySkeleton />;
  if (!section) return null;

  if (!section.is_workday) {
    return (
      <Card
        data-testid="today-non-workday"
        className="relative flex-row items-center justify-between gap-4 overflow-hidden bg-cover bg-center pr-0 [--card-spacing:--spacing(6)]"
        style={{ backgroundImage: `url(${heroBg})` }}
      >
        <CardHeader className="relative z-10 min-w-0 flex-1">
          <CardTitle>Hari ini bukan hari WFH</CardTitle>
          <CardDescription>Tidak ada absensi atau laporan yang diharapkan hari ini.</CardDescription>
        </CardHeader>
        <div className="absolute inset-0 z-0 bg-card/85" aria-hidden="true" />
        <img
          src={karakterNadia}
          alt=""
          aria-hidden="true"
          className="relative z-10 hidden h-[200px] w-auto self-end -mb-7 sm:block"
          data-testid="today-hero-character"
        />
      </Card>
    );
  }

  const me = section.me;
  const blocks = (me ? 1 : 0) + 1 + (section.scope ? 1 : 0);
  const gridCols = blocks >= 3 ? "sm:grid-cols-3" : blocks === 2 ? "sm:grid-cols-2" : "sm:grid-cols-1";

  return (
    <Card
      data-testid="today-hero"
      className="relative overflow-hidden bg-cover bg-center"
      style={{ backgroundImage: `url(${heroBg})` }}
    >
      <div className="absolute inset-0 bg-card/85" aria-hidden="true" />
      <div className="relative">
        <CardHeader>
          <CardTitle>
            {dayGreeting(new Date())}
            {user ? `, ${user.name}` : ""}!
          </CardTitle>
          <CardDescription>
            Hari ini Anda bekerja dari rumah — lengkapi absensi dan laporan kegiatan sebelum hari berakhir.
          </CardDescription>
        </CardHeader>
        {me || section.scope ? (
          <CardContent className={`grid gap-3 ${gridCols} sm:max-w-[calc(100%-180px)]`}>
            {me && <AttendanceBlock attendance={me.attendance} />}
            {me && <ReportBlock report={me.report} />}
            {section.scope && <ScopeBlock scope={section.scope} />}
          </CardContent>
        ) : null}
      </div>
      <img
        src={karakterNadia}
        alt=""
        aria-hidden="true"
        className="absolute -right-1 bottom-0 hidden h-[224px] w-auto sm:block"
        data-testid="today-hero-character"
      />
    </Card>
  );
}
