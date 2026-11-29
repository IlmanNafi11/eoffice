/**
 * Test unit modul `@/api/organization` (modul organization-management).
 * Mengunci kontrak 3 operasi aktif saat ini (field show/update, picker
 * `GET /users`): bentuk payload JSON, params query, dan pemetaan envelope.
 */
import { beforeEach, describe, expect, it } from "vitest";
import { AxiosError, AxiosHeaders } from "axios";
import type { AxiosResponse, InternalAxiosRequestConfig } from "axios";
import { getField, listAssignableUsers, updateField } from "@/api/organization";
import * as organizationApi from "@/api/organization";
import { httpClient, setAuthToken } from "@/api/client";
import type { FieldResource } from "@/api/types";

type Recorded = {
  method?: string;
  url?: string;
  headers: AxiosHeaders;
  params?: unknown;
  data?: unknown;
};

const queue: Array<{ status: number; body: unknown }> = [];
const requests: Recorded[] = [];

function fakeAdapter(config: InternalAxiosRequestConfig) {
  requests.push({
    method: config.method,
    url: config.url,
    headers: AxiosHeaders.from(config.headers),
    params: config.params,
    data: config.data,
  });
  const next = queue.shift();
  if (!next) throw new Error("fakeAdapter: no queued response");
  const response = {
    status: next.status,
    statusText: next.status === 200 ? "OK" : "Error",
    data: next.body,
    headers: {},
    config,
  } as AxiosResponse;
  if (next.status >= 200 && next.status < 300) return Promise.resolve(response);
  return Promise.reject(
    new AxiosError("Request failed", AxiosError.ERR_BAD_REQUEST, config, {}, response),
  );
}

beforeEach(() => {
  queue.length = 0;
  requests.length = 0;
  window.localStorage.clear();
  setAuthToken(null);
  httpClient.defaults.adapter = fakeAdapter;
});

const ok = (body: unknown) => queue.push({ status: 200, body });

const fieldResource: FieldResource = {
  id: 1,
  name: "Bidang Aplikasi Dan Informatika",
  head_id: 12,
  head: { id: 12, name: "Kepala Bidang" },
  teams_count: 3,
};

// Body JSON yang tiba di adapter: axios sudah serialize ke string.
function jsonBody(i = 0): unknown {
  const raw = requests[i]?.data;
  return typeof raw === "string" ? (JSON.parse(raw) as unknown) : raw;
}

describe("api/organization — field singleton", () => {
  it("getField membaca envelope {data} dari GET /admin/organization/field", async () => {
    ok({ success: true, data: fieldResource, message: null });

    const out = await getField();

    expect(requests[0]?.method).toBe("get");
    expect(requests[0]?.url).toBe("/admin/organization/field");
    expect(out).toEqual(fieldResource);
  });

  it("getField tanpa data melempar (requireData — bug backend, bukan null diam)", async () => {
    ok({ success: true, message: null });

    await expect(getField()).rejects.toThrow("getField");
  });

  it("updateField mengirim PUT dengan body persis dan membaca resource balik", async () => {
    ok({ success: true, data: fieldResource, message: "Bidang berhasil diperbarui." });

    const out = await updateField({ name: "Bidang Aplikasi Dan Informatika", head_id: 12 });

    expect(requests[0]?.method).toBe("put");
    expect(requests[0]?.url).toBe("/admin/organization/field");
    expect(jsonBody()).toEqual({ name: "Bidang Aplikasi Dan Informatika", head_id: 12 });
    expect(out).toEqual(fieldResource);
  });

  it("updateField mengirim head_id null apa adanya (kosongkan kepala bidang)", async () => {
    ok({ success: true, data: { ...fieldResource, head_id: null, head: null }, message: null });

    await updateField({ name: "Bidang Aplikasi Dan Informatika", head_id: null });

    expect(jsonBody()).toEqual({ name: "Bidang Aplikasi Dan Informatika", head_id: null });
  });
});

describe("api/organization — picker user", () => {
  it("listAssignableUsers selalu kirim limit dan meneruskan q bila diisi", async () => {
    ok({
      success: true,
      data: [
        { id: 12, name: "Kepala Bidang", nip: "198001012023011001", team: null },
      ],
      message: null,
    });

    const out = await listAssignableUsers(undefined, "siti");

    expect(requests[0]?.method).toBe("get");
    expect(requests[0]?.url).toBe("/users");
    expect(requests[0]?.params).toEqual({ limit: 100, q: "siti" });
    expect(out).toEqual([
      { id: 12, name: "Kepala Bidang", nip: "198001012023011001", team: null },
    ]);
  });

  it("listAssignableUsers tanpa q hanya kirim limit", async () => {
    ok({ success: true, data: [], message: null });

    await listAssignableUsers(3);

    expect(requests[0]?.params).toEqual({ limit: 100, field_id: 3 });
  });

  it("listAssignableUsers tanpa data melempar (requireData)", async () => {
    ok({ success: true, message: null });

    await expect(listAssignableUsers()).rejects.toThrow("listAssignableUsers");
  });
});

describe("api/organization — team CRUD", () => {
  it("listOrganizationTeams membaca envelope {data}", async () => {
    ok({ success: true, data: [{ id: 3, name: "Tim Aplikasi", leader_id: null, field_id: 1, members_count: 2 }], message: null });

    const out = await organizationApi.listOrganizationTeams();

    expect(requests[0]?.method).toBe("get");
    expect(requests[0]?.url).toBe("/admin/organization/teams");
    expect(out).toHaveLength(1);
  });

  it("listOrganizationTeams meneruskan sort/direction bila terisi dan tidak mengirim saat undefined", async () => {
    ok({ success: true, data: [], message: null });
    ok({ success: true, data: [], message: null });

    await organizationApi.listOrganizationTeams({ sort: "name", direction: "desc" });
    expect(requests[0]?.params).toEqual({ sort: "name", direction: "desc" });

    await organizationApi.listOrganizationTeams({ sort: undefined, direction: undefined });
    expect(requests[1]?.params).toBeUndefined();
  });

  it("createTeam mengirim POST dengan body persis", async () => {
    ok({ success: true, data: { id: 4, name: "Tim Baru", leader_id: 12, field_id: 1 }, message: null });

    await organizationApi.createTeam({ name: "Tim Baru", leader_id: 12 });

    expect(requests[0]?.method).toBe("post");
    expect(requests[0]?.url).toBe("/admin/organization/teams");
    expect(jsonBody()).toEqual({ name: "Tim Baru", leader_id: 12 });
  });

  it("deleteTeam melakukan DELETE tanpa mengharapkan data", async () => {
    queue.push({ status: 204, body: null });

    await expect(organizationApi.deleteTeam(4)).resolves.toBeUndefined();

    expect(requests[0]?.method).toBe("delete");
    expect(requests[0]?.url).toBe("/admin/organization/teams/4");
  });

  it("updateTeam mengirim PUT dengan body persis dan membaca resource balik", async () => {
    ok({ success: true, data: { id: 3, name: "Tim Aplikasi", leader_id: 13, field_id: 1 }, message: null });

    const out = await organizationApi.updateTeam(3, { name: "Tim Aplikasi", leader_id: 13 });

    expect(requests[0]?.method).toBe("put");
    expect(requests[0]?.url).toBe("/admin/organization/teams/3");
    expect(jsonBody()).toEqual({ name: "Tim Aplikasi", leader_id: 13 });
    expect(out.leader_id).toBe(13);
  });
});

describe("api/organization — keanggotaan tim", () => {
  it("getTeam membaca envelope {data} detail tim", async () => {
    ok({
      success: true,
      data: { id: 3, name: "Tim Aplikasi", field_id: 1, leader_id: 12, members_count: 2, members: [] },
      message: null,
    });

    const out = await organizationApi.getTeam(3);

    expect(requests[0]?.method).toBe("get");
    expect(requests[0]?.url).toBe("/admin/organization/teams/3");
    expect(out.name).toBe("Tim Aplikasi");
  });

  it("getTeam dan listTeamMembers meneruskan sort/direction ke endpoint tim", async () => {
    ok({ success: true, data: { id: 3, name: "Tim Aplikasi", field_id: 1, leader_id: 12, members_count: 2, members: [] }, message: null });
    ok({ success: true, data: [], message: null });

    await organizationApi.getTeam(3, { sort: "name", direction: "desc" });
    expect(requests[0]?.url).toBe("/admin/organization/teams/3");
    expect(requests[0]?.params).toEqual({ sort: "name", direction: "desc" });

    await organizationApi.listTeamMembers(3, { sort: "name", direction: "asc" });
    expect(requests[1]?.url).toBe("/admin/organization/teams/3/members");
    expect(requests[1]?.params).toEqual({ sort: "name", direction: "asc" });
  });

  it("listTeamMembers membaca envelope {data}", async () => {
    ok({ success: true, data: [{ id: 12, name: "Sari Dewi", nip: null, position: null, team_id: 3, is_leader: true }], message: null });

    const out = await organizationApi.listTeamMembers(3);

    expect(requests[0]?.url).toBe("/admin/organization/teams/3/members");
    expect(out).toHaveLength(1);
  });

  it("assignTeamMembers mengirim POST {user_ids:[2,3]} dan membaca anggota baru", async () => {
    ok({ success: true, data: [], message: null });

    const out = await organizationApi.assignTeamMembers(3, [2, 3]);

    expect(requests[0]?.method).toBe("post");
    expect(requests[0]?.url).toBe("/admin/organization/teams/3/members");
    expect(jsonBody()).toEqual({ user_ids: [2, 3] });
    expect(out).toEqual([]);
  });

  it("removeTeamMember melakukan DELETE dan resolve tanpa data", async () => {
    queue.push({ status: 204, body: null });

    await expect(organizationApi.removeTeamMember(3, 12)).resolves.toBeUndefined();

    expect(requests[0]?.method).toBe("delete");
    expect(requests[0]?.url).toBe("/admin/organization/teams/3/members/12");
  });
});
