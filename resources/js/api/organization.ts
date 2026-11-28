/**
 * Modul API domain Organization Management (modul organization-management).
 *
 * Kontrak `postman/specs/openapi.yaml` tag `Organization` — bagian field/picker
 * (plan Task 6; bagian team menyusul di Task 10):
 * - `GET/PUT /admin/organization/field` — singleton bidang, gate
 *   `permission:organization.manage`.
 * - `GET /users` — picker user (op lama, dipakai ulang; admin melihat user
 *   tanpa tim sejak Task 4 backend).
 *
 * Disiplin envelope: SEMUA op lewat envelope `{data}` — `requireData`
 * (envelope tanpa `data` = bug backend, gagal-nyata).
 */
import { api, requireData } from "@/api/client";
import { FieldResource, PickerUser, UpdateFieldInput } from "@/api/types";

/**
 * GET /admin/organization/field — singleton bidang; 404 "Bidang tidak
 * ditemukan." bila row fields kosong.
 */
export async function getField(): Promise<FieldResource> {
  const res = await api.get<FieldResource>("/admin/organization/field");
  return requireData(res.data, "getField");
}

/**
 * PUT /admin/organization/field — body `{name, head_id}`; `head_id` null
 * mengosongkan kepala bidang.
 */
export async function updateField(input: UpdateFieldInput): Promise<FieldResource> {
  const res = await api.put<FieldResource>("/admin/organization/field", input);
  return requireData(res.data, "updateField");
}

/**
 * GET /users — picker user (lean: id/name/nip/team). Untuk admin, `?field_id`
 * menyaring bidang; tanpa params admin melihat semua user aktif termasuk yang
 * tanpa tim (kandidat kepala bidang/ketua tim).
 */
export async function listAssignableUsers(fieldId?: number): Promise<PickerUser[]> {
  const params: Record<string, unknown> = {};
  if (fieldId !== undefined) params.field_id = fieldId;

  const res = await api.get<PickerUser[]>("/users", Object.keys(params).length > 0 ? { params } : {});
  return requireData(res.data, "listAssignableUsers");
}
