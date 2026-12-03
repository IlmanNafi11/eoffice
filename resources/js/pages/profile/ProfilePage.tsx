/**
 * ProfilePage — satu lembar profil dengan alur view-then-edit (frame `j31QGi`).
 *
 * - View mode: semua baris definisi (Nama, NIP, Email, Tim, Telepon, Jabatan,
 *   Pangkat/Golongan) dirender sebagai teks; footer hanya "Perbarui Profil".
 * - Edit mode: klik "Perbarui Profil" mengubah HANYA Telepon & Pangkat/
 *   Golongan jadi `Input`; Jabatan tetap teks (admin-only sejak v6.18.0).
 *   Footer berganti `[Simpan Perubahan] [Batal]`. Batal memulihkan nilai dari
 *   `user` store terbaru tanpa request; Simpan mengirim `{phone, rank}` saja
 *   (string kosong → null).
 * - Foto profil & tanda tangan: preview ber-otorisasi (bearer) via hook /
 *   `fetchSignatureObjectUrl`; hapus foto (`deleteProfilePhoto`) dan hapus
 *   tanda tangan (`deleteSignature`) idempoten, kedua tombol hanya tampil bila
 *   media ada.
 * - Error 422 per-field tampil di `FieldError` via seam `toUiError`; error
 *   non-field → banner inline + toast. Sukses → toast + `setUser`.
 */
import { useCallback, useEffect, useRef, useState } from "react";
import type { FormEvent } from "react";
import { Loader2, Pencil, Trash2 } from "lucide-react";
import { toast } from "sonner";
import { toUiError, fieldErrorsByKey, type UiError } from "@/lib/ui-errors";
import { SIGNATURE_RULE, PROFILE_PHOTO_RULE, validateUploads } from "@/lib/upload-validate";
import { initials } from "@/lib/utils";
import { ROLE_LABELS } from "@/lib/roles-meta";

import { Avatar, AvatarFallback, AvatarImage } from "@/components/ui/avatar";
import { Button } from "@/components/ui/button";
import {
  Card,
  CardContent,
  CardDescription,
  CardFooter,
  CardHeader,
  CardTitle,
} from "@/components/ui/card";
import { Field, FieldError, FieldLabel } from "@/components/ui/field";
import { Input } from "@/components/ui/input";
import { FileInput } from "@/components/ui/file-input";
import { Separator } from "@/components/ui/separator";
import {
  uploadSignature,
  updateProfile,
  fetchSignatureObjectUrl,
  uploadProfilePhoto,
  deleteProfilePhoto,
  deleteSignature,
} from "@/api/profile";
import { useAuthorizedImageObjectUrl } from "@/lib/use-authorized-image-object-url";
import { setPhotoUrl, setSignatureUrl, setUser, selectUser } from "@/store/authSlice";
import { useAppDispatch, useAppSelector } from "@/store/hooks";
import type { AdminRoleName } from "@/api/types";

/** Baris definisi statis dengan label kolom tetap (`w-40` = 160px). */
function DefinitionRow({ label, value }: { label: string; value: string | null }) {
  return (
    <div className="flex gap-4 py-2 text-sm">
      <span className="w-40 shrink-0 text-muted-foreground">{label}</span>
      <span className="font-medium">{value && value.trim() !== "" ? value : "—"}</span>
    </div>
  );
}

/** Terapkan error API: per-field ke FieldError, sisanya banner; toast SELALU tampil. */
function applyUiError(
  ui: UiError,
  setFieldErrors: (errors: Record<string, string[]>) => void,
  setMessage: (message: string) => void,
) {
  if (ui.fields && Object.keys(ui.fields).length > 0) {
    setFieldErrors(
      Object.fromEntries(
        Object.entries(fieldErrorsByKey(ui.fields)).map(([field, m]) => [field, [m]]),
      ),
    );
  } else {
    setMessage(ui.message);
  }
  // Selalu terlihat: 422 dengan kunci field yang tak dirender halaman tidak
  // boleh gagal senyap (ship#14 F4) — toast tetap muncul di atas field error.
  toast.error(ui.message);
}

