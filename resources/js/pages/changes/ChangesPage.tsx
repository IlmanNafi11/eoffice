/**
 * ChangesPage — daftar paket perubahan (modul change-package, Phase 3 Task 4).
 *
 * Alur (plan Task 4 + spec):
 * - mount → `fetchPackages` dengan query bersih (halaman 1, default per_page
 *   backend 15 TIDAK dikirim supaya query tetap ramping);
 * - filter status bersifat lokal sampai "Terapkan" ditekan → fetch ulang dari
 *   halaman 1 (pola `WfhReportsPage`); kosong → reset tanpa `status`;
 * - pagination primitive (`components/wfh/pagination`) → fetch halaman tujuan
 *   dengan filter aktif dipertahankan (slice menyimpan query terakhir);
 * - tombol "Buat Paket" digate `can(user, "change.initiation.create")` +
 *   `user.team.field` terisi (Resolved #2 — admin tanpa tim tak melihat);
 *   klik → `/changes/new`;
 * - klik baris → `/changes/{packageId}` (id = `initiation.id`);
 * - badge status via `WfhStatusBadge` (union `draft|pending|approved|rejected`
 *   identik — satu sumber label Indonesia);
 * - list kosong → pesan bahasa Indonesia; fetch gagal → pesan `list.error`.
 *
 * Konvensi modul: pesan UI Indonesia, typed hooks, gate UI = permission
 * persis seeder + kondisi data — bukan nama role.
 */
import { useEffect, useState } from "react";
import { nextSortDirection } from "@/lib/sort-direction";
import type { FormEvent } from "react";
import { useNavigate } from "react-router-dom";
import { Check, EllipsisVertical, Eye, FileDown, GitBranch, ListFilter, X } from "lucide-react";
import { toast } from "sonner";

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
  DropdownMenuItem,
  DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu";
import { Field, FieldLabel } from "@/components/ui/field";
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
import { WfhStatusBadge } from "@/components/wfh/status-badge";
import {
  decidePackageThunk,
  fetchPackages,
  selectChangePackageList,
  selectChangePackageListItems,
  selectChangePackageListMeta,
} from "@/store/changePackageSlice";
import { useAppDispatch, useAppSelector } from "@/store/hooks";
import { SortableTh } from "@/components/ui/sortable-th";
import { can } from "@/lib/permissions";
import { exportImplementationPdf, exportInitiationPdf } from "@/api/change-package";
import { selectUser } from "@/store/authSlice";
import { toUiError } from "@/lib/ui-errors";
import type { ChangePackage, ChangePackageStatus, ListPackagesQuery } from "@/api/types";

