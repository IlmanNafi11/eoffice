/**
 * ProfilePage — lihat/edit profil + unggah foto & tanda tangan (frontend-phase1 + profile-photo T8).
 *
 * - GET /profile sudah tercakup oleh `fetchMe` saat shell mount; halaman ini
 *   menampilkan `user` dari Redux dan mengirim PUT /profile untuk field
 *   phone/position/rank. Sukses → `setUser` agar sidebar/header ikut segar.
 * - Upload foto profil & signature memakai `FormData` (multipart) via API
 *   profile; preview keduanya ber-otorisasi (bearer), bukan `<img src>` polos.
 * - Error 422 dari backend ditampilkan per-field via seam `toUiError` (T7b);
 *   sukses → toast, gagal non-validation → toast + banner inline tetap.
 */
import { useCallback, useEffect, useRef, useState } from "react";
import type { FormEvent } from "react";
import { Loader2 } from "lucide-react";
import { toast } from "sonner";
import { toUiError, fieldErrorsByKey } from "@/lib/ui-errors";
import { SIGNATURE_RULE, PROFILE_PHOTO_RULE, validateUploads } from "@/lib/upload-validate";

import { Button } from "@/components/ui/button";
import {
  Card,
  CardContent,
  CardDescription,
  CardHeader,
  CardTitle,
} from "@/components/ui/card";
import { Field, FieldError, FieldLabel } from "@/components/ui/field";
import { Input } from "@/components/ui/input";
import { FileInput } from "@/components/ui/file-input";
import {
  uploadSignature,
  updateProfile,
  fetchSignatureObjectUrl,
  uploadProfilePhoto,
  deleteProfilePhoto,
} from "@/api/profile";
import { useAuthorizedImageObjectUrl } from "@/lib/use-authorized-image-object-url";
import { setUser, selectUser } from "@/store/authSlice";
import { useAppDispatch, useAppSelector } from "@/store/hooks";

