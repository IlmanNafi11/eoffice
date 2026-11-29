/**
 * Modul API domain Organization Management (modul organization-management).
 *
 * Kontrak `postman/specs/openapi.yaml` tag `Organization` — bagian field/picker
 * (plan Task 6) dan team CRUD (plan Task 10):
 * - `GET/PUT /admin/organization/field` — singleton bidang, gate
 *   `permission:organization.manage`.
 * - `GET/POST/PUT/DELETE /admin/organization/teams` — CRUD tim soft delete.
 * - `GET /users` — picker user (op lama, dipakai ulang; admin melihat user
 *   tanpa tim sejak Task 4 backend).
 *
 * Disiplin envelope: SEMUA op lewat envelope `{data}` — `requireData`
 * (envelope tanpa `data` = bug backend, gagal-nyata).
 */
import { api, requireData } from "@/api/client";
import { listUsers } from "@/api/admin";
import {
  CreateTeamInput,
  FieldResource,
  PickerUser,
  TeamDetailResource,
  TeamListResource,
  TeamMemberResource,
  UpdateFieldInput,
  TeamSortQuery,
  UpdateTeamInput,
} from "@/api/types";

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
 * menyaring bidang; kandidat tanpa tim hanya muncul bagi pemegang
 * `organization.manage`. `q` mencari nama/NIP (server-side, case-insensitive);
 * `limit` membatasi baris (server clamp 1..100, default 100).
 */
export async function listAssignableUsers(
  fieldId?: number,
  search?: string,
): Promise<PickerUser[]> {
  const params: Record<string, unknown> = { limit: 100 };
  if (fieldId !== undefined) params.field_id = fieldId;
  if (search !== undefined && search !== "") params.q = search;

  const res = await api.get<PickerUser[]>("/users", { params });
  return requireData(res.data, "listAssignableUsers");
}

/**
 * GET /admin/organization/teams — daftar tim hidup (soft-deleted tidak
 * muncul) dengan `leader_name` + `members_count`.
 */
export async function listOrganizationTeams(query: TeamSortQuery = {}): Promise<TeamListResource[]> {
  const params: Record<string, unknown> = {};
  if (query.sort !== undefined) params.sort = query.sort;
  if (query.direction !== undefined) params.direction = query.direction;
  const res = await api.get<TeamListResource[]>(
    "/admin/organization/teams",
    Object.keys(params).length > 0 ? { params } : {},
  );
  return requireData(res.data, "listOrganizationTeams");
}

/**
 * POST /admin/organization/teams — body `{name, leader_id?}`; server yang
 * mem-bind `field_id` singleton dan memindahkan leader terpilih ke tim baru.
 */
export async function createTeam(input: CreateTeamInput): Promise<TeamListResource> {
  const res = await api.post<TeamListResource>("/admin/organization/teams", input);
  return requireData(res.data, "createTeam");
}

/**
 * PUT /admin/organization/teams/{id} — rename + pindah ketua lintas tim
 * (server yang memindahkan; konfirmasi UI dilakukan sebelum submit).
 */
export async function updateTeam(id: number, input: UpdateTeamInput): Promise<TeamListResource> {
  const res = await api.put<TeamListResource>(`/admin/organization/teams/${id}`, input);
  return requireData(res.data, "updateTeam");
}

/** DELETE /admin/organization/teams/{id} — soft delete; resolve tanpa data. */
export async function deleteTeam(id: number): Promise<void> {
  await api.del(`/admin/organization/teams/${id}`);
}

/** GET /admin/organization/teams/{id} — header tim + `members[]` dalam satu fetch. */
export async function getTeam(id: number, query: TeamSortQuery = {}): Promise<TeamDetailResource> {
  const params: Record<string, unknown> = {};
  if (query.sort !== undefined) params.sort = query.sort;
  if (query.direction !== undefined) params.direction = query.direction;
  const res = await api.get<TeamDetailResource>(
    `/admin/organization/teams/${id}`,
    Object.keys(params).length > 0 ? { params } : {},
  );
  return requireData(res.data, "getTeam");
}

/** GET /admin/organization/teams/{id}/members — baris anggota + `is_leader`. */
export async function listTeamMembers(id: number, query: TeamSortQuery = {}): Promise<TeamMemberResource[]> {
  const params: Record<string, unknown> = {};
  if (query.sort !== undefined) params.sort = query.sort;
  if (query.direction !== undefined) params.direction = query.direction;
  const res = await api.get<TeamMemberResource[]>(
    `/admin/organization/teams/${id}/members`,
    Object.keys(params).length > 0 ? { params } : {},
  );
  return requireData(res.data, "listTeamMembers");
}

/**
 * POST /admin/organization/teams/{id}/members — bulk add/move
 * (`{user_ids}`); server memindahkan user dari tim lama dan mengembalikan
 * daftar anggota terbaru.
 */
export async function assignTeamMembers(id: number, userIds: number[]): Promise<TeamMemberResource[]> {
  const res = await api.post<TeamMemberResource[]>(`/admin/organization/teams/${id}/members`, {
    user_ids: userIds,
  });
  return requireData(res.data, "assignTeamMembers");
}

/** DELETE /admin/organization/teams/{id}/members/{userId} — resolve tanpa data. */
export async function removeTeamMember(id: number, userId: number): Promise<void> {
  await api.del(`/admin/organization/teams/${id}/members/${userId}`);
}

/**
 * Saran jabatan untuk datalist UserFormPage (plan Task 13): turunan
 * `listUsers({per_page:100})`, di-dedupe + sort di klien. Teks bebas tetap
 * sah — saran hanya bantu ketik.
 */
export async function listPositionSuggestions(): Promise<string[]> {
  const { users } = await listUsers({ per_page: 100 });
  return [...new Set(users.map((u) => u.position).filter((p): p is string => Boolean(p)))].sort((a, b) =>
    a.localeCompare(b),
  );
}
