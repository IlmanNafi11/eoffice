/**
 * Dialog daftar lengkap "Perlu Perhatian" + pengiriman pengingat (Task 7,
 * plan wfh-monitoring-dashboard): tabel checkbox (select-all + per baris),
 * tombol "Kirim Pengingat (N)" yang men-dispatch thunk `remindWfhUsers`,
 * konfirmasi hitungan `sent` yang TETAP TERLIHAT sampai dialog ditutup
 * (ship closeout B4), dan pesan error server yang tetap menjaga dialog
 * terbuka. Semua jalur tutup (tombol, Esc, overlay, X) melewati satu
 * `close()` yang me-reset state (ship closeout B3).
 */
import { useState } from "react";
import { useAppDispatch } from "@/store/hooks";
import { remindWfhUsers } from "@/store/wfhMonitoringSlice";
import { toUiError } from "@/lib/ui-errors";
import type { MonitoringUser } from "@/api/types";
import { Button } from "@/components/ui/button";
import { Checkbox } from "@/components/ui/checkbox";
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from "@/components/ui/dialog";

interface AttentionDialogProps {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  users: MonitoringUser[];
  date: string;
}

function AttentionDialog({ open, onOpenChange, users, date }: AttentionDialogProps) {
  const dispatch = useAppDispatch();
  const [selected, setSelected] = useState<Set<number>>(new Set());
  const [sending, setSending] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [sentCount, setSentCount] = useState<number | null>(null);

  // Anti double-submit: `send()` mengabaikan klik saat pengiriman lain
  // masih in-flight (ship closeout; diuji oleh test "double send ...").

  const dateLabel = new Intl.DateTimeFormat("id-ID", { dateStyle: "long" }).format(
    new Date(`${date}T00:00:00`),
  );
  const allSelected = users.length > 0 && selected.size === users.length;

  function toggle(id: number, checked: boolean) {
    setSelected((prev) => {
      const next = new Set(prev);
      if (checked) {
        next.add(id);
      } else {
        next.delete(id);
      }
      return next;
    });
  }

  function toggleAll(checked: boolean) {
    setSelected(checked ? new Set(users.map((user) => user.id)) : new Set());
  }

  /**
   * Satu-satunya jalur keluar: reset seleksi + status. Dipasang ke
   * `onOpenChange` dialog (menangkap Esc/overlay/X) dan tombol "Tutup",
   * sehingga buka berikutnya selalu mulai bersih.
   */
  function close() {
    onOpenChange(false);
    setSelected(new Set());
    setError(null);
    setSentCount(null);
    setSending(false);
  }

  function handleOpenChange(next: boolean) {
    if (!next) {
      close();

      return;
    }
    onOpenChange(true);
  }

  async function send() {
    if (sending) return;
    setSending(true);
    setError(null);
    try {
      const result = await dispatch(
        remindWfhUsers({ user_ids: [...selected], date }),
      ).unwrap();
      // Konfirmasi tetap tampil (role="status") sampai dialog ditutup;
      // menutup di tick yang sama membuatnya tak pernah terlihat user.
      setSentCount(result.sent);
      setSelected(new Set());
    } catch (err) {
      // `unwrap()` melempar payload slice (string pesan) — tampilkan apa
      // adanya; dialog tetap terbuka agar user bisa memilih ulang.
      setError(typeof err === "string" && err ? err : toUiError(err).message);
    } finally {
      setSending(false);
    }
  }

  return (
    <Dialog open={open} onOpenChange={handleOpenChange}>
      <DialogContent className="sm:max-w-lg">
        <DialogHeader>
          <DialogTitle>Pengingat Laporan WFH</DialogTitle>
          <DialogDescription>
            Daftar belum lapor · {dateLabel}
          </DialogDescription>
        </DialogHeader>

        {sentCount !== null && (
          <p
            role="status"
            className="rounded-md bg-green-100 px-3 py-2 text-sm text-green-800 dark:bg-green-950 dark:text-green-300"
          >
            {sentCount} pengingat terkirim
          </p>
        )}

        {error !== null && (
          <p role="alert" className="rounded-md bg-red-100 px-3 py-2 text-sm text-red-800 dark:bg-red-950 dark:text-red-300">
            {error}
          </p>
        )}

        <table className="w-full text-sm">
          <thead>
            <tr className="border-b text-left text-muted-foreground">
              <th className="w-10 py-2">
                <Checkbox
                  aria-label={allSelected ? "Hapus pilihan semua" : "Pilih semua"}
                  checked={allSelected}
                  onCheckedChange={(checked) => toggleAll(checked === true)}
                />
              </th>
              <th className="py-2 font-medium">Nama</th>
              <th className="py-2 font-medium">Tim</th>
              <th className="py-2 font-medium">Status</th>
            </tr>
          </thead>
          <tbody>
            {users.map((user) => (
              <tr key={user.id} className="border-b last:border-b-0">
                <td className="py-2">
                  <Checkbox
                    aria-label={`Pilih ${user.name}`}
                    checked={selected.has(user.id)}
                    onCheckedChange={(checked) => toggle(user.id, checked === true)}
                  />
                </td>
                <td className="py-2 font-medium">{user.name}</td>
                <td className="py-2 text-muted-foreground">
                  {user.team?.name ?? "Tanpa Tim"}
                </td>
                <td className="py-2">
                  <span className="inline-flex items-center rounded-full bg-red-100 px-2.5 py-0.5 text-xs font-medium text-red-800 dark:bg-red-950 dark:text-red-300">
                    Belum lapor
                  </span>
                </td>
              </tr>
            ))}
          </tbody>
        </table>

        <DialogFooter>
          <Button variant="outline" onClick={close}>
            Tutup
          </Button>
          <Button onClick={() => void send()} disabled={selected.size === 0 || sending}>
            {sentCount !== null
              ? "Terkirim — tutup untuk melanjutkan"
              : `Kirim Pengingat (${selected.size})`}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

export { AttentionDialog };