export function ProfilePage() {
  const dispatch = useAppDispatch();
  const user = useAppSelector(selectUser);

  const [phone, setPhone] = useState(user?.phone ?? "");
  const [position, setPosition] = useState(user?.position ?? "");
  const [rank, setRank] = useState(user?.rank ?? "");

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
  // Sinkronkan form saat user terisi/berubah (mis. setelah rehidrasi).
  useEffect(() => {
    if (!user) return;
    setPhone(user.phone ?? "");
    setPosition(user.position ?? "");
    setRank(user.rank ?? "");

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
  }, [user?.id, setAndTrackPreviewUrl]);

  async function handleSave(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (saving || !user) return;

    setSaving(true);
    setFieldErrors({});
    setMessage(null);

    try {
      const result = await updateProfile({
        phone: phone.trim() === "" ? null : phone.trim(),
        position: position.trim() === "" ? null : position.trim(),
        rank: rank.trim() === "" ? null : rank.trim(),
      });
      // `message` milik envelope toast — jangan bocor ke cache `auth.user`.
      const { message: _message, ...profile } = result;
      dispatch(setUser(profile));
      // Sukses → toast saja; elemen inline role="status" sukses dihapus (S8).
      toast.success(result.message);
    } catch (err) {
      const ui = toUiError(err);
      if (ui.fields && Object.keys(ui.fields).length > 0) {
        const byKey = fieldErrorsByKey(ui.fields);
        setFieldErrors(
          Object.fromEntries(
            Object.entries(byKey).map(([field, m]) => [field, [m]]),
          ),
        );
      } else {
        setMessage(ui.message);
      }
      // Selalu terlihat: 422 dengan kunci field yang tak dirender halaman
      // tidak boleh gagal senyap (ship#14 F4) — banner inline tetap dirender.
      toast.error(ui.message);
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
      dispatch(
        setUser({
          ...user,
          signature_url: result.signature_url,
        }),
      );
      // Sukses → toast saja (S8).
      toast.success(result.message);
    } catch (err) {
      const ui = toUiError(err);
      if (ui.fields && Object.keys(ui.fields).length > 0) {
        const byKey = fieldErrorsByKey(ui.fields);
        setFieldErrors(
          Object.fromEntries(
            Object.entries(byKey).map(([field, m]) => [field, [m]]),
          ),
        );
      } else {
        setMessage(ui.message);
      }
      // Selalu terlihat — kunci field yang tak punya <FieldError> di halaman
      // tidak boleh gagal senyap (ship#14 F4).
      toast.error(ui.message);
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
      dispatch(setUser({ ...user, photo_url: result.photo_url }));
      toast.success(result.message);
    } catch (err) {
      const ui = toUiError(err);
      if (ui.fields && Object.keys(ui.fields).length > 0) {
        setFieldErrors(
          Object.fromEntries(
            Object.entries(fieldErrorsByKey(ui.fields)).map(([field, m]) => [field, [m]]),
          ),
        );
      } else {
        setMessage(ui.message);
      }
      toast.error(ui.message);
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
      dispatch(setUser({ ...user, photo_url: result.photo_url }));
      toast.success(result.message);
    } catch (err) {
      const ui = toUiError(err);
      setMessage(ui.message);
      toast.error(ui.message);
    } finally {
      setPhotoUploading(false);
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

  return (
    <div className="flex flex-col gap-6">
      <div>
        <h1 className="text-2xl font-semibold tracking-tight">Profil Saya</h1>
        <p className="text-sm text-muted-foreground">
          Lihat dan perbarui data profil serta tanda tangan Anda.
        </p>
      </div>

      <Card className="w-full max-w-2xl">
        <CardHeader>
          <CardTitle>Data diri</CardTitle>
          <CardDescription>
            Nama, NIP, dan email dikelola oleh admin.
          </CardDescription>
        </CardHeader>
        <CardContent>
          <div className="mb-4 grid gap-2 text-sm">
            <div className="flex justify-between gap-4">
              <span className="text-muted-foreground">Nama</span>
              <span className="font-medium">{user.name}</span>
            </div>
            <div className="flex justify-between gap-4">
              <span className="text-muted-foreground">NIP</span>
              <span className="font-medium">{user.nip}</span>
            </div>
            <div className="flex justify-between gap-4">
              <span className="text-muted-foreground">Email</span>
              <span className="font-medium">{user.email}</span>
            </div>
            {user.team ? (
              <div className="flex justify-between gap-4">
                <span className="text-muted-foreground">Tim</span>
                <span className="font-medium">{user.team.name}</span>
              </div>
            ) : null}
          </div>

          <form onSubmit={handleSave} noValidate>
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

              <Field>
                <FieldLabel htmlFor="profile-phone">Telepon</FieldLabel>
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

              <Field>
                <FieldLabel htmlFor="profile-position">Jabatan</FieldLabel>
                <Input
                  id="profile-position"
                  name="position"
                  type="text"
                  value={position}
                  onChange={(e) => setPosition(e.target.value)}
                  disabled={saving}
                  maxLength={255}
                />
                <FieldError errors={fieldErrors.position?.map((m) => ({ message: m }))} />
              </Field>

              <Field>
                <FieldLabel htmlFor="profile-rank">Pangkat/Golongan</FieldLabel>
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

              <Button
                type="submit"
                className="w-full sm:w-auto"
                pending={saving}
                data-testid="profile-save"
              >
                Simpan profil
              </Button>
            </div>
          </form>
        </CardContent>
      </Card>

      <Card className="w-full max-w-2xl">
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
                Hapus foto profil
              </Button>
            ) : null}
          </div>
        </CardContent>
      </Card>

      <Card className="w-full max-w-2xl">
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

            {/* Upload berjalan = FileInput & field disabled; progres tampil
                sebagai toast (manual spinner inline dihapus — S8). */}
          </div>
        </CardContent>
      </Card>
    </div>
  );
}