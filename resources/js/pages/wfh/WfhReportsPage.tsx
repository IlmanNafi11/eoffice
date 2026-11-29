/**
 * WfhReportsPage — daftar laporan WFH personal (frontend-phase2, Phase 3).
 *
 * Alur (plan Task "WfhReportsPage"):
 * - mount → `fetchWfhReports` dengan query bersih (halaman 1);
 * - filter rentang date_from/date_to (YYYY-MM-DD) bersifat lokal sampai
 *   "Terapkan" ditekan, lalu fetch ulang (kontrak openapi v6.8.0; UI tak
 *   pernah mengirim `date`/`month`);
 * - per halaman (`per_page`, clamp backend 1..100) → fetch ulang dari halaman 1,
 *   nilai default (15) TIDAK dikirim supaya query tetap ramping;
 * - pagination primitive (`components/wfh/pagination`) → fetch halaman tujuan
 *   dengan filter + per_page aktif supaya kombinasi query tidak berubah;
 * - klik baris → `/wfh/{reportId}`; list kosong → pesan bahasa Indonesia;
 * - status fetch gagal → pesan `list.error` dari slice.
 *
 * Konvensi Phase 1: pesan UI Indonesia, typed hooks, komponen `.tsx`.
 * Task UX-fixes Task 2: tombol "Buat Laporan" (gate `wfh.report.create`)
 * → dialog DateInput default hari ini → `createWfhReport({report_date})`
 * → navigate `/wfh/{id}` (get-or-create 200/201 sama-sama navigate).
 *
 * UX rework (permintaan L): form filter dipindah dari card terpisah menjadi
 * dropdown tunggal di kanan atas header tabel ("Daftar Laporan") — tampilan
 * lebih clean; kontrol "Per halaman" pindah ke footer tabel (slot `rightSlot`
 * `Pagination`); kolom "Status WFH" menambah ringkasan absensi per sesi
 * (`GET /wfh/session-config` → fallback `["pagi","siang","sore"]`); ikon
 * dekoratif ganda pada header halaman dihapus.
 *
 * Modul `wfh-report-actions`: kolom "Aksi" per baris (opt-in `WfhReportRow`
 * `actions`) — Detail, Edit/Hapus draft, Unduh PDF pending/approved — gate
 * permission `wfh.report.*` + status; klik baris tetap navigasi ke detail.
 */

import { useEffect, useState } from "react";
import { nextSortDirection } from "@/lib/sort-direction";
import type { FormEvent } from "react";
import { useNavigate } from "react-router-dom";
import { ListFilter, Plus } from "lucide-react";
import { SortableTh } from "@/components/ui/sortable-th";
import { toast } from "sonner";
import { toUiError } from "@/lib/ui-errors";

import { Button } from "@/components/ui/button";
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from "@/components/ui/dialog";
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
import { DateInput, toDateString } from "@/components/ui/date-input";
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from "@/components/ui/select";
import { Skeleton } from "@/components/ui/skeleton";
import { Pagination } from "@/components/wfh/pagination";
import { downloadBlob } from "@/components/wfh/pdf-download";
import { WfhReportRow, type WfhReportRowActions } from "@/components/wfh/report-row";
import {
  deleteWfhReport,
  fetchWfhReports,
  selectWfhList,
  selectWfhListItems,
  selectWfhListMeta,
  setListSort,
} from "@/store/wfhSlice";
import { useAppDispatch, useAppSelector } from "@/store/hooks";
import { can } from "@/lib/permissions";
import { selectUser } from "@/store/authSlice";
import { createWfhReport, exportWfhReportPdf, getWfhSessionConfig } from "@/api/wfh";
import type { ListWfhReportsQuery, WfhReport, WfhSession } from "@/api/types";

/** Fallback sesi bila `GET /wfh/session-config` gagal (default 3 sesi). */
const DEFAULT_SESSIONS: WfhSession[] = ["pagi", "siang", "sore"];

const PER_PAGE_OPTIONS = [10, 15, 25, 50, 100];