export function ProfilePage() {
  const dispatch = useAppDispatch();
  const user = useAppSelector(selectUser);

  const [phone, setPhone] = useState(user?.phone ?? "");
  const [rank, setRank] = useState(user?.rank ?? "");
  const [isEditing, setIsEditing] = useState(false);

  const [saving, setSaving] = useState(false);
  const [uploading, setUploading] = useState(false);
  const [photoUploading, setPhotoUploading] = useState(false);
  const [message, setMessage] = useState<string | null>(null);
  const [fieldErrors, setFieldErrors] = useState<Record<string, string[]>>({});
  // Preview berupa object URL dari bytes yang diambil lewat client
  // ber-otorisasi (bearer). `<img src="/api/...">` polos tidak membawa token
  // dan selalu 401 — lihat `fetchSignatureObjectUrl`.
  const [previewUrl, setPreviewUrl] = useState<string | null>(null);
  // Foto profil memakai hook bersama (revoke saat URL berubah/unmount, T7).
  const photoPreviewUrl = useAuthorizedImageObjectUrl(user?.photo_url);

  // Object URL preview disimpan di ref agar lifecycle-nya terpusat: setiap
  // URL baru me-revoke URL sebelumnya, dan cleanup unmount me-revoke URL
  // terakhir — tanpa race antara promise `.then` dan re-render berikutnya
  // (ship review: kebocoran object URL pada upload berulang/efek lama).
  const previewUrlRef = useRef<string | null>(null);

  const setAndTrackPreviewUrl = useCallback((next: string | null) => {
    if (previewUrlRef.current && previewUrlRef.current !== next) {
      URL.revokeObjectURL(previewUrlRef.current);
    }
    previewUrlRef.current = next;
    setPreviewUrl(next);
  }, []);

  useEffect(
    () => () => {
      if (previewUrlRef.current) URL.revokeObjectURL(previewUrlRef.current);
    },
    [],
  );

  // Sinkronkan form saat user terisi/berubah (mis. setelah rehidrasi atau
  // `setUser` dari simpan/upload). Saat TIDAK sedang edit, input mengikuti
  // nilai server terbaru — Batal otomatis memulihkan teks server.
  useEffect(() => {
    if (!user) return;
    if (!isEditing) {
      setPhone(user.phone ?? "");
      setRank(user.rank ?? "");
    }

    if (user.signature_url) {
      // Promise lama yang menyelesaikan setelah URL yang lebih baru sudah
      // diset tidak boleh menimpa; URL tertinggal akan di-revoke oleh
      // setAndTrackPreviewUrl saat URL berikutnya masuk, dan cleanup unmount
      // me-revoke yang tersisa.
      fetchSignatureObjectUrl(user.signature_url)
        .then(setAndTrackPreviewUrl)
        .catch(() => setAndTrackPreviewUrl(null));
    } else {
      setAndTrackPreviewUrl(null);
    }
  // Deps disengaja sempit: `user?.id` (bukan objek `user`) agar re-render
  // akibat `setUser` dengan id sama tidak memicu ulang efek (field edit tidak
  // tertimpa); nilai form terbaru diambil ulang saat `startEditing`.
  }, [user?.id, setAndTrackPreviewUrl]);

  function startEditing() {
    // Seed dari `user` terkini, bukan state lama: setUser dengan id sama
    // tidak memicu ulang efek sinkronisasi, jadi edit harus mengambil nilai
    // server terbaru saat dimulai (ship review #40).
    setPhone(user?.phone ?? "");
    setRank(user?.rank ?? "");
    setFieldErrors({});
    setMessage(null);
    setIsEditing(true);
  }

  function cancelEditing() {
    if (!user) return;
    setPhone(user.phone ?? "");
    setRank(user.rank ?? "");
    setFieldErrors({});
    setMessage(null);
    setIsEditing(false);
  }

  async function handleSave(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (saving || !user) return;

    setSaving(true);
    setFieldErrors({});
    setMessage(null);

    try {
      const result = await updateProfile({
        phone: phone.trim() === "" ? null : phone.trim(),
        rank: rank.trim() === "" ? null : rank.trim(),
      });
      // `message` milik envelope toast — jangan bocor ke cache `auth.user`.
      const { message: _message, ...profile } = result;
      dispatch(setUser(profile));
      // Sukses → toast saja + keluar edit mode (S8).
      toast.success(result.message);
      setIsEditing(false);
    } catch (err) {
      applyUiError(toUiError(err), setFieldErrors, setMessage);
    } finally {
      setSaving(false);
    }
  }

  async function handleFileChange(file: File | null) {
    // Guard double-select: event `change` kedua yang ter-antre sebelum
    // re-render tidak boleh memicu upload multipart paralel (ship review #4).
    if (!file || !user || uploading) return;
    // Pre-check client (T9a): tolak file yang pasti salah SEBELUM request
    // dikirim; pesan inline per-field memakai label, bukan kunci `signature`.
    const invalid = validateUploads([file], SIGNATURE_RULE);
    if (invalid !== null) {
      setFieldErrors({ signature: [invalid] });
      return;
    }
    setUploading(true);
    setFieldErrors({});
    setMessage(null);

    const form = new FormData();
    form.append("signature", file);

    try {
      const result = await uploadSignature(form);
      setAndTrackPreviewUrl(await fetchSignatureObjectUrl(result.signature_url));
      // Reducer sempit (cermin setPhotoUrl): tidak menyebarkan snapshot
      // `user` closure yang bisa usang bila respons tiba setelah save profil.
      dispatch(setSignatureUrl(result.signature_url));
      // Sukses → toast saja (S8).
      toast.success(result.message);
    } catch (err) {
      applyUiError(toUiError(err), setFieldErrors, setMessage);
    } finally {
      setUploading(false);
    }
  }

  async function handlePhotoChange(file: File | null) {
    if (!file || !user || photoUploading) return;
    const invalid = validateUploads([file], PROFILE_PHOTO_RULE);
    if (invalid !== null) {
      setFieldErrors({ photo: [invalid] });
      return;
    }
    setPhotoUploading(true);
    setFieldErrors({});
    setMessage(null);

    const form = new FormData();
    form.append("photo", file);

    try {
      const result = await uploadProfilePhoto(form);
      dispatch(setPhotoUrl(result.photo_url));
      toast.success(result.message);
    } catch (err) {
      applyUiError(toUiError(err), setFieldErrors, setMessage);
    } finally {
      setPhotoUploading(false);
    }
  }

  async function handlePhotoDelete() {
    if (!user || photoUploading) return;
    setPhotoUploading(true);
    setFieldErrors({});
    setMessage(null);
    try {
      const result = await deleteProfilePhoto();
      dispatch(setPhotoUrl(result.photo_url));
      toast.success(result.message);
    } catch (err) {
      applyUiError(toUiError(err), setFieldErrors, setMessage);
    } finally {
      setPhotoUploading(false);
    }
  }

  async function handleSignatureDelete() {
    if (!user || uploading) return;
    setUploading(true);
    setFieldErrors({});
    setMessage(null);
    try {
      const result = await deleteSignature();
      setAndTrackPreviewUrl(null);
      // Reducer sempit (cermin setPhotoUrl): delete yang selesai setelah save
      // tidak boleh menimpa phone/rank yang lebih baru.
      dispatch(setSignatureUrl(result.signature_url));
      toast.success(result.message);
    } catch (err) {
      applyUiError(toUiError(err), setFieldErrors, setMessage);
    } finally {
      setUploading(false);
    }
  }

  if (!user) {
    return (
      <div className="flex items-center gap-2 text-muted-foreground">
        <Loader2 aria-hidden="true" className="size-4 animate-spin" />
        <span>Memuat profil…</span>
      </div>
    );
  }

  const signatureErrors = fieldErrors.signature;
  const photoErrors = fieldErrors.photo;
  const roleLabel =
    user.roles.length > 0
      ? user.roles.map((r) => ROLE_LABELS[r as AdminRoleName] ?? r).join(", ")
      : null;
  const roleTeam = [roleLabel, user.team?.name].filter(Boolean).join(" · ");

  return (
    <div className="flex flex-col gap-6">
      <div>
        <h1 className="text-2xl font-semibold tracking-tight">Profil Saya</h1>
        <p className="text-sm text-muted-foreground">
          Lihat dan perbarui data profil serta tanda tangan Anda.
        </p>
      </div>

      <Card className="w-full max-w-2xl">
        <CardContent className="flex flex-col gap-6">
          {/* Header identitas: avatar + nama + peran·tim + NIP kanan. */}
          <div className="flex items-center gap-4">
            <Avatar size="lg">
              {photoPreviewUrl ? <AvatarImage src={photoPreviewUrl} alt="Foto profil" /> : null}
              <AvatarFallback>{initials(user.name)}</AvatarFallback>
            </Avatar>
            <div className="min-w-0 flex-1">
              <p className="truncate text-lg font-semibold">{user.name}</p>
              <p className="truncate text-sm text-muted-foreground">
                {roleTeam || "—"}
              </p>
            </div>
            <div className="text-right text-sm">
              <p className="text-muted-foreground">NIP</p>
              <p className="font-medium">{user.nip}</p>
            </div>
          </div>

          <Separator />

          <form id="profile-form" onSubmit={handleSave} noValidate>
            <div className="flex flex-col gap-4">
              {message ? (
                <p
                  className="rounded-lg border border-destructive/40 bg-destructive/10 px-3 py-2 text-sm text-destructive"
                  role="alert"
                  data-testid="profile-error"
                >
                  {message}
                </p>
              ) : null}

              <div className="flex flex-col">
                <DefinitionRow label="Nama" value={user.name} />
                <DefinitionRow label="NIP" value={user.nip} />
                <DefinitionRow label="Email" value={user.email} />
                <DefinitionRow label="Tim" value={user.team?.name ?? null} />

                {isEditing ? (
                  <>
                    <Field className="py-2">
                      <FieldLabel htmlFor="profile-phone" className="w-40 shrink-0 text-muted-foreground">
                        Telepon
                      </FieldLabel>
                      <Input
                        id="profile-phone"
                        name="phone"
                        type="tel"
                        value={phone}
                        onChange={(e) => setPhone(e.target.value)}
                        disabled={saving}
                        maxLength={20}
                      />
                      <FieldError errors={fieldErrors.phone?.map((m) => ({ message: m }))} />
                    </Field>
                    <Field className="py-2">
                      <FieldLabel htmlFor="profile-rank" className="w-40 shrink-0 text-muted-foreground">
                        Pangkat/Golongan
                      </FieldLabel>
                      <Input
                        id="profile-rank"
                        name="rank"
                        type="text"
                        value={rank}
                        onChange={(e) => setRank(e.target.value)}
                        disabled={saving}
                        maxLength={255}
                      />
                      <FieldError errors={fieldErrors.rank?.map((m) => ({ message: m }))} />
                    </Field>
                  </>
                ) : (
                  <>
                    <DefinitionRow label="Telepon" value={user.phone ?? null} />
                    <DefinitionRow label="Pangkat/Golongan" value={user.rank ?? null} />
                  </>
                )}
                <DefinitionRow label="Jabatan" value={user.position ?? null} />
              </div>
            </div>
          </form>

          <CardFooter className="flex flex-col gap-2 sm:flex-row sm:justify-end">
            {isEditing ? (
              <>
                <Button
                  type="button"
                  variant="outline"
                  className="w-full sm:w-auto"
                  disabled={saving}
                  onClick={cancelEditing}
                  data-testid="profile-cancel"
                >
                  Batal
                </Button>
                <Button
                  type="submit"
                  form="profile-form"
                  className="w-full sm:w-auto"
                  pending={saving}
                  data-testid="profile-save"
                >
                  Simpan Perubahan
                </Button>
              </>
            ) : (
              <Button
                type="button"
                className="w-full sm:w-auto"
                onClick={startEditing}
                data-testid="profile-edit-start"
              >
                <Pencil aria-hidden="true" className="size-4" />
                Perbarui Profil
              </Button>
            )}
          </CardFooter>
        </CardContent>
      </Card>
      <div className="grid w-full max-w-2xl gap-6 sm:grid-cols-2">
        <Card>
          <CardHeader>
            <CardTitle>Foto profil</CardTitle>
            <CardDescription>
              JPG/JPEG/PNG/WebP, maksimal 2MB. Tampil pada menu pengguna Anda.
            </CardDescription>
          </CardHeader>
          <CardContent>
            <div className="flex flex-col gap-4">
              {photoPreviewUrl ? (
                <img
                  src={photoPreviewUrl}
                  alt="Pratinjau foto profil"
                  className="size-24 rounded-full border object-cover"
                />
              ) : (
                <div className="flex size-24 items-center justify-center rounded-full border border-dashed text-sm text-muted-foreground">
                  Belum ada foto profil
                </div>
              )}

              <Field>
                <FieldLabel htmlFor="profile-photo-input">Unggah foto profil</FieldLabel>
                <FileInput
                  id="profile-photo-input"
                  accept="image/jpeg,image/png,image/webp"
                  placeholder="Pilih foto profil…"
                  inputLabel="Unggah foto profil"
                  onFileChange={(f) => void handlePhotoChange(f)}
                  disabled={photoUploading}
                  data-testid="photo-input"
                />
                <FieldError errors={photoErrors?.map((m) => ({ message: m }))} />
              </Field>

              {user.photo_url ? (
                <Button
                  type="button"
                  variant="outline"
                  className="w-full sm:w-auto"
                  pending={photoUploading}
                  onClick={() => void handlePhotoDelete()}
                  data-testid="profile-photo-delete"
                >
                  <Trash2 aria-hidden="true" className="size-4" />
                  Hapus foto profil
                </Button>
              ) : null}
            </div>
          </CardContent>
        </Card>

        <Card>
          <CardHeader>
            <CardTitle>Tanda tangan</CardTitle>
            <CardDescription>
              PNG/JPG/JPEG, maksimal 2MB dan 2000×2000px. Dipakai pada ekspor PDF.
            </CardDescription>
          </CardHeader>
          <CardContent>
            <div className="flex flex-col gap-4">
              {previewUrl ? (
                <img
                  src={previewUrl}
                  alt="Pratinjau tanda tangan"
                  className="h-24 w-auto rounded border bg-white object-contain p-2"
                />
              ) : (
                <div className="flex h-24 items-center justify-center rounded border border-dashed text-sm text-muted-foreground">
                  Belum ada tanda tangan
                </div>
              )}

              <Field>
                <FieldLabel htmlFor="profile-signature">Unggah tanda tangan</FieldLabel>
                <FileInput
                  id="profile-signature"
                  accept="image/png,image/jpeg,image/jpg"
                  placeholder="Pilih file tanda tangan…"
                  inputLabel="Unggah tanda tangan"
                  onFileChange={(f) => void handleFileChange(f)}
                  disabled={uploading}
                  data-testid="signature-input"
                />
                <FieldError errors={signatureErrors?.map((m) => ({ message: m }))} />
              </Field>

              {user.signature_url ? (
                <Button
                  type="button"
                  variant="outline"
                  className="w-full sm:w-auto"
                  pending={uploading}
                  onClick={() => void handleSignatureDelete()}
                  data-testid="profile-signature-delete"
                >
                  <Trash2 aria-hidden="true" className="size-4" />
                  Hapus tanda tangan
                </Button>
              ) : null}
            </div>
          </CardContent>
        </Card>
      </div>
    </div>
  );
}
