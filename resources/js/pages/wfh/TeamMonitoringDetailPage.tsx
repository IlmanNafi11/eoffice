/**
 * TeamMonitoringDetailPage — halaman detail satu tim dari papan monitoring
 * WFH (Task 6, plan wfh-monitoring-ux).
 *
 * Kontrak (design doc 2026-12-05 §7):
 * - Rute `/monitoring/teams/:teamId` di dalam guard yang sama dengan
 *   `/monitoring`; data SELALU dari endpoint (`fetchWfhTeamDetail`) sehingga
 *   deep-link/refresh aman dan 403 dari server tampil sebagai pesan domain.
 * - Tanggal datang dari `?date=` (ditulis papan saat ganti tanggal); invalid
 *   atau absen jatuh ke hari ini — dan back link membawa tanggal EFEKTIF itu
 *   kembali ke papan agar supervisor tetap di tanggal yang sedang diperiksa.
 * - Tanpa `DateNavigation`: tanggal dipilih di papan, bukan di sini.
 * - `?date=` dibaca pada setiap perubahan URL: mengedit tanggal manual di
 *   URL di tengah sesi tetap dihormati karena `date` ikut dependency fetch
 *   — berbeda dengan papan yang hanya membaca saat mount.
 * - Tabel glance: Nama (uppercase), NIP ("–" saat null), Sesi WFH (chip,
 *   "–" saat kosong), Kegiatan (jumlah), Status Laporan (badge; `null`
 *   dirender "Belum lapor" — tim tanpa laporan justru kasus yang dicari).
 * - Error fetch → pesan `toUiError` di `role="alert"`.
 */
import { useEffect } from "react";
import { Link, useParams, useSearchParams } from "react-router-dom";
import { ArrowLeft } from "lucide-react";

import { Button } from "@/components/ui/button";
import {
  Card,
  CardContent,
  CardDescription,
  CardHeader,
  CardTitle,
} from "@/components/ui/card";
import { Skeleton } from "@/components/ui/skeleton";
import { WfhStatusBadge } from "@/components/wfh/status-badge";
import { WFH_SESSION_LABELS } from "@/lib/wfh-session-labels";
import { formatLongDate, resolveUrlDate } from "@/lib/utils";
import type { MonitoringTeamMember, WfhSession } from "@/api/types";
import { useAppDispatch, useAppSelector } from "@/store/hooks";
import {
  fetchWfhTeamDetail,
  selectWfhMonitoringTeamDetail,
} from "@/store/wfhMonitoringSlice";

/** Tanda pisah untuk nilai yang tidak ada (NIP sesi kosong). */
const DASH = "–";

/** Label sesi dari nama sesi server; nama tak dikenal dilewatkan apa adanya. */
function sessionLabel(session: string): string {
  return WFH_SESSION_LABELS[session as WfhSession] ?? session;
}

function MemberRow({ member }: { member: MonitoringTeamMember }) {
  return (
    <tr data-testid={`team-detail-member-${member.id}`} className="border-b border-border/60">
      <td className="py-2 pr-4 font-medium uppercase">{member.name}</td>
      <td className="py-2 pr-4 text-muted-foreground">{member.nip ?? DASH}</td>
      <td className="py-2 pr-4">
        {member.sessions.length === 0 ? (
          <span className="text-muted-foreground">{DASH}</span>
        ) : (
          <span className="flex flex-wrap gap-1">
            {member.sessions.map((session) => (
              <span
                key={session}
                className="inline-flex items-center rounded-full bg-muted px-2 py-0.5 text-xs font-medium text-muted-foreground"
              >
                {sessionLabel(session)}
              </span>
            ))}
          </span>
        )}
      </td>
      <td className="py-2 pr-4 text-right">{member.activity_count}</td>
      <td className="py-2">
        {member.report_status ? (
          <WfhStatusBadge status={member.report_status} />
        ) : (
          <span className="text-sm text-muted-foreground">Belum lapor</span>
        )}
      </td>
    </tr>
  );
}

