/**
 * TeamDetailPage — Detail Tim (modul organization-management, plan Task 11).
 *
 * Kontrak (SPEC.md §6 + plan Task 11):
 * - mount → `getTeam` (header + `members[]`), `listOrganizationTeams` (tim
 *   tujuan pindah) dan `listAssignableUsers` (dialog Tambah anggota);
 * - header: "Pindahkan terpilih…" tetap tombol, aksi tim lainnya (Lepas
 *   ketua, Tambah anggota, Hapus tim) dalam satu dropdown;
 * - "Tambah anggota": multi-pilih user yang belum jadi anggota →
 *   `assignTeamMembers`;
 * - baris: dropdown "Aksi <nama>" → "Jadikan ketua" (kecuali ketua) memanggil
 *   `updateTeam(id, {name, leader_id})`, "Keluarkan" → `removeTeamMember`;
 * - hapus tim: copy menyebut soft delete + arsip laporan WFH utuh.
 */
import { useCallback, useEffect, useMemo, useState } from "react";
import { nextSortDirection } from "@/lib/sort-direction";
import { useNavigate, useParams } from "react-router-dom";
import { toast } from "sonner";
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu";
import { ArrowRightLeft, Crown, EllipsisVertical, LogOut, Trash2, UserMinus, UserPlus } from "lucide-react";
import { Button } from "@/components/ui/button";
import {
  Card,
  CardAction,
  CardContent,
  CardDescription,
  CardHeader,
  CardTitle,
} from "@/components/ui/card";
import { Checkbox } from "@/components/ui/checkbox";
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Skeleton } from "@/components/ui/skeleton";
import { SortableTh } from "@/components/ui/sortable-th";
import {
  assignTeamMembers,
  deleteTeam,
  getTeam,
  listAssignableUsers,
  listOrganizationTeams,
  removeTeamMember,
  updateTeam,
} from "@/api/organization";
import type { PickerUser, TeamDetailResource, TeamListResource, TeamSortQuery } from "@/api/types";
import { can } from "@/lib/permissions";
import { toUiError } from "@/lib/ui-errors";
import { selectUser } from "@/store/authSlice";
import { useAppSelector } from "@/store/hooks";

