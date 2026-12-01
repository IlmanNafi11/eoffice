/**
 * Dialog daftar lengkap "Perlu Perhatian" + pengiriman pengingat (Task 7,
 * plan wfh-monitoring-dashboard): tabel checkbox (select-all + per baris),
 * tombol "Kirim Pengingat (N)" yang men-dispatch thunk `remindWfhUsers`,
 * konfirmasi hitungan `sent` yang TETAP TERLIHAT sampai dialog ditutup
 * (ship closeout B4), dan pesan error server yang tetap menjaga dialog
 * terbuka. Semua jalur tutup (tombol, Esc, overlay, X) melewati satu
 * `close()` yang me-reset state (ship closeout B3), dan setiap kali dibuka
 * state juga direset (ship closeout R1) sehingga promise in-flight dari sesi
 * sebelumnya tak bisa menulis konfirmasi basi ke sesi berikutnya.
 */
import { useRef, useState } from "react";
import { useAppDispatch } from "@/store/hooks";
import { remindWfhUsers } from "@/store/wfhMonitoringSlice";
import { toUiError } from "@/lib/ui-errors";
import { formatLongDate } from "@/lib/utils";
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

/** Batas `user_ids` per request di server (`max:100`); seleksi klien mengikuti. */
const REMIND_MAX = 100;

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

  // Token sesi pengiriman: dinaikkan setiap kali dimulai dan setiap kali state
  // di-reset (close/open). Respons async dari sesi yang sudah tidak aktif
  // dibuang, sehingga promise in-flight yang resolve setelah close tidak bisa
  // menulis `sentCount`/`error` basi ke dialog yang sudah ditutup atau dibuka
  // ulang. `sending` (state) tetap untuk render tombol; ref menahan nilai
  // terkini di dalam closure async (ship closeout R1/R2).
  const sessionToken = useRef(0);

  /** Reset seluruh state percakapan + batalkan sesi in-flight. Satu pintu
   *  untuk `close()` dan pembukaan dialog. */
  function resetState() {
    sessionToken.current += 1;
    setSelected(new Set());
    setError(null);
    setSentCount(null);
    setSending(false);
  }

  // Anti double-submit: `send()` mengabaikan klik saat pengiriman lain
  // masih in-flight dan menolak sesi setelah konfirmasi tampil (ship closeout
  // R1/R2; diuji oleh test "double send ..." dan "reopening after close ...").

  const dateLabel = formatLongDate(date);
  const allSelected =
    users.length > 0 && selected.size === Math.min(users.length, REMIND_MAX);

  /**
   * Server menolak `user_ids` > 100 dengan 422 (ship review #39). Tanpa cap
   * di klien, "pilih semua" pada tim dengan > 100 "belum lapor" selalu
   * berakhir di pesan "muat ulang" yang tak pernah memperbaikinya.
   */
  function toggle(id: number, checked: boolean) {
    setSelected((prev) => {
      const next = new Set(prev);
      if (checked) {
        if (next.size < REMIND_MAX) next.add(id);
      } else {
        next.delete(id);
      }
      return next;
    });
  }

  function toggleAll(checked: boolean) {
    setSelected(checked ? new Set(users.slice(0, REMIND_MAX).map((user) => user.id)) : new Set());
  }

  /**
   * Satu-satunya jalur keluar: reset seleksi + status. Dipasang ke
   * `onOpenChange` dialog (menangkap Esc/overlay/X) dan tombol "Tutup",
   * sehingga buka berikutnya selalu mulai bersih.
   */
  function close() {
    onOpenChange(false);
    resetState();
  }

  function handleOpenChange(next: boolean) {
    if (!next) {
      close();

      return;
    }
    // Reset di sisi buka juga: state tak pernah diwarisi dari sesi sebelumnya,
    // dan token sesi naik sehingga respons async lama tidak lagi berlaku.
    resetState();
    onOpenChange(true);
  }

  async function send() {
    // Terminal: setelah batch sukses konfirmasi sedang tampil, jeda satu
    // aksi lagi hanya merangkai pengingat ganda dengan label basi
    // ("Terkirim — tutup untuk melanjutkan"). Tutup dialog = sesi baru.
    if (sending || sentCount !== null) return;
    setSending(true);
    setError(null);
    const token = ++sessionToken.current;
    try {
      const result = await dispatch(
        remindWfhUsers({ user_ids: [...selected], date }),
      ).unwrap();
      if (token !== sessionToken.current) return;
      // Konfirmasi tetap tampil (role="status") sampai dialog ditutup;
      // menutup di tick yang sama membuatnya tak pernah terlihat user.
      setSentCount(result.sent);
      setSelected(new Set());
    } catch (err) {
      if (token !== sessionToken.current) return;
      // `unwrap()` melempar payload slice (string pesan) — tampilkan apa
      // adanya; dialog tetap terbuka agar user bisa memilih ulang.
      setError(typeof err === "string" && err ? err : toUiError(err).message);
    } finally {
      // Sesi yang sudah dibatalkan tidak boleh mengubah `sending` milik sesi
      // baru yang mungkin sedang berjalan.
      if (token === sessionToken.current) setSending(false);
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
            {sentCount === 0
              ? "Tidak ada pengingat baru — semua penerima sudah diingatkan untuk tanggal ini."
              : `${sentCount} pengingat terkirim`}
          </p>
        )}

        {error !== null && (
          <p role="alert" className="rounded-md bg-red-100 px-3 py-2 text-sm text-red-800 dark:bg-red-950 dark:text-red-300">
            {error}
          </p>
        )}

        {users.length > REMIND_MAX && (
          <p className="rounded-md bg-amber-100 px-3 py-2 text-sm text-amber-800 dark:bg-amber-950 dark:text-amber-300">
            Maksimal {REMIND_MAX} penerima per pengiriman. Sisanya akan tetap
            tampil setelah dikirim.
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
          <Button onClick={() => void send()} disabled={selected.size === 0 || sending || sentCount !== null}>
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
