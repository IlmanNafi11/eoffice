/**
 * MonitoringPage — Papan Harian + Semua Laporan + ekspor PDF tim (modul
 * wfh-monitoring, komposisi plan Task 9).
 *
 * Alur:
 * - Dua tab (Papan Harian default / Semua Laporan) — semua pemilik
 *   `wfh.monitoring.view` melihat keduanya (gate route/menu di server +
 *   nav-registry; halaman ini tidak mengganti otorisasi server).
 * - Papan Harian: komposisi komponen dashboard dari payload enriched
 *   `fetchWfhBoard` — DateNavigation (ringkasan + prev/next + "Hari ini"),
 *   TrendChart (tren 7 hari + delta), ComplianceDonut (Patuh vs Tidak
 *   Patuh), AttentionCard + AttentionDialog (kirim pengingat via
 *   `remindWfhUsers`), grid TeamComplianceCard (PDF gate
 *   `wfh.report.export_pdf`), dan kartu "Laporan Terbaru" (≤10 baris).
 *   Laporan Terbaru memakai state lokal terpisah dari slice list tab
 *   "Semua Laporan"; "Lihat semua" membawa tanggal terpilih sebagai
 *   `date_from`/`date_to` ke tab tersebut (hand-off tanggal, keputusan
 *   owner 2026-11-29).
 * - Ekspor PDF rekap tim = tombol "Unduh PDF" di header kartu tim, gate
 *   `can(user, "wfh.report.export_pdf")`; memakai tanggal aktif board; wrapper
 *   `PdfDownloadButton`; error unduh dirender dekat tombol.
 * - Semua Laporan: tabel `WfhReportRow` + filter (status / tim via pinjaman
 *   `listTeams` / date_from+date_to / date / month / per_page). Filter lokal
 *   sampai "Terapkan" (reset ke halaman 1). `date_from`/`date_to` hanya
 *   dikirim berpasangan; `date` menang atas `month` (backend precedence —
 *   frontend hanya meneruskan yang terisi); `per_page` default (15) tidak
 *   dikirim. Pagination mempertahankan filter aktif.
 * - Error 403/422 tersaji apa adanya dari state slice (`role="alert"`) dan
 *   TIDAK di-sweep pindah tab / refetch (regresi a602c46).
 *
 * Conventions: pesan UI bahasa Indonesia, typed hooks, iterasi `void` promise,
 * permission gate via `can()` dengan nama persis seeder.
 */
import { useEffect, useState } from "react";
import { nextSortDirection } from "@/lib/sort-direction";
import { formatLocalYmd, formatLongDate, resolveUrlDate } from "@/lib/utils";
import type { FormEvent } from "react";
import { useNavigate, useSearchParams } from "react-router-dom";
import { ListFilter, Monitor } from "lucide-react";
import { SortableTh } from "@/components/ui/sortable-th";
import { AttentionCard } from "@/components/wfh/monitoring/attention-card";
import { AttentionDialog } from "@/components/wfh/monitoring/attention-dialog";
import { ComplianceDonut } from "@/components/wfh/monitoring/compliance-donut";
import { DateNavigation } from "@/components/wfh/monitoring/date-navigation";
import { TeamComplianceCard } from "@/components/wfh/monitoring/team-compliance-card";
import { TrendChart } from "@/components/wfh/monitoring/trend-chart";
import { Tabs } from "@animate-ui/react/primitives/base-ui/tabs";

import { Button } from "@/components/ui/button";
import {
  Card,
  CardAction,
  CardContent,
  CardDescription,
  CardHeader,
  CardTitle,
} from "@/components/ui/card";

import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu";
import { Field, FieldLabel } from "@/components/ui/field";
import { DateInput } from "@/components/ui/date-input";
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from "@/components/ui/select";
import { WfhReportRow } from "@/components/wfh/report-row";
import { Skeleton } from "@/components/ui/skeleton";
import { Pagination } from "@/components/wfh/pagination";
import { listTeams } from "@/api/wfh-team";
import { adminListWfhReports } from "@/api/wfh-monitoring";
import { getWfhSessionConfig } from "@/api/wfh";
import type {
  ListAdminReportsQuery,
  PaginationMeta,
  TeamResource,
  WfhReport,
  WfhSession,
} from "@/api/types";
import { can, canViewTeamDetail } from "@/lib/permissions";
import { useAppDispatch, useAppSelector } from "@/store/hooks";
import { selectUser } from "@/store/authSlice";
import { WFH_REPORT_STATUSES } from "@/lib/wfh-report-statuses";
import {
  fetchAdminReports,
  fetchWfhBoard,
  selectWfhMonitoringBoard,
  selectWfhMonitoringList,
  setListSort,
} from "@/store/wfhMonitoringSlice";
const PER_PAGE_OPTIONS = [10, 15, 25, 50, 100];


/** Kartu "Laporan Terbaru": state lokal terpisah dari slice list tab laporan. */
interface RecentReportsState {
  reports: WfhReport[];
  meta: PaginationMeta | null;
  status: "idle" | "loading" | "succeeded" | "failed";
}

/** Subtitle kartu Laporan Terbaru: "hari ini" bila tanggal board = hari ini. */
function recentSubtitle(date: string, total: number): string {
  const label = date === formatLocalYmd() ? "hari ini" : formatLongDate(date);
  return `${total} laporan masuk ${label}`;
}


type TabId = "board" | "reports";

