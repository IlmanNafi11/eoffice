/**
 * FieldPage — Halaman Bidang (modul organization-management, plan Task 6).
 *
 * Alur (SPEC.md §6 + plan Task 6):
 * - mount → `getField` (singleton bidang) + `listAssignableUsers` (picker;
 *   admin melihat user tanpa tim — kandidat kepala bidang);
 * - kartu: nama bidang (input) + kepala bidang (Combobox nullable) + satu
 *   tombol "Simpan";
 * - simpan → `updateField({ name, head_id })` dengan draft terkini, lalu
 *   refetch resource agar tampilan ikut berubah;
 * - error 4xx → toast pesan server via `toUiError` (pola ui-feedback);
 * - gate `organization.manage` → kontrol + tombol Simpan disabled bila
 *   dipangkas (route sudah digate server-side; UI hanya meredam).
 */
import { useEffect, useState } from "react";
import { Save } from "lucide-react";
import { toast } from "sonner";

import { Button } from "@/components/ui/button";
import {
  Card,
  CardContent,
  CardDescription,
  CardHeader,
  CardTitle,
} from "@/components/ui/card";
import { Combobox, type ComboboxItem } from "@/components/ui/combobox";
import { Field, FieldLabel } from "@/components/ui/field";
import { Input } from "@/components/ui/input";
import { Skeleton } from "@/components/ui/skeleton";
import { getField, listAssignableUsers, updateField } from "@/api/organization";
import type { FieldResource, PickerUser } from "@/api/types";
import { toUiError } from "@/lib/ui-errors";
import { can } from "@/lib/permissions";
import { selectUser } from "@/store/authSlice";
import { useAppSelector } from "@/store/hooks";

/** Draft lokal: nama + kepala bidang (null = kosongkan). */
interface FieldDraft {
  name: string;
  head_id: number | null;
}

function toPickerItems(users: PickerUser[]): ComboboxItem[] {
  return users.map((user) => ({ value: String(user.id), label: user.name, hint: user.nip ?? undefined }));
}

export function FieldPage() {
  const user = useAppSelector(selectUser);
  const editable = can(user, "organization.manage");

  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [field, setField] = useState<FieldResource | null>(null);
  const [users, setUsers] = useState<PickerUser[]>([]);
  const [draft, setDraft] = useState<FieldDraft>({ name: "", head_id: null });

  const [userSearch, setUserSearch] = useState("");

  useEffect(() => {
    let active = true;
    (async () => {
      try {
        const fieldData = await getField();
        if (!active) return;
        setField(fieldData);
        setDraft({ name: fieldData.name, head_id: fieldData.head_id });
      } catch (error) {
        if (active) toast.error(toUiError(error).message);
      } finally {
        if (active) setLoading(false);
      }
    })();
    return () => {
      active = false;
    };
  }, []);

  // Picker candidates are fetched server-side: the payload is capped, so the
  // search box drives `q` instead of filtering a locally complete list.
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

  const save = async () => {
    setSaving(true);
    try {
      await updateField({ name: draft.name, head_id: draft.head_id });
      const fresh = await getField();
      setField(fresh);
      setDraft({ name: fresh.name, head_id: fresh.head_id });
      toast.success("Bidang berhasil diperbarui.");
    } catch (error) {
      toast.error(toUiError(error).message);
    } finally {
      setSaving(false);
    }
  };

  if (loading) {
    return (
      <div className="space-y-4 p-4">
        <Skeleton className="h-8 w-64" />
        <Skeleton className="h-40 w-full" />
      </div>
    );
  }

  if (!field) {
    return <div className="p-4 text-muted-foreground">Bidang tidak ditemukan.</div>;
  }

  return (
    <div className="space-y-4 p-4">
      <h1 className="text-2xl font-semibold">Bidang</h1>
      <Card>
        <CardHeader>
          <CardTitle>Profil Bidang</CardTitle>
          <CardDescription>
            Nama bidang dan kepala bidang. Kepala bidang boleh berasal dari user
            tanpa tim.
          </CardDescription>
        </CardHeader>
        <CardContent>
          <div className="max-w-md space-y-4">
            <Field data-invalid={false}>
              <FieldLabel htmlFor="field-name">Nama Bidang</FieldLabel>
              <Input
                id="field-name"
                value={draft.name}
                onChange={(e) => setDraft((d) => ({ ...d, name: e.target.value }))}
                disabled={!editable}
              />
            </Field>
            <Field>
              <FieldLabel>Kepala Bidang</FieldLabel>
              <Combobox
                aria-label="Kepala Bidang"
                items={toPickerItems(users)}
                value={draft.head_id === null ? null : String(draft.head_id)}
                onValueChange={(value) =>
                  setDraft((d) => ({ ...d, head_id: value === null ? null : Number(value) }))
                }
                placeholder="Pilih kepala bidang"
                searchPlaceholder="Cari pengguna…"
                onSearchChange={setUserSearch}
                disabled={!editable}
              />
            </Field>
            {editable && (
              <Button onClick={save} disabled={saving}>
                <Save />
                Simpan
              </Button>
            )}
          </div>
        </CardContent>
      </Card>
    </div>
  );
}
