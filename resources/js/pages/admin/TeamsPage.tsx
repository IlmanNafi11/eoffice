/**
 * TeamsPage — Halaman Tim (modul organization-management, plan Task 10).
 *
 * Kontrak (SPEC.md §6 + plan Task 10):
 * - mount → `listOrganizationTeams` + `listAssignableUsers` (picker ketua,
 *   termasuk user tanpa tim);
 * - tabel: nama (link ke detail), ketua, jumlah anggota (`members_count` dari
 *   server — bukan dihitung klien), aksi Hapus;
 * - dialog Buat Tim: nama + ketua opsional; bila ketua masih anggota tim lain
 *   tampilkan copy eksplisit `Anda akan memindahkan <nama> dari Tim <tim lama>.`
 *   sebelum submit (`createTeam` memindahkan di server);
 * - hapus tim: konfirmasi menyebut soft delete + arsip laporan WFH utuh;
 * - error 4xx → toast pesan server via `toUiError`.
 */
import { useCallback, useEffect, useState } from "react";
import { nextSortDirection } from "@/lib/sort-direction";
import { useNavigate } from "react-router-dom";
import { EllipsisVertical, Eye, Plus, Trash2 } from "lucide-react";
import { toast } from "sonner";

import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu";
import { Button } from "@/components/ui/button";
import {
  Card,
  CardContent,
  CardDescription,
  CardHeader,
  CardTitle,
} from "@/components/ui/card";
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from "@/components/ui/dialog";
import { Field, FieldLabel } from "@/components/ui/field";
import { Input } from "@/components/ui/input";
import { Skeleton } from "@/components/ui/skeleton";
import {
  createTeam,
  deleteTeam,
  listAssignableUsers,
  listOrganizationTeams,
} from "@/api/organization";
import type { PickerUser, TeamListResource, TeamSortQuery } from "@/api/types";
import { can } from "@/lib/permissions";
import { toUiError } from "@/lib/ui-errors";
import { selectUser } from "@/store/authSlice";
import { useAppSelector } from "@/store/hooks";

import { SortableTh } from "@/components/ui/sortable-th";

export function TeamsPage() {
  const navigate = useNavigate();
  const user = useAppSelector(selectUser);
  const editable = can(user, "organization.manage");

  const [loading, setLoading] = useState(true);
  const [teams, setTeams] = useState<TeamListResource[]>([]);
  // Sort header state lives here (no slice): every fetch — mount, sort click,
  // post-mutation refresh — carries the active sort so the order persists.
  const [sort, setSort] = useState<TeamSortQuery["sort"] | null>(null);
  const [direction, setDirection] = useState<"asc" | "desc" | null>(null);
  const [users, setUsers] = useState<PickerUser[]>([]);

  const [createOpen, setCreateOpen] = useState(false);
  const [draftName, setDraftName] = useState("");
  const [draftLeader, setDraftLeader] = useState<number | null>(null);
  const [submitting, setSubmitting] = useState(false);
  const [userSearch, setUserSearch] = useState("");

  const [deleteTarget, setDeleteTarget] = useState<TeamListResource | null>(null);
  const [deleting, setDeleting] = useState(false);

  const sortQuery = (): TeamSortQuery =>
    sort !== null && direction !== null ? { sort, direction } : {};

  const loadTeams = useCallback(async () => {
    setTeams(await listOrganizationTeams(sortQuery()));
  }, [sort, direction]);

  useEffect(() => {
    let active = true;
    (async () => {
      try {
        setTeams(await listOrganizationTeams(sortQuery()));
      } catch (error) {
        if (active) toast.error(toUiError(error).message);
      } finally {
        if (active) setLoading(false);
      }
    })();
    return () => {
      active = false;
    };
  }, [sort, direction]);

  // Leader candidates are fetched server-side with the capped payload: the
  // create-dialog search drives `q` instead of filtering a local full list.
  useEffect(() => {
    let active = true;
    const timer = setTimeout(() => {
      listAssignableUsers(undefined, userSearch)
        .then((rows) => {
          if (active) setUsers(rows);
        })
        .catch((error: unknown) => {
          if (active) toast.error(toUiError(error).message);
        });
    }, 250);

    return () => {
      active = false;
      clearTimeout(timer);
    };
  }, [userSearch]);

  const openCreate = () => {
    setDraftName("");
    setDraftLeader(null);
    setCreateOpen(true);
  };

  const leader = users.find((u) => u.id === draftLeader) ?? null;

  const submitCreate = async () => {
    setSubmitting(true);
    try {
      await createTeam({ name: draftName, leader_id: draftLeader });
      await loadTeams();
      setCreateOpen(false);
      toast.success("Tim berhasil dibuat.");
    } catch (error) {
      toast.error(toUiError(error).message);
    } finally {
      setSubmitting(false);
    }
  };

  const submitDelete = async () => {
    if (!deleteTarget) return;
    setDeleting(true);
    try {
      await deleteTeam(deleteTarget.id);
      await loadTeams();
      setDeleteTarget(null);
      toast.success("Tim berhasil dihapus.");
    } catch (error) {
      toast.error(toUiError(error).message);
    } finally {
      setDeleting(false);
    }
  };

  /** Arah baru: toggle asc/desc bila kolom sama, mulai asc untuk kolom lain. */
  function applySort(column: NonNullable<TeamSortQuery["sort"]>) {
    setSort(column);
    setDirection(nextSortDirection(sort, direction, column));
  }

  if (loading) {
    return (
      <div className="space-y-4 p-4">
        <Skeleton className="h-8 w-64" />
        <Skeleton className="h-40 w-full" />
      </div>
    );
  }

  return (
    <div className="space-y-4 p-4">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h1 className="text-2xl font-semibold">Tim</h1>
        {editable && (
          <Button data-testid="create-team-button" onClick={openCreate}>
            <Plus />
            Buat Tim
          </Button>
        )}
      </div>

      <Card>
        <CardHeader>
          <CardTitle>Daftar Tim</CardTitle>
          <CardDescription>Total {teams.length} tim</CardDescription>
        </CardHeader>
        <CardContent>
          {teams.length === 0 ? (
            <div className="py-10 text-center text-sm text-muted-foreground">
              <p>Belum ada tim.</p>
            </div>
          ) : (
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b border-border text-left text-muted-foreground">
                    <SortableTh
                      label="Nama"
                      column="name"
                      sort={sort ?? undefined}
                      direction={direction ?? undefined}
                      onSort={applySort}
                      className="py-2 pr-4 font-medium"
                    />
                    <th className="py-2 pr-4 font-medium">Ketua</th>
                    <th className="py-2 pr-4 font-medium">Jumlah Anggota</th>
                    {editable ? <th className="py-2 font-medium">Aksi</th> : null}
                  </tr>
                </thead>
                <tbody>
                  {teams.map((team) => (
                    <tr
                      key={team.id}
                      data-testid={`team-row-${team.id}`}
                      className="cursor-pointer border-b border-border/60 hover:bg-muted/40"
                      onClick={() => navigate(`/organization/teams/${team.id}`)}
                    >
                      <td className="py-2 pr-4 font-medium">{team.name}</td>
                      <td className="py-2 pr-4">{team.leader_name ?? "-"}</td>
                      <td className="py-2 pr-4">{team.members_count ?? 0}</td>
                      {editable ? (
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
                                aria-label={`Aksi ${team.name}`}
                                data-testid={`team-actions-${team.id}`}
                              >
                                <EllipsisVertical aria-hidden="true" className="size-4" />
                              </Button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="end" className="min-w-36">
                              <DropdownMenuItem
                                data-testid={`team-detail-${team.id}`}
                                onSelect={() => navigate(`/organization/teams/${team.id}`)}
                              >
                                <Eye aria-hidden="true" />
                                Detail
                              </DropdownMenuItem>
                              <DropdownMenuItem
                                variant="destructive"
                                data-testid={`delete-team-${team.id}`}
                                onSelect={() => setDeleteTarget(team)}
                              >
                                <Trash2 aria-hidden="true" />
                                Hapus
                              </DropdownMenuItem>
                            </DropdownMenuContent>
                          </DropdownMenu>
                        </td>
                      ) : null}
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </CardContent>
      </Card>

      <Dialog open={createOpen} onOpenChange={setCreateOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Buat Tim</DialogTitle>
            <DialogDescription>
              Ketua bersifat opsional. Bila ketua yang dipilih masih anggota tim
              lain, ia dipindahkan ke tim baru ini.
            </DialogDescription>
          </DialogHeader>

          <div className="space-y-4">
            <Field>
              <FieldLabel htmlFor="team-name">Nama Tim</FieldLabel>
              <Input
                id="team-name"
                aria-label="Nama Tim"
                value={draftName}
                onChange={(e) => setDraftName(e.target.value)}
              />
            </Field>

            <div className="space-y-2">
              <FieldLabel htmlFor="team-leader-search">Ketua</FieldLabel>
              <Input
                id="team-leader-search"
                aria-label="Cari calon ketua"
                placeholder="Cari nama atau NIP…"
                value={userSearch}
                onChange={(e) => setUserSearch(e.target.value)}
              />
              <ul className="max-h-40 space-y-1 overflow-y-auto text-sm">
                <li>
                  <Button
                    type="button"
                    variant={draftLeader === null ? "secondary" : "ghost"}
                    size="sm"
                    data-testid="leader-option-none"
                    onClick={() => setDraftLeader(null)}
                  >
                    Tanpa ketua
                  </Button>
                </li>
                {users.map((u) => (
                  <li key={u.id}>
                    <Button
                      type="button"
                      variant={draftLeader === u.id ? "secondary" : "ghost"}
                      size="sm"
                      data-testid={`leader-option-${u.id}`}
                      onClick={() => setDraftLeader(u.id)}
                    >
                      {u.name}
                    </Button>
                  </li>
                ))}
              </ul>
            </div>

            {leader?.team && (
              <p className="rounded-lg border border-warning/40 bg-warning/10 px-3 py-2 text-sm" data-testid="leader-move-warning">
                Anda akan memindahkan {leader.name} dari {leader.team.name}.
              </p>
            )}
          </div>

          <DialogFooter>
            <Button type="button" variant="outline" onClick={() => setCreateOpen(false)}>
              Batal
            </Button>
            <Button
              type="button"
              data-testid="create-team-submit"
              pending={submitting}
              disabled={draftName.trim() === ""}
              onClick={() => void submitCreate()}
            >
              Buat Tim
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
            <DialogTitle>Hapus tim</DialogTitle>
            <DialogDescription>
              Tim "{deleteTarget?.name ?? ""}" akan dihapus dan semua anggotanya
              dilepas. Arsip laporan WFH tim tetap ada.
            </DialogDescription>
          </DialogHeader>
          <DialogFooter>
            <Button type="button" variant="outline" disabled={deleting} onClick={() => setDeleteTarget(null)}>
              Batal
            </Button>
            <Button
              type="button"
              variant="destructive"
              data-testid="confirm-delete-team"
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