export function MonitoringPage() {
  const dispatch = useAppDispatch();
  const navigate = useNavigate();
  const [searchParams, setSearchParams] = useSearchParams();

  const user = useAppSelector(selectUser);
  const board = useAppSelector(selectWfhMonitoringBoard);
  const list = useAppSelector(selectWfhMonitoringList);

  // Tab aktif: papan harian default. List fetch pertama saat tab dibuka.
  const [tab, setTab] = useState<TabId>("board");
  const [listOpened, setListOpened] = useState(false);

  // ── Papan Harian ──────────────────────────────────────────────────
  const canExportPdf = can(user, "wfh.report.export_pdf");
  // Detail tim: satu predikat bersama dengan helper kapabilitas (admin,
  // kepala bidang, kepala tim) — cermin `monitoringTeamAccess` backend yang
  // menegakkan 403 untuk aktor lain. Gate lokal hanya menyembunyikan tautan
  // yang pasti 403 (ship review #49 B5; admin sempat ikut terblokir #50 B1).
  const showTeamDetailLink = canViewTeamDetail(user);
  const [attentionOpen, setAttentionOpen] = useState(false);

  // ── Laporan Terbaru (state lokal, terpisah dari slice list tab laporan) ──
  const [recent, setRecent] = useState<RecentReportsState>({
    reports: [],
    meta: null,
    status: "idle",
  });

  /**
   * Mount: `?date=` (valid `YYYY-MM-DD`) menyemai fetch papan pertama sehingga
   * deep-link dari halaman detail tim kembali ke tanggal yang sama; query
   * invalid/absen jatuh ke hari ini. Hanya mount yang membaca URL — perubahan
   * tanggal sesudahnya mengalir lewat `changeBoardDate` (satu sumber kebenaran
   * tetap Redux, design doc 2026-12-05 §3).
   */
  useEffect(() => {
    const date = resolveUrlDate(searchParams.get("date"));
    dispatch(fetchWfhBoard({ date }));
    // Intentionally mount-only: `searchParams` yang berubah di tengah sesi
    // adalah hasil tulisan `changeBoardDate` sendiri, bukan sumber baru.
  }, [dispatch]);

  function changeBoardDate(value: string) {
    // Clearing the picker must send today's date, not an empty arg: the board
    // pending reducer MERGES args, so `{}` left the stale `board.query.date`
    // in place while the server answered for today (ship review #33 B2).
    const date = value || formatLocalYmd();
    dispatch(fetchWfhBoard({ date }));
    // `replace`: paging tanggal tidak membanjiri riwayat browser, dan back
    // link detail tim mengandalkan `?date=` ini.
    setSearchParams(
      (prev) => {
        const next = new URLSearchParams(prev);
        next.set("date", date);
        return next;
      },
      { replace: true },
    );
  }

  // Laporan Terbaru mengikuti tanggal terpilih di papan; fetch ulang saat
  // tanggal berubah. State lokal, terpisah dari slice list tab laporan.
  const boardDate = board.query.date || board.data?.date || "";
  useEffect(() => {
    if (!boardDate) return;
    let cancelled = false;
    setRecent((prev) => ({ ...prev, status: "loading" }));
    adminListWfhReports({ per_page: 10, sort: "report_date", direction: "desc", date: boardDate })
      .then(({ reports, meta }) => {
        if (!cancelled) {
          setRecent({ reports, meta, status: "succeeded" });
        }
      })
      .catch(() => {
        // Kartu tetap tampil dengan pesan ringan; error 403/422 penuh tetap
        // milik slice list tab Semua Laporan.
        if (!cancelled) {
          setRecent({ reports: [], meta: null, status: "failed" });
        }
      });
    return () => {
      cancelled = true;
    };
  }, [boardDate]);

  /** Hand-off tanggal: tab Semua Laporan dibuka dengan rentang = tanggal papan.
   *  Filter lokal (status/tim/per-page) ikut direset agar "Terapkan" dan select
   *  footer tidak menghidupkan kembali filter basi yang tak pernah dikirim
   *  (ship review minor: replace, don't merge — disiplin yang sama dengan
   *  slice; per_page menyusul status/tim agar footer select tidak berbohong,
   *  ship closeout R5). */
  function openReportsTabWithBoardDate() {
    setDateFrom(boardDate);
    setDateTo(boardDate);
    setStatus("");
    setTeamId("");
    setPerPage(null);
    setTab("reports");
    if (!listOpened) setListOpened(true);
    dispatch(
      fetchAdminReports({
        ...(boardDate ? { date_from: boardDate, date_to: boardDate } : {}),
        page: 1,
      }),
    );
  }

  /** Tab laporan dibuka polos (tanpa filter); hand-off tanggal lewat kartu. */
  function openReportsTab() {
    setTab("reports");
    if (!listOpened) {
      setListOpened(true);
      dispatch(fetchAdminReports({}));
    }
  }

  // ── Semua Laporan ─────────────────────────────────────────────────
  // Filter lokal sampai "Terapkan" (pola WfhReportsPage).
  // Dropdown filter dikontrol agar popover kalender/Select di dalamnya tidak
  // menutup dropdown saat interaksi (portal terpisah dianggap "outside").
  const [filterOpen, setFilterOpen] = useState(false);
  const [status, setStatus] = useState("");
  const [teamId, setTeamId] = useState("");
  const [dateFrom, setDateFrom] = useState("");
  const [dateTo, setDateTo] = useState("");
  const [perPage, setPerPage] = useState<number | null>(null);
  const [teams, setTeams] = useState<TeamResource[] | null>(null);


  function openBoardTab() {
    setTab("board");
  }

  useEffect(() => {
    // Dropdown tim dimuat sekali saat tab list dibuka (listTeams pinjaman).
    if (!listOpened || teams) return;
    listTeams()
      .then((rows) => setTeams(rows))
      .catch(() => setTeams([])); // dropdown tetap tampil, pilihan kosong
  }, [listOpened, teams]);

  // Sesi aktif untuk kolom Status WFH (diisi dari GET /wfh/session-config).
  const [sessions, setSessions] = useState<WfhSession[]>([]);
  useEffect(() => {
    let cancelled = false;
    getWfhSessionConfig()
      .then((c) => {
        if (!cancelled) setSessions(c.sessions);
      })
      .catch(() => {
        if (!cancelled) setSessions([]);
      });
    return () => {
      cancelled = true;
    };
  }, []);

  /** Halaman tujuan dari pagination — filter & per_page aktif dipertahankan. */
  function fetchPage(page: number) {
    dispatch(
      fetchAdminReports({
        ...(list.query.status !== undefined ? { status: list.query.status } : {}),
        ...(list.query.team_id !== undefined ? { team_id: list.query.team_id } : {}),
        ...(list.query.date_from !== undefined ? { date_from: list.query.date_from } : {}),
        ...(list.query.date_to !== undefined ? { date_to: list.query.date_to } : {}),
        ...(list.query.per_page !== undefined ? { per_page: list.query.per_page } : {}),
        ...(list.query.sort !== undefined ? { sort: list.query.sort, direction: list.query.direction } : {}),
        page,
      }),
    );
  }

  /**
   * Terapkan filter dari input lokal → selalu kembali ke halaman 1.
   * Rentang inklusif: from/to boleh diberikan sendiri-sendiri (hari tunggal
   * = from sama dengan to); keduanya kosong = semua laporan.
   */
  function applyFilter(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setPerPage(null);
    setFilterOpen(false);

    dispatch(
      fetchAdminReports({
        ...(status ? { status: status as "draft" | "pending" | "approved" | "rejected" } : {}),
        ...(teamId ? { team_id: Number(teamId) } : {}),
        ...(dateFrom ? { date_from: dateFrom } : {}),
        ...(dateTo ? { date_to: dateTo } : {}),
        ...(list.query.sort ? { sort: list.query.sort, direction: list.query.direction } : {}),
        page: 1,
      }),
    );
  }

  /** Klik header kolom: kolom baru → asc; kolom aktif → toggle arah. Selalu halaman 1. */
  function applySort(column: NonNullable<ListAdminReportsQuery["sort"]>) {
    const direction = nextSortDirection(list.query.sort, list.query.direction, column);
    dispatch(setListSort({ sort: column, direction }));
    dispatch(
      fetchAdminReports({
        ...(list.query.status !== undefined ? { status: list.query.status } : {}),
        ...(list.query.team_id !== undefined ? { team_id: list.query.team_id } : {}),
        ...(list.query.date_from !== undefined ? { date_from: list.query.date_from } : {}),
        ...(list.query.date_to !== undefined ? { date_to: list.query.date_to } : {}),
        ...(list.query.per_page !== undefined ? { per_page: list.query.per_page } : {}),
        sort: column,
        direction,
        page: 1,
      }),
    );
  }


  /** Ganti per halaman → reset ke halaman 1, filter aktif (slice query) tetap. */
  function applyPerPage(value: string) {
    const n = Number.parseInt(value, 10);
    setPerPage(Number.isFinite(n) ? n : null);
    dispatch(
      fetchAdminReports({
        ...(list.query.status !== undefined ? { status: list.query.status } : {}),
        ...(list.query.team_id !== undefined ? { team_id: list.query.team_id } : {}),
        ...(list.query.date_from !== undefined ? { date_from: list.query.date_from } : {}),
        ...(list.query.date_to !== undefined ? { date_to: list.query.date_to } : {}),
        ...(list.query.sort !== undefined ? { sort: list.query.sort, direction: list.query.direction } : {}),
        ...(Number.isFinite(n) ? { per_page: n } : {}),
        page: 1,
      }),
    );
  }


  const perPageSelect = (
    <Select value={perPage?.toString() ?? "15"} onValueChange={applyPerPage}>
      <SelectTrigger
        aria-label="Per halaman"
        size="sm"
        className="w-25 text-muted-foreground"
        data-testid="monitoring-perpage-trigger"
      >
        <SelectValue />
      </SelectTrigger>
      <SelectContent>
        {PER_PAGE_OPTIONS.map((n) => (
          <SelectItem key={n} value={String(n)}>
            {n}
          </SelectItem>
        ))}
      </SelectContent>
    </Select>
  );

  const filterMenu = (
    <DropdownMenu open={filterOpen} onOpenChange={setFilterOpen} modal={false}>
      <DropdownMenuTrigger asChild>
        <Button
          type="button"
          variant="outline"
          size="sm"
          aria-label="Filter laporan"
          data-testid="monitoring-filter-trigger"
        >
          <ListFilter aria-hidden="true" />
          Filter
        </Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent
        align="end"
        className="w-56 p-2.5"
        onInteractOutside={(event) => {
          // Kalender DateInput & opsi Select me-render portal terpisah, jadi
          // klik di sana dianggap "outside" oleh Radix — biarkan dropdown tetap
          // terbuka agar pemilihan filter tidak terputus.
          const target = event.target as HTMLElement | null;
          if (target?.closest('[data-slot="popover-content"], [data-slot="select-content"]')) {
            event.preventDefault();
          }
        }}
      >
        <form className="flex flex-col gap-3" onSubmit={applyFilter}>
          <Field orientation="vertical">
            <FieldLabel htmlFor="monitoring-filter-status">Status</FieldLabel>
            <Select
              value={status === "" ? undefined : status}
              onValueChange={(v) => setStatus(v ?? "")}
            >
              <SelectTrigger
                id="monitoring-filter-status"
                aria-label="Status"
                className="w-full"
              >
                <SelectValue placeholder="Semua status" />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="">Semua status</SelectItem>
                {WFH_REPORT_STATUSES.map((st) => (
                  <SelectItem key={st} value={st}>
                    {st}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          </Field>
          <Field orientation="vertical">
            <FieldLabel htmlFor="monitoring-filter-team">Tim</FieldLabel>
            <Select
              value={teamId === "" ? undefined : teamId}
              onValueChange={(v) => setTeamId(v ?? "")}
            >
              <SelectTrigger
                id="monitoring-filter-team"
                aria-label="Tim"
                className="w-full"
              >
                <SelectValue placeholder="Semua tim" />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="">Semua tim</SelectItem>
                {(teams ?? []).map((t) => (
                  <SelectItem key={t.id} value={String(t.id)}>
                    {t.name}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          </Field>
          <Field orientation="vertical">
            <FieldLabel htmlFor="monitoring-filter-date-from">Dari tanggal</FieldLabel>
            <DateInput
              id="monitoring-filter-date-from"
              value={dateFrom}
              onChange={setDateFrom}
            />
          </Field>
          <Field orientation="vertical">
            <FieldLabel htmlFor="monitoring-filter-date-to">Sampai tanggal</FieldLabel>
            <DateInput
              id="monitoring-filter-date-to"
              value={dateTo}
              onChange={setDateTo}
            />
          </Field>
          <Button type="submit" className="mt-1 w-full">
            Terapkan
          </Button>
        </form>
      </DropdownMenuContent>
    </DropdownMenu>
  );

  const loadingList = list.status === "loading";

  return (
    <div className="flex flex-col gap-6">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <div>
          <h1 className="text-lg font-semibold">Monitoring WFH</h1>
          <p className="text-sm text-muted-foreground">
            Papan kepatuhan harian dan daftar laporan WFH menurut cakupan Anda.
          </p>
        </div>
        <Monitor aria-hidden="true" className="size-5 text-muted-foreground" />
      </div>

      {/* Tab strip: primitif animate-ui base-ui Tabs — indikator underline
          bergeser; kontrak testid + `aria-selected` dipertahankan, section
          tetap dirender bersyarat (design doc 2026-12-05 §2). */}
      <Tabs.Root
        value={tab}
        onValueChange={(value) => {
          if (value === "board") openBoardTab();
          else openReportsTab();
        }}
      >
        <Tabs.List
          aria-label="Tampilan monitoring"
          className="relative flex gap-2 border-b border-border"
        >
          <Tabs.Tab
            value="board"
            data-testid="monitoring-tab-board"
            className="px-3 py-2 text-sm font-medium text-muted-foreground transition-colors outline-none hover:text-foreground data-[active]:text-foreground focus-visible:text-foreground"
          >
            Papan Harian
          </Tabs.Tab>
          <Tabs.Tab
            value="reports"
            data-testid="monitoring-tab-reports"
            className="px-3 py-2 text-sm font-medium text-muted-foreground transition-colors outline-none hover:text-foreground data-[active]:text-foreground focus-visible:text-foreground"
          >
            Semua Laporan
          </Tabs.Tab>
          <Tabs.Indicator
            className="absolute bottom-0 h-0.5 bg-primary transition-[left,width] duration-200 ease-out motion-reduce:transition-none"
            style={{ left: "var(--active-tab-left)", width: "var(--active-tab-width)" }}
          />
        </Tabs.List>
      </Tabs.Root>

      {tab === "board" && (
        <section aria-label="Papan Harian" className="flex flex-col gap-4">
          {board.error && (
            <p
              className="rounded-lg border border-destructive/40 bg-destructive/10 px-3 py-2 text-sm text-destructive"
              role="alert"
              data-testid="monitoring-board-error"
            >
              {board.error}
            </p>
          )}

          {board.status === "loading" && !board.data ? (
            <div className="space-y-2" data-testid="monitoring-board-loading">
              <Skeleton className="h-24 w-full" />
              <Skeleton className="h-24 w-full" />
            </div>
          ) : board.status === "succeeded" && board.data ? (
            <>
              <DateNavigation
                date={boardDate}
                notSubmitted={board.data.stats.non_compliant}
                onChange={changeBoardDate}
              />

              <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
                <TrendChart days={board.data.trend} delta={board.data.trend_delta} />
                <ComplianceDonut
                  compliant={board.data.stats.compliant}
                  nonCompliant={board.data.stats.non_compliant}
                />
                <AttentionCard
                  users={board.data.no_report}
                  total={board.data.attention_total}
                  onOpenDetail={() => setAttentionOpen(true)}
                />
              </div>

              <section aria-label="Kepatuhan per Tim" className="flex flex-col gap-3">
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <h2 className="text-base font-semibold">Kepatuhan per Tim</h2>
                  <div className="flex items-center gap-4 text-sm text-muted-foreground">
                    <span className="flex items-center gap-1.5">
                      <span aria-hidden className="size-2.5 rounded-full" style={{ backgroundColor: "var(--chart-1)" }} />
                      Sudah lapor
                    </span>
                    <span className="flex items-center gap-1.5">
                      <span aria-hidden className="size-2.5 rounded-full" style={{ backgroundColor: "var(--chart-2)" }} />
                      Belum lapor
                    </span>
                  </div>
                </div>
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3">
                  {board.data.teams.map((team) => (
                    <TeamComplianceCard
                      key={team.id}
                      team={team}
                      date={boardDate}
                      canExportPdf={canExportPdf}
                      canViewDetail={showTeamDetailLink}
                    />
                  ))}
                </div>
              </section>

              <Card data-testid="monitoring-recent-reports">
                <CardHeader className="flex flex-row items-center justify-between gap-2">
                  <div>
                    <CardTitle>Laporan Terbaru</CardTitle>
                    <CardDescription>
                      {recentSubtitle(board.data.date, recent.meta?.total ?? 0)}
                    </CardDescription>
                  </div>
                  <Button variant="outline" size="sm" onClick={openReportsTabWithBoardDate}>
                    Lihat semua
                  </Button>
                </CardHeader>
                <CardContent>
                  {recent.status === "failed" ? (
                    <p className="text-sm text-muted-foreground">Laporan terbaru tidak dapat dimuat.</p>
                  ) : recent.status === "succeeded" && recent.reports.length > 0 ? (
                    <div className="overflow-x-auto">
                      <table className="w-full text-sm">
                        <thead>
                          <tr className="border-b border-border text-left text-muted-foreground">
                            <th className="py-2 pr-4 font-medium">Tanggal</th>
                            <th className="py-2 pr-4 font-medium">Status</th>
                            <th className="py-2 font-medium">Status WFH</th>
                            <th className="py-2 text-right font-medium">Kegiatan</th>
                          </tr>
                        </thead>
                        <tbody>
                          {recent.reports.slice(0, 10).map((r) => (
                            <WfhReportRow
                              key={r.id}
                              report={r}
                              sessions={sessions}
                              onOpen={(reportId) =>
                                navigate(`/wfh/${reportId}`, { state: { from: "/monitoring" } })
                              }
                            />
                          ))}
                        </tbody>
                      </table>
                    </div>
                  ) : (
                    <p className="py-4 text-center text-sm text-muted-foreground">
                      Belum ada laporan untuk tanggal ini.
                    </p>
                  )}
                </CardContent>
              </Card>

              <AttentionDialog
                open={attentionOpen}
                onOpenChange={setAttentionOpen}
                users={board.data.no_report}
                date={boardDate}
              />
            </>
          ) : (
            <p className="text-sm text-muted-foreground">Memuat papan…</p>
          )}
        </section>
      )}

      {tab === "reports" && (
        <section aria-label="Semua Laporan" className="flex flex-col gap-4">
          {list.error && (
            <p
              className="rounded-lg border border-destructive/40 bg-destructive/10 px-3 py-2 text-sm text-destructive"
              role="alert"
              data-testid="monitoring-list-error"
            >
              {list.error}
            </p>
          )}

          <Card>
            <CardHeader>
              <CardTitle>Daftar Laporan WFH</CardTitle>
              <CardDescription>Total {list.meta?.total ?? 0} laporan</CardDescription>
              <CardAction>{filterMenu}</CardAction>
            </CardHeader>
            <CardContent>
              {loadingList && list.items.length === 0 ? (
                <div className="space-y-2" data-testid="monitoring-list-loading">
                  <Skeleton className="h-8 w-full" />
                  <Skeleton className="h-8 w-full" />
                  <Skeleton className="h-8 w-full" />
                </div>
              ) : list.items.length === 0 && list.status !== "failed" ? (
                <div className="py-10 text-center text-sm text-muted-foreground">
                  <p>Belum ada laporan WFH untuk filter ini.</p>
                </div>
              ) : (
                <>
                  <div className="overflow-x-auto">
                    <table className="w-full text-sm">
                      <thead>
                        <tr className="border-b border-border text-left text-muted-foreground">
                          <SortableTh
                            label="Tanggal"
                            column="report_date"
                            sort={list.query.sort}
                            direction={list.query.direction}
                            onSort={applySort}
                            className="py-2 pr-4 font-medium"
                          />
                          <SortableTh
                            label="Status"
                            column="status"
                            sort={list.query.sort}
                            direction={list.query.direction}
                            onSort={applySort}
                            className="py-2 pr-4 font-medium"
                          />
                          <th className="py-2 pr-4 font-medium">Status WFH</th>
                          <th className="py-2 text-right font-medium">Kegiatan</th>
                        </tr>
                      </thead>
                      <tbody>
                        {list.items.map((r) => (
                          <WfhReportRow
                            key={r.id}
                            report={r}
                            sessions={sessions}
                            onOpen={(reportId) =>
                              navigate(`/wfh/${reportId}`, { state: { from: "/monitoring" } })
                            }
                          />
                        ))}
                      </tbody>
                    </table>
                  </div>
                  <div className="mt-4">
                    <Pagination
                      meta={list.meta}
                      onPageChange={fetchPage}
                      rightSlot={perPageSelect}
                    />
                  </div>
                </>
              )}
            </CardContent>
          </Card>
        </section>
      )}
    </div>
  );
}