export function WfhReportsPage() {
  const dispatch = useAppDispatch();
  const navigate = useNavigate();
  const user = useAppSelector(selectUser);

  const { status, error, query } = useAppSelector(selectWfhList);
  const items = useAppSelector(selectWfhListItems);
  const meta = useAppSelector(selectWfhListMeta);

  const canCreate = can(user, "wfh.report.create");
  // Gate kolom Aksi (spec wfh-report-actions): permission + status; aksi tak
  // diizinkan disembunyikan, bukan disabled. Tanpa semua permission → kolom
  // tidak dirender sama sekali.
  const canUpdateReport = can(user, "wfh.report.update");
  const canDeleteReport = can(user, "wfh.report.delete");
  const canExportPdf = can(user, "wfh.report.export_pdf");
  const hasActionsColumn = canUpdateReport || canDeleteReport || canExportPdf;

  // Filter lokal: baru dikirim ke backend saat "Terapkan" (menghindari fetch
  // per karakter). `perPage` null = pakai default backend (tidak dikirim).
  const [dateFrom, setDateFrom] = useState("");
  const [dateTo, setDateTo] = useState("");
  const [perPage, setPerPage] = useState<number | null>(null);

  // Dropdown filter: open state dikontrol agar popover DateInput di dalamnya
  // tidak menutup dropdown saat interaksi (toggle ganda di latar Radix).
  const [filterOpen, setFilterOpen] = useState(false);

  // Sesi aktif dari konfigurasi WFH (fallback default 3 sesi).
  const [sessions, setSessions] = useState<WfhSession[]>([]);

  // Dialog create: DateInput bersifat lokal (get-or-create 200/201 di sisi
  // server; respons apa pun di-navigate ke detail).
  const [createOpen, setCreateOpen] = useState(false);
  const [createDate, setCreateDate] = useState(() => toDateString(new Date()));
  const [creating, setCreating] = useState(false);
  const [createError, setCreateError] = useState<string | null>(null);

  // Dialog hapus draft dari kolom Aksi (deleteWfhReport; slice menghapus
  // baris list pada fulfilled). Error ditampilkan di dalam dialog.
  const [deleteTarget, setDeleteTarget] = useState<WfhReport | null>(null);
  const [deleting, setDeleting] = useState(false);
  const [deleteError, setDeleteError] = useState<string | null>(null);

  useEffect(() => {
    dispatch(fetchWfhReports({}));
  }, [dispatch]);

  useEffect(() => {
    let cancelled = false;
    getWfhSessionConfig()
      .then((c) => {
        if (!cancelled) setSessions(c.sessions);
      })
      .catch(() => {
        if (!cancelled) setSessions(DEFAULT_SESSIONS);
      });
    return () => {
      cancelled = true;
    };
  }, []);

  const loading = status === "loading";

  /** Halaman tujuan dari pagination — filter & per_page aktif dipertahankan. */
  function fetchPage(page: number) {
    dispatch(
      fetchWfhReports({
        ...(query.date_from ? { date_from: query.date_from } : {}),
        ...(query.date_to ? { date_to: query.date_to } : {}),
        ...(perPage != null ? { per_page: perPage } : {}),
        ...(query.sort ? { sort: query.sort, direction: query.direction } : {}),
        page,
      }),
    );
  }

  /** Terapkan filter dari input lokal → selalu kembali ke halaman 1, reset per_page. */
  function applyFilter(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setPerPage(null);
    dispatch(
      fetchWfhReports({
        ...(dateFrom ? { date_from: dateFrom } : {}),
        ...(dateTo ? { date_to: dateTo } : {}),
        ...(query.sort ? { sort: query.sort, direction: query.direction } : {}),
        page: 1,
      }),
    );
    setFilterOpen(false);
  }

  /** Klik header kolom: kolom baru → asc; kolom aktif → toggle arah. Selalu halaman 1. */
  function applySort(column: NonNullable<ListWfhReportsQuery["sort"]>) {
    const direction = nextSortDirection(query.sort, query.direction, column);
    dispatch(setListSort({ sort: column, direction }));
    dispatch(
      fetchWfhReports({
        ...(query.date_from ? { date_from: query.date_from } : {}),
        ...(query.date_to ? { date_to: query.date_to } : {}),
        ...(perPage != null ? { per_page: perPage } : {}),
        sort: column,
        direction,
        page: 1,
      }),
    );
  }

  /** Ganti per halaman → reset ke halaman 1, filter rentang tetap. */
  function applyPerPage(value: string) {
    const n = Number.parseInt(value, 10);
    setPerPage(Number.isFinite(n) ? n : null);
    dispatch(
      fetchWfhReports({
        ...(query.date_from ? { date_from: query.date_from } : {}),
        ...(query.date_to ? { date_to: query.date_to } : {}),
        ...(Number.isFinite(n) ? { per_page: n } : {}),
        ...(query.sort ? { sort: query.sort, direction: query.direction } : {}),
        page: 1,
      }),
    );
  }

  /** Buka dialog → reset tanggal ke hari ini + bersihkan error. */
  function openCreate() {
    setCreateDate(toDateString(new Date()));
    setCreateError(null);
    setCreateOpen(true);
  }

  /** Create → navigate ke detail (200 get-or-create & 201 sama-sama). */
  async function submitCreate() {
    if (creating || !createDate) return;
    setCreating(true);
    setCreateError(null);
    try {
      const created = await createWfhReport({ report_date: createDate });
      toast.success(created.message);
      setCreateOpen(false);
      navigate(`/wfh/${created.id}`);
    } catch (err) {
      // Banner inline di dalam dialog tetap dirender; toast menambah
      // notifikasi sesaat melalui seam abstraksi error (T7b).
      setCreateError(toUiError(err).message);
      toast.error(toUiError(err).message);
    } finally {
      setCreating(false);
    }
  }

  /** Hapus draft dari kolom Aksi; sukses → slice membuang baris dari list. */
  async function submitDelete() {
    if (deleting || !deleteTarget) return;
    setDeleting(true);
    setDeleteError(null);
    try {
      await dispatch(deleteWfhReport(deleteTarget.id)).unwrap();
      setDeleteTarget(null);
    } catch (err) {
      // `unwrap()` melempar payload slice (string `messageOf`); non-string
      // tetap lewat seam `toUiError`. Dialog tetap terbuka, banner dirender.
      setDeleteError(typeof err === "string" && err !== "" ? err : toUiError(err).message);
    } finally {
      setDeleting(false);
    }
  }

  /** Menu Aksi per baris — item ter-gate status + permission (bukan role). */
  function rowActions(): WfhReportRowActions {
    return {
      canEdit: canUpdateReport,
      canDelete: canDeleteReport,
      canDownloadPdf: canExportPdf,
      onEdit: (r) => navigate(`/wfh/${r.id}`),
      onDelete: (r) => {
        setDeleteError(null);
        setDeleteTarget(r);
      },
      onDownload: (r) => {
        void exportWfhReportPdf(r.id)
          .then((blob) => downloadBlob(blob, `WFH-${r.id}-${r.report_date}.pdf`))
          .catch((e) => toast.error(toUiError(e).message));
      },
    };
  }

  const perPageSelect = (
    <Select
      value={perPage?.toString() ?? "15"}
      onValueChange={applyPerPage}
    >
      <SelectTrigger
        aria-label="Per halaman"
        size="sm"
        className="w-25 text-muted-foreground"
        data-testid="wfh-perpage-trigger"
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
          data-testid="wfh-filter-trigger"
        >
          <ListFilter aria-hidden="true" />
          Filter
        </Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent
        align="end"
        className="w-56 p-2.5"
        onInteractOutside={(event) => {
          // DateInput me-render kalendernya di portal terpisah (`data-slot="popover-content"`),
          // jadi klik tanggal akan dianggap "outside" oleh Radix dan menutup dropdown.
          // Abaikan interaksi di dalam popover kalender agar dropdown tetap terbuka.
          const target = event.target as HTMLElement | null;
          if (target?.closest('[data-slot="popover-content"]')) {
            event.preventDefault();
          }
        }}
      >
        <form
          className="flex flex-col gap-3"
          onSubmit={(e) => {
            applyFilter(e);
          }}
        >
          <Field orientation="vertical">
            <FieldLabel htmlFor="wfh-filter-date-from">Dari tanggal</FieldLabel>
            <DateInput
              id="wfh-filter-date-from"
              value={dateFrom}
              onChange={setDateFrom}
            />
          </Field>
          <Field orientation="vertical">
            <FieldLabel htmlFor="wfh-filter-date-to">Sampai tanggal</FieldLabel>
            <DateInput
              id="wfh-filter-date-to"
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

  return (
    <div className="flex flex-col gap-6">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <div>
          <h1 className="text-lg font-semibold">Laporan WFH</h1>
          <p className="text-sm text-muted-foreground">
            Daftar laporan kerja dari rumah Anda.
          </p>
        </div>
        {canCreate ? (
          <Button type="button" onClick={openCreate}>
            <Plus aria-hidden="true" className="size-4" />
            Buat Laporan
          </Button>
        ) : null}
      </div>

      <Card>
        <CardHeader>
          <CardTitle>Daftar Laporan</CardTitle>
          <CardDescription>Total {meta?.total ?? 0} laporan</CardDescription>
          <CardAction>{filterMenu}</CardAction>
        </CardHeader>
        <CardContent>
          {loading && items.length === 0 ? (
            <div className="space-y-2" data-testid="wfh-list-loading">
              <Skeleton className="h-8 w-full" />
              <Skeleton className="h-8 w-full" />
              <Skeleton className="h-8 w-full" />
            </div>
          ) : error ? (
            <p className="text-sm text-destructive" role="alert">
              {error}
            </p>
          ) : items.length === 0 ? (
            <div className="py-10 text-center text-sm text-muted-foreground">
              <p>Belum ada laporan untuk filter ini.</p>
              <p className="mt-1">Buat laporan baru untuk tanggal kerja Anda.</p>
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
                        sort={query.sort}
                        direction={query.direction}
                        onSort={applySort}
                        className="py-2 pr-4 font-medium"
                      />
                      <SortableTh
                        label="Status"
                        column="status"
                        sort={query.sort}
                        direction={query.direction}
                        onSort={applySort}
                        className="py-2 pr-4 font-medium"
                      />
                      <th className="py-2 pr-4 font-medium">Status WFH</th>
                      <th className="py-2 text-right font-medium">Kegiatan</th>
                      {hasActionsColumn ? (
                        <th className="py-2 pl-2 text-right font-medium">Aksi</th>
                      ) : null}
                    </tr>
                  </thead>
                  <tbody>
                    {items.map((r) => (
                      <WfhReportRow
                        key={r.id}
                        report={r}
                        sessions={sessions}
                        onOpen={(reportId) => navigate(`/wfh/${reportId}`)}
                        actions={hasActionsColumn ? rowActions() : undefined}
                      />
                    ))}
                  </tbody>
                </table>
              </div>
              <div className="mt-4">
                <Pagination meta={meta} onPageChange={fetchPage} rightSlot={perPageSelect} />
              </div>
            </>
          )}
        </CardContent>
      </Card>

      <Dialog open={createOpen} onOpenChange={setCreateOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Buat Laporan</DialogTitle>
            <DialogDescription>
              Pilih tanggal kerja. Bila laporan untuk tanggal itu sudah ada,
              Anda akan diarahkan ke laporan tersebut.
            </DialogDescription>
          </DialogHeader>
          <Field orientation="vertical">
            <FieldLabel htmlFor="wfh-create-date">Tanggal</FieldLabel>
            <DateInput
              id="wfh-create-date"
              value={createDate}
              onChange={setCreateDate}
            />
          </Field>
          {createError && (
            <p
              className="rounded-lg border border-destructive/40 bg-destructive/10 px-3 py-2 text-sm text-destructive"
              role="alert"
              data-testid="wfh-create-error"
            >
              {createError}
            </p>
          )}
          <DialogFooter>
            <Button
              type="button"
              variant="outline"
              disabled={creating}
              onClick={() => setCreateOpen(false)}
            >
              Batal
            </Button>
            <Button
              type="button"
              pending={creating}
              disabled={createDate === ""}
              onClick={() => void submitCreate()}
            >
              Buat
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      <Dialog
        open={deleteTarget !== null}
        onOpenChange={(open) => {
          if (!open) setDeleteTarget(null);
        }}
      >
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Hapus laporan</DialogTitle>
            <DialogDescription>
              Laporan tanggal "{deleteTarget?.report_date ?? ""}" akan dihapus
              permanen, termasuk kegiatan dan absensinya.
            </DialogDescription>
          </DialogHeader>
          {deleteError ? (
            <p className="text-sm text-destructive" role="alert">
              {deleteError}
            </p>
          ) : null}
          <DialogFooter>
            <Button
              type="button"
              variant="outline"
              disabled={deleting}
              onClick={() => setDeleteTarget(null)}
            >
              Batal
            </Button>
            <Button
              type="button"
              variant="destructive"
              pending={deleting}
              onClick={() => void submitDelete()}
            >
              Hapus
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  );
}