export function ChangesPage() {
  const dispatch = useAppDispatch();
  const navigate = useNavigate();

  const user = useAppSelector(selectUser);
  const { statusFilter, perPage, status, error, sort, direction } =
    useAppSelector(selectChangePackageList);
  const items = useAppSelector(selectChangePackageListItems);
  const meta = useAppSelector(selectChangePackageListMeta);

  // Filter status lokal: baru dikirim ke backend saat "Terapkan". Select
  // What-initialized dari slice supaya mount ulang menunjukkan filter aktif.
  const [statusSelect, setStatusSelect] = useState<ChangePackageStatus | "">("");
  // `perPage` null = pakai default backend 15 (tidak dikirim).
  const [perPageValue, setPerPageValue] = useState<number | null>(null);
  // Status filter di-dropdown header tabel (buka/tutup controlled).
  const [filterOpen, setFilterOpen] = useState(false);

  useEffect(() => {
    dispatch(fetchPackages({}));
  }, [dispatch]);

  const loading = status === "loading";

  /** Halaman tujuan dari pagination — filter, per_page, dan sort aktif dipertahankan. */
  function fetchPage(target: number) {
    dispatch(
      fetchPackages({
        ...(statusFilter ? { status: statusFilter } : {}),
        ...(perPage !== null ? { per_page: perPage } : {}),
        ...(sort !== null && direction !== null ? { sort, direction } : {}),
        page: target,
      }),
    );
  }

  /** Ganti kolom/arah sort dari header tabel → kembali ke halaman 1. */
  function applySort(column: NonNullable<ListPackagesQuery["sort"]>) {
    const nextDirection = nextSortDirection(sort, direction, column);
    dispatch(
      fetchPackages({
        ...(statusFilter ? { status: statusFilter } : {}),
        ...(perPage !== null ? { per_page: perPage } : {}),
        sort: column,
        direction: nextDirection,
        page: 1,
      }),
    );
  }

  /** Terapkan filter lokal → selalu kembali ke halaman 1, reset per_page. */
  function applyFilter(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setFilterOpen(false);
    dispatch(
      fetchPackages({
        ...(statusSelect ? { status: statusSelect } : {}),
        ...(sort !== null && direction !== null ? { sort, direction } : {}),
        page: 1,
      }),
    );
  }

  /** Ganti per halaman → reset ke halaman 1, filter status tetap. */
  function applyPerPage(value: string) {
    const n = Number.parseInt(value, 10);
    const next = Number.isFinite(n) ? n : null;
    setPerPageValue(next);
    setStatusSelect(statusFilter ?? "");
    dispatch(
      fetchPackages({
        ...(statusFilter ? { status: statusFilter } : {}),
        ...(next !== null ? { per_page: next } : {}),
        ...(sort !== null && direction !== null ? { sort, direction } : {}),
        page: 1,
      }),
    );
  }

  // Resolved #2: gate create = permission + tim/bidang terisi (sumber field_id
  // pada form). Tanpa itu tombol disembunyikan — admin punya jalur view/decide.
  const canCreate = can(user, "change.initiation.create") && Boolean(user?.team?.field);

  /** Gate aksi baris — kontrak sama dengan halaman detail (ownership × status × permission). */
  function rowActions(pkg: ChangePackage) {
    const isOwner = pkg.initiation.initiator_id === user?.id;
    const isPending = pkg.initiation.status === "pending";
    return {
      canApprove: isPending && !isOwner && can(user, "change.initiation.approve"),
      canReject: isPending && !isOwner && can(user, "change.initiation.reject"),
      canInitiationPdf:
        pkg.initiation.status === "approved" && can(user, "change.initiation.export_pdf"),
      canImplementationPdf:
        pkg.implementation?.status === "completed" && can(user, "change.implementation.export_pdf"),
    };
  }

  function decide(packageId: number, approve: boolean) {
    void dispatch(decidePackageThunk({ packageId, approve }))
      .unwrap()
      .then((res) => toast.success(res.message ?? ""))
      .catch((err: unknown) => {
        toast.error(typeof err === "string" && err ? err : toUiError(err).message);
      });
  }

  function downloadInitiationPdf(packageId: number) {
    void exportInitiationPdf(packageId)
      .then((blob) => downloadBlob(blob, `Initiation-${packageId}.pdf`))
      .catch((e) => toast.error(toUiError(e).message));
  }

  function downloadImplementationPdf(packageId: number) {
    void exportImplementationPdf(packageId)
      .then((blob) => downloadBlob(blob, `Implementation-${packageId}.pdf`))
      .catch((e) => toast.error(toUiError(e).message));
  }

  const perPageSelect = (
    <Select
      value={perPageValue?.toString() ?? "15"}
      onValueChange={applyPerPage}
    >
      <SelectTrigger
        aria-label="Per halaman"
        size="sm"
        className="w-25 text-muted-foreground"
        data-testid="changes-perpage-trigger"
      >
        <SelectValue />
      </SelectTrigger>
      <SelectContent>
        {[10, 15, 25, 50, 100].map((n) => (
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
          aria-label="Filter paket"
          data-testid="changes-filter-trigger"
        >
          <ListFilter aria-hidden="true" />
          Filter
        </Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent
        align="end"
        className="w-56 p-2.5"
        onInteractOutside={(event) => {
          // Select me-render opsinya di portal terpisah
          // (`data-slot="select-content"`) — abaikan interaksi di dalamnya
          // agar dropdown tidak tertutup saat memilih status.
          const target = event.target as HTMLElement | null;
          if (target?.closest('[data-slot="select-content"]')) {
            event.preventDefault();
          }
        }}
      >
        <form className="flex flex-col gap-3" onSubmit={applyFilter}>
          <Field orientation="vertical">
            <FieldLabel htmlFor="changes-filter-status">Status</FieldLabel>
            <Select
              value={statusSelect === "" ? undefined : statusSelect}
              onValueChange={(v) =>
                setStatusSelect((v ?? "") as ChangePackageStatus | "")
              }
            >
              <SelectTrigger
                id="changes-filter-status"
                aria-label="Status"
                className="w-full"
              >
                <SelectValue placeholder="Semua status" />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="">Semua status</SelectItem>
                <SelectItem value="draft">Draf</SelectItem>
                <SelectItem value="pending">Menunggu persetujuan</SelectItem>
                <SelectItem value="approved">Disetujui</SelectItem>
                <SelectItem value="rejected">Ditolak</SelectItem>
              </SelectContent>
            </Select>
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
          <h1 className="text-lg font-semibold">Paket Perubahan</h1>
          <p className="text-sm text-muted-foreground">
            Daftar paket perubahan beserta status persetujuannya.
          </p>
        </div>
        {canCreate && (
          <Button type="button" onClick={() => navigate("/changes/new")}>
            <GitBranch aria-hidden="true" className="size-4" />
            Buat Paket
          </Button>
        )}
      </div>

      <Card>
        <CardHeader>
          <CardTitle>Daftar Paket</CardTitle>
          <CardDescription>Total {meta?.total ?? 0} paket perubahan</CardDescription>
          <CardAction>{filterMenu}</CardAction>
        </CardHeader>
        <CardContent>
          {loading && items.length === 0 ? (
            <div className="space-y-2" data-testid="changes-list-loading">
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
              <p>Belum ada paket perubahan untuk filter ini.</p>
              {canCreate && <p className="mt-1">Buat paket baru untuk memulai pengajuan.</p>}
            </div>
          ) : (
            <>
              <div className="overflow-x-auto">
                <table className="w-full text-sm">
                  <thead>
                    <tr className="border-b border-border text-left text-muted-foreground">
                      <th className="py-2 pr-4 font-medium">No. Dokumen</th>
                      <th className="py-2 pr-4 font-medium">Deskripsi</th>
                      <th className="py-2 pr-4 font-medium">Inisiator</th>
                      <th className="py-2 pr-4 font-medium">Bidang</th>
                      <SortableTh
                        label="Status"
                        column="status"
                        sort={sort ?? undefined}
                        direction={direction ?? undefined}
                        onSort={applySort}
                        className="py-2 font-medium"
                      />
                      <th className="py-2 text-right font-medium">Aksi</th>
                    </tr>
                  </thead>
                  <tbody>
                    {items.map((p) => (
                      <tr
                        key={p.initiation.id}
                        data-testid={`change-package-row-${p.initiation.id}`}
                        className="cursor-pointer border-b border-border/60 hover:bg-muted/40"
                        onClick={() => navigate(`/changes/${p.initiation.id}`)}
                      >
                        <td className="py-2 pr-4 font-medium">{p.initiation.doc_number}</td>
                        <td className="py-2 pr-4">{p.initiation.description}</td>
                        <td className="py-2 pr-4">{p.initiation.initiator?.name ?? "-"}</td>
                        <td className="py-2 pr-4">{p.initiation.field?.name ?? "-"}</td>
                        <td className="py-2">
                          <WfhStatusBadge status={p.initiation.status} />
                        </td>
                        <td
                          className="py-2 text-right"
                          onClick={(event) => event.stopPropagation()}
                        >
                          <DropdownMenu modal={false}>
                            <DropdownMenuTrigger asChild>
                              <Button
                                type="button"
                                variant="ghost"
                                size="icon-sm"
                                aria-label={`Aksi ${p.initiation.doc_number}`}
                                data-testid={`change-actions-${p.initiation.id}`}
                              >
                                <EllipsisVertical aria-hidden="true" className="size-4" />
                              </Button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="end" className="min-w-44">
                              <DropdownMenuItem onSelect={() => navigate(`/changes/${p.initiation.id}`)}>
                                <Eye aria-hidden="true" />
                                Detail
                              </DropdownMenuItem>
                              {rowActions(p).canApprove ? (
                                <DropdownMenuItem onSelect={() => decide(p.initiation.id, true)}>
                                  <Check aria-hidden="true" />
                                  Setujui
                                </DropdownMenuItem>
                              ) : null}
                              {rowActions(p).canReject ? (
                                <DropdownMenuItem
                                  variant="destructive"
                                  onSelect={() => decide(p.initiation.id, false)}
                                >
                                  <X aria-hidden="true" />
                                  Tolak
                                </DropdownMenuItem>
                              ) : null}
                              {rowActions(p).canInitiationPdf ? (
                                <DropdownMenuItem
                                  onSelect={() => downloadInitiationPdf(p.initiation.id)}
                                >
                                  <FileDown aria-hidden="true" />
                                  Unduh PDF Inisiasi
                                </DropdownMenuItem>
                              ) : null}
                              {rowActions(p).canImplementationPdf ? (
                                <DropdownMenuItem
                                  onSelect={() => downloadImplementationPdf(p.initiation.id)}
                                >
                                  <FileDown aria-hidden="true" />
                                  Unduh PDF Implementasi
                                </DropdownMenuItem>
                              ) : null}
                            </DropdownMenuContent>
                          </DropdownMenu>
                        </td>
                      </tr>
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
    </div>
  );
}