export function TeamMonitoringDetailPage() {
  const dispatch = useAppDispatch();
  const { teamId } = useParams<{ teamId: string }>();
  // Strict digits: `Number.parseInt("12abc")` silently yields 12 and would
  // fetch a team the URL never named. The route segment is the source of
  // truth, so anything that is not a pure positive integer takes the
  // "ID tim tidak valid" branch (ship review #52 nit).
  const id = teamId && /^\d+$/.test(teamId) ? Number(teamId) : Number.NaN;
  const [searchParams] = useSearchParams();
  // Tanggal efektif: URL bila valid, selain itu hari ini. Dibaca sekali —
  // halaman tidak punya navigasi tanggal sendiri (design §7).
  const date = resolveUrlDate(searchParams.get("date"));

  const detail = useAppSelector(selectWfhMonitoringTeamDetail);

  useEffect(() => {
    if (Number.isFinite(id)) dispatch(fetchWfhTeamDetail({ teamId: id, date }));
  }, [dispatch, id, date]);

  const backLink = `/monitoring?date=${date}`;
  const backButton = (
    <Button variant="outline" size="icon-sm" asChild>
      <Link to={backLink} aria-label="Kembali ke papan monitoring" data-testid="team-detail-back">
        <ArrowLeft aria-hidden="true" className="size-4" />
      </Link>
    </Button>
  );

  if (!Number.isFinite(id)) {
    // Same escape hatch as the fetch-error branch: an invalid segment
    // (manual URL edit) still gets a way back to the board.
    return (
      <div className="flex flex-col gap-3">
        <p className="text-sm text-destructive" role="alert">
          ID tim tidak valid.
        </p>
        {backButton}
      </div>
    );
  }

  // Stale-data guard: query (tim ATAU tanggal) yang tidak cocok dengan URL
  // adalah data basi — render skeleton, bukan isi sebelumnya. Fetch yang
  // gagal juga: error query terkini harus tampil meski data lama masih
  // tersimpan di slice (ship review #49 B1 — sebelumnya guard hanya
  // membandingkan teamId dan error butuh `!detail.data`, sehingga fetch
  // tim/tanggal lain yang gagal merender baris data lama tanpa alert).
  //
  // Refetch yang MASIH BERJALAN juga: `pending` menimpa `query` dengan
  // tim/tanggal baru, jadi `queryStale` sudah melonggarkan guard — tapi
  // sebelumnya skeleton mensyaratkan `data === null`, sehingga baris
  // tim/tanggal LAMA tampil tanpa indikator selama fetch baru berjalan
  // (ship review #52: dipin test in-flight D1→D2; skeleton adalah satu-satunya
  // sinyal karena header memakai tanggal URL, bukan `detail.data.date`).
  const queryStale =
    detail.query === null || detail.query.teamId !== id || detail.query.date !== date;
  if (queryStale || detail.status === "loading") {
    return (
      <div className="space-y-2" data-testid="team-detail-loading">
        <Skeleton className="h-8 w-64" />
        <Skeleton className="h-32 w-full" />
        <Skeleton className="h-32 w-full" />
      </div>
    );
  }

  if (detail.error) {
    return (
      <div className="flex flex-col gap-3">
        <p
          className="rounded-lg border border-destructive/40 bg-destructive/10 px-3 py-2 text-sm text-destructive"
          role="alert"
          data-testid="team-detail-error"
        >
          {detail.error}
        </p>
        {backButton}
      </div>
    );
  }

  if (!detail.data) return null;

  const { team, members } = detail.data;

  return (
    <div className="flex flex-col gap-6" data-testid="team-monitoring-detail">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <div className="flex items-center gap-3">
          {backButton}
          <div>
            <h1 className="text-lg font-semibold">{team.name}</h1>
            <p className="flex flex-wrap items-center gap-1 text-sm text-muted-foreground">
              <span>{team.member_count} anggota</span>
              <span aria-hidden="true">·</span>
              <span>{formatLongDate(date)}</span>
            </p>
          </div>
        </div>
      </div>

      <Card>
        <CardHeader>
          <CardTitle>Anggota tim</CardTitle>
          <CardDescription>
            Status laporan dan sesi WFH per anggota pada tanggal ini.
          </CardDescription>
        </CardHeader>
        <CardContent>
          {members.length === 0 ? (
            <p className="py-8 text-center text-sm text-muted-foreground">
              Tim ini belum memiliki anggota aktif.
            </p>
          ) : (
            <div className="overflow-x-auto">
              <table className="w-full text-sm" data-testid="team-detail-table">
                <thead>
                  <tr className="border-b border-border text-left text-muted-foreground">
                    <th className="py-2 pr-4 font-medium">Nama</th>
                    <th className="py-2 pr-4 font-medium">NIP</th>
                    <th className="py-2 pr-4 font-medium">Sesi WFH</th>
                    <th className="py-2 pr-4 text-right font-medium">Kegiatan</th>
                    <th className="py-2 font-medium">Status Laporan</th>
                  </tr>
                </thead>
                <tbody>
                  {members.map((member) => (
                    <MemberRow key={member.id} member={member} />
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </CardContent>
      </Card>
    </div>
  );
}