export function TeamDetailPage() {
  const { teamId } = useParams<{ teamId: string }>();
  const currentUser = useAppSelector(selectUser);
  const navigate = useNavigate();
  const id = Number(teamId);
  const editable = can(currentUser, "organization.manage");

  const [loading, setLoading] = useState(true);
  const [team, setTeam] = useState<TeamDetailResource | null>(null);
  const [allTeams, setAllTeams] = useState<TeamListResource[]>([]);
  const [assignable, setAssignable] = useState<PickerUser[]>([]);
  // Member-table sort lives here (no slice): mount, header clicks and every
  // post-mutation refresh send the active sort, so the order persists.
  const [sort, setSort] = useState<TeamSortQuery["sort"] | null>(null);
  const [direction, setDirection] = useState<"asc" | "desc" | null>(null);

  const [selected, setSelected] = useState<number[]>([]);
  const [moveOpen, setMoveOpen] = useState(false);
  const [moveTarget, setMoveTarget] = useState<number | null>(null);
  const [addOpen, setAddOpen] = useState(false);
  const [addSelected, setAddSelected] = useState<number[]>([]);
  const [busy, setBusy] = useState(false);
  const [deleteOpen, setDeleteOpen] = useState(false);
  const [userSearch, setUserSearch] = useState("");

  // One refresh path for every mutation: the detail (members + leader flag)
  // AND the team list. A move/demote changes a *sibling* team's leader, so a
  // detail-only refresh would keep warning about a leader who no longer is
  // one (ship review #27). The member sort query rides along so the active
  // order survives mutations.
  const sortQuery = useCallback(
    (): TeamSortQuery => (sort !== null && direction !== null ? { sort, direction } : {}),
    [sort, direction],
  );
  const refresh = useCallback(async () => {
    const [fresh, teams] = await Promise.all([getTeam(id, sortQuery()), listOrganizationTeams()]);
    setTeam(fresh);
    setAllTeams(teams);
    return fresh;
  }, [id, sortQuery]);

  useEffect(() => {
    let active = true;
    (async () => {
      try {
        const [detail, teams] = await Promise.all([getTeam(id, sortQuery()), listOrganizationTeams()]);
        if (!active) return;
        setTeam(detail);
        setAllTeams(teams);
      } catch (error) {
        if (active) toast.error(toUiError(error).message);
      } finally {
        if (active) setLoading(false);
      }
    })();
    return () => {
      active = false;
    };
  }, [id, sortQuery]);

  // Add-member candidates are fetched server-side with the capped payload;
  // the dialog's search drives `q` instead of filtering a local full list.
  useEffect(() => {
    let active = true;
    const timer = setTimeout(() => {
      listAssignableUsers(undefined, userSearch)
        .then((rows) => {
          if (active) setAssignable(rows);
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

  const members = team?.members ?? [];
  const memberIds = useMemo(() => new Set(members.map((m) => m.id)), [members]);
  const otherTeams = allTeams.filter((t) => t.id !== id);
  const addCandidates = assignable.filter((u) => !memberIds.has(u.id));

  const selectedTeamLeaderIds = useMemo(() => {
    const ids = new Set<number>();
    for (const t of allTeams) {
      if (t.leader_id !== null) ids.add(t.leader_id);
    }
    return ids;
  }, [allTeams]);

  // Selected members who currently lead a team (this team included) — moving
  // them out demotes them, so the confirm dialog names them.
  const selectedLeaders = members.filter(
    (m) => selected.includes(m.id) && (selectedTeamLeaderIds.has(m.id) || m.is_leader),
  );

  const toggleSelected = (memberId: number) => {
    setSelected((cur) =>
      cur.includes(memberId) ? cur.filter((v) => v !== memberId) : [...cur, memberId],
    );
  };

  const openMove = () => {
    setMoveTarget(null);
    setMoveOpen(true);
  };

  const submitMove = async () => {
    if (moveTarget === null) return;
    setBusy(true);
    try {
      await assignTeamMembers(moveTarget, selected);
      await refresh();
      setSelected([]);
      setMoveOpen(false);
      toast.success("Anggota berhasil dipindahkan.");
    } catch (error) {
      toast.error(toUiError(error).message);
    } finally {
      setBusy(false);
    }
  };

  const submitAdd = async () => {
    if (addSelected.length === 0) return;
    setBusy(true);
    try {
      await assignTeamMembers(id, addSelected);
      await refresh();
      setAddSelected([]);
      setAddOpen(false);
      toast.success("Anggota ditambahkan.");
    } catch (error) {
      toast.error(toUiError(error).message);
    } finally {
      setBusy(false);
    }
  };

  const setLeader = async (memberId: number) => {
    if (!team) return;
    setBusy(true);
    try {
      await updateTeam(team.id, { name: team.name, leader_id: memberId });
      await refresh();
      toast.success("Ketua tim diperbarui.");
    } catch (error) {
      toast.error(toUiError(error).message);
    } finally {
      setBusy(false);
    }
  };

  // Releasing the leader keeps their membership: only `leader_id` is cleared.
  const clearLeader = async () => {
    if (!team) return;
    setBusy(true);
    try {
      await updateTeam(team.id, { name: team.name, leader_id: null });
      await refresh();
      toast.success("Ketua tim dilepas.");
    } catch (error) {
      toast.error(toUiError(error).message);
    } finally {
      setBusy(false);
    }
  };

  const kick = async (memberId: number) => {
    setBusy(true);
    try {
      await removeTeamMember(id, memberId);
      await refresh();
      setSelected((cur) => cur.filter((v) => v !== memberId));
      toast.success("Anggota dikeluarkan.");
    } catch (error) {
      toast.error(toUiError(error).message);
    } finally {
      setBusy(false);
    }
  };

  const submitDelete = async () => {
    if (!team) return;
    setBusy(true);
    try {
      await deleteTeam(team.id);
      setDeleteOpen(false);
      toast.success("Tim berhasil dihapus.");
      // The team no longer exists — land back on the list instead of a
      // "Tim tidak ditemukan." detail page (ship review #27).
      navigate("/organization/teams");
    } catch (error) {
      toast.error(toUiError(error).message);
    } finally {
      setBusy(false);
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

  if (!team) {
    return <div className="p-4 text-muted-foreground">Tim tidak ditemukan.</div>;
  }

  return (
    <div className="space-y-4 p-4">
      <h1 className="text-2xl font-semibold">{team.name}</h1>

      <Card>
        <CardHeader>
          <CardTitle>Anggota Tim</CardTitle>
          <CardDescription>
            Ketua: {team.leader_name ?? "belum ditentukan"} · {members.length} anggota
          </CardDescription>
          {editable && (
            <CardAction className="flex items-center gap-2">
              <Button
                data-testid="move-members-button"
                disabled={selected.length === 0}
                onClick={openMove}
              >
                <ArrowRightLeft aria-hidden="true" />
                Pindahkan terpilih…
              </Button>
              <DropdownMenu modal={false}>
                <DropdownMenuTrigger asChild>
                  <Button type="button" variant="outline" data-testid="team-actions-trigger">
                    <EllipsisVertical aria-hidden="true" />
                    Aksi tim
                  </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end" className="min-w-44">
                  {team.leader_id !== null && (
                    <DropdownMenuItem data-testid="clear-leader" onSelect={() => void clearLeader()}>
                      <LogOut aria-hidden="true" />
                      Lepas ketua
                    </DropdownMenuItem>
                  )}
                  <DropdownMenuItem data-testid="add-members-button" onSelect={() => setAddOpen(true)}>
                    <UserPlus aria-hidden="true" />
                    Tambah anggota
                  </DropdownMenuItem>
                  <DropdownMenuItem
                    variant="destructive"
                    data-testid="delete-team-button"
                    onSelect={() => setDeleteOpen(true)}
                  >
                    <Trash2 aria-hidden="true" />
                    Hapus tim
                  </DropdownMenuItem>
                </DropdownMenuContent>
              </DropdownMenu>
            </CardAction>
          )}
        </CardHeader>
        <CardContent>
          {members.length === 0 ? (
            <div className="py-10 text-center text-sm text-muted-foreground">
              <p>Belum ada anggota.</p>
            </div>
          ) : (
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b border-border text-left text-muted-foreground">
                    <th className="py-2 pr-4 font-medium">Pilih</th>
                    <SortableTh
                      label="Nama"
                      column="name"
                      sort={sort ?? undefined}
                      direction={direction ?? undefined}
                      onSort={applySort}
                      className="py-2 pr-4 font-medium"
                    />
                    <th className="py-2 pr-4 font-medium">Jabatan</th>
                    <th className="py-2 pr-4 font-medium">Peran</th>
                    {editable ? <th className="py-2 font-medium">Aksi</th> : null}
                  </tr>
                </thead>
                <tbody>
                  {members.map((member) => (
                    <tr key={member.id} data-testid={`member-row-${member.id}`} className="border-b border-border/60">
                      <td className="py-2 pr-4">
                        <Checkbox
                          aria-label={`Pilih ${member.name}`}
                          data-testid={`member-select-${member.id}`}
                          checked={selected.includes(member.id)}
                          onCheckedChange={() => toggleSelected(member.id)}
                          disabled={!editable}
                        />
                      </td>
                      <td className="py-2 pr-4 font-medium">{member.name}</td>
                      <td className="py-2 pr-4">{member.position ?? "-"}</td>
                      <td className="py-2 pr-4">{member.is_leader ? "Ketua" : "Anggota"}</td>
                      {editable ? (
                        <td className="py-2 text-right">
                          <DropdownMenu modal={false}>
                            <DropdownMenuTrigger asChild>
                              <Button
                                type="button"
                                variant="ghost"
                                size="icon-sm"
                                aria-label={`Aksi ${member.name}`}
                                data-testid={`row-actions-${member.id}`}
                                disabled={busy}
                              >
                                <EllipsisVertical aria-hidden="true" className="size-4" />
                              </Button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="end" className="min-w-40">
                              {!member.is_leader && (
                                <DropdownMenuItem
                                  data-testid={`set-leader-${member.id}`}
                                  onSelect={() => void setLeader(member.id)}
                                >
                                  <Crown aria-hidden="true" />
                                  Jadikan ketua
                                </DropdownMenuItem>
                              )}
                              <DropdownMenuItem
                                variant="destructive"
                                data-testid={`remove-member-${member.id}`}
                                onSelect={() => void kick(member.id)}
                              >
                                <UserMinus aria-hidden="true" />
                                Keluarkan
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

      <Dialog open={moveOpen} onOpenChange={setMoveOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Pindahkan anggota</DialogTitle>
            <DialogDescription>
              {selected.length} anggota terpilih akan dipindahkan ke tim tujuan.
            </DialogDescription>
          </DialogHeader>

          <div className="space-y-2">
            <ul className="space-y-1 text-sm">
              {otherTeams.map((t) => (
                <li key={t.id}>
                  <Button
                    type="button"
                    size="sm"
                    variant={moveTarget === t.id ? "secondary" : "ghost"}
                    data-testid={`move-target-${t.id}`}
                    onClick={() => setMoveTarget(t.id)}
                  >
                    {t.name}
                  </Button>
                </li>
              ))}
            </ul>

            {selectedLeaders.length > 0 && (
              <p
                className="rounded-lg border border-warning/40 bg-warning/10 px-3 py-2 text-sm"
                data-testid="move-leader-warning"
              >
                {selectedLeaders.length} ketua tim akan dipindahkan:{" "}
                {selectedLeaders.map((m) => m.name).join(", ")}.
              </p>
            )}
          </div>

          <DialogFooter>
            <Button type="button" variant="outline" onClick={() => setMoveOpen(false)}>
              Batal
            </Button>
            <Button
              type="button"
              data-testid="confirm-move-members"
              pending={busy}
              disabled={moveTarget === null}
              onClick={() => void submitMove()}
            >
              Pindahkan
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      <Dialog open={addOpen} onOpenChange={setAddOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Tambah anggota</DialogTitle>
            <DialogDescription>
              User yang dipilih menjadi anggota tim ini; user dari tim lain ikut
              dipindahkan.
            </DialogDescription>
          </DialogHeader>
          <Input
            aria-label="Cari kandidat anggota"
            placeholder="Cari nama atau NIP…"
            value={userSearch}
            onChange={(e) => setUserSearch(e.target.value)}
            className="mb-3"
          />

          <ul className="max-h-60 space-y-1 overflow-y-auto text-sm">
            {addCandidates.length === 0 ? (
              <li className="text-muted-foreground">Tidak ada kandidat.</li>
            ) : (
              addCandidates.map((u) => (
                <li key={u.id} className="flex items-center gap-2">
                  <Checkbox
                    aria-label={`Tambah ${u.name}`}
                    data-testid={`add-candidate-${u.id}`}
                    checked={addSelected.includes(u.id)}
                    onCheckedChange={() =>
                      setAddSelected((cur) =>
                        cur.includes(u.id) ? cur.filter((v) => v !== u.id) : [...cur, u.id],
                      )
                    }
                  />
                  <span>{u.name}</span>
                  {u.team && <span className="text-muted-foreground">({u.team.name})</span>}
                </li>
              ))
            )}
          </ul>

          <DialogFooter>
            <Button type="button" variant="outline" onClick={() => setAddOpen(false)}>
              Batal
            </Button>
            <Button
              type="button"
              data-testid="confirm-add-members"
              pending={busy}
              disabled={addSelected.length === 0}
              onClick={() => void submitAdd()}
            >
              Tambah
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      <Dialog open={deleteOpen} onOpenChange={setDeleteOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Hapus tim</DialogTitle>
            <DialogDescription>
              Tim "{team.name}" akan dihapus dan semua anggotanya dilepas. Arsip
              laporan WFH tim tetap ada.
            </DialogDescription>
          </DialogHeader>
          <DialogFooter>
            <Button type="button" variant="outline" onClick={() => setDeleteOpen(false)}>
              Batal
            </Button>
            <Button
              type="button"
              variant="destructive"
              data-testid="confirm-delete-team"
              pending={busy}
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
