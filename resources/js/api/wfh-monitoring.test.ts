/**
 * Test unit modul `@/api/wfh-monitoring` (modul wfh-monitoring).
 * Mengunci kontrak 4 operasi `openapi.yaml` tag `WFH Monitoring` +
 * `exportTeamWfhPdf` (tag `WFH Reports`): params query opsional hanya bila
 * terisi, pemetaan envelope `ApiResponse::paginated` → `{ reports, meta }`
 * (pola a78e547), dan blob PDF yang bypass unwrap interceptor.
 */
import { describe, it, expect, beforeEach } from "vitest";
import { AxiosError, AxiosHeaders } from "axios";
import type { AxiosResponse, InternalAxiosRequestConfig } from "axios";
import {
  getWfhMonitoring,
  adminListWfhReports,
  exportTeamWfhPdf,
  remindWfhUsers,
  getMonitoringTeamDetail,
} from "@/api/wfh-monitoring";
import { httpClient, setAuthToken } from "@/api/client";
import type {
  ListAdminReportsQuery,
  MonitoringUser,
  WfhReport,
} from "@/api/types";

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

const staffB: MonitoringUser = {
  id: 9,
  name: "Sari Dewi",
  team_id: null,
  team: null,
};

const reportRow: WfhReport = {
  id: 21,
  user_id: 7,
  report_date: "2026-07-15",
  status: "approved",
  user: {
    id: 7,
    name: "Budi Santoso",
    nip: "198005052005011003",
    position: "Pranata Komputer",
    rank: "III/c",
  },
};

describe("api/wfh-monitoring — getWfhMonitoring (board)", () => {
  it("mengirim query {date, team_id, field_id} hanya bila terisi dan melepas envelope data", async () => {
    ok({
      success: true,
      data: {
        date: "2026-07-15",
        team_id: 3,
        field_id: null,
        no_report: [staffB],
        teams: [{ id: 3, name: "Tim Aplikasi Informatika", member_count: 9, submitted: 7, not_submitted: 2 }],
        stats: { total_members: 9, compliant: 7, non_compliant: 2, not_checked_in: 3 },
        trend: [{ date: "2026-07-15", count: 7 }],
        trend_delta: 12.5,
        attention_total: 2,
      },
      message: null,
      meta: null,
    });

    const out = await getWfhMonitoring({ date: "2026-07-15", team_id: 3 });

    expect(requests[0]?.method).toBe("get");
    expect(requests[0]?.url).toBe("/admin/wfh/monitoring");
    expect(requests[0]?.params).toEqual({ date: "2026-07-15", team_id: 3 });
    expect(out.date).toBe("2026-07-15");
    expect(out.team_id).toBe(3);
    expect(out.field_id).toBeNull();
    expect(out.no_report).toEqual([staffB]);
    // Ship review #39 (test-engineer Info): pin the enriched fields at the
    // client layer too — a fixture missing one of them must turn red here,
    // not only in the slice tests with a mocked API.
    expect(out.teams).toHaveLength(1);
    expect(out.stats.not_checked_in).toBe(3);
    expect(out.trend).toEqual([{ date: "2026-07-15", count: 7 }]);
    expect(out.trend_delta).toBe(12.5);
    expect(out.attention_total).toBe(2);
  });

  it("tanpa query mengirim tanpa params; envelope tanpa data dianggap bug dan gagal", async () => {
    ok({ success: true, data: null, message: null, meta: null });

    await expect(getWfhMonitoring()).rejects.toThrow("getWfhMonitoring");
    expect(requests[0]?.params).toBeUndefined();
    expect(requests[0]?.url).toBe("/admin/wfh/monitoring");
  });

  it("properti query undefined tidak dikirim sama sekali", async () => {
    ok({
      success: true,
      data: {
        date: "2026-07-15",
        team_id: null,
        field_id: 1,
        no_report: [],
      },
      message: null,
      meta: null,
    });

    await getWfhMonitoring({ date: "2026-07-15" });

    expect(requests[0]?.params).toEqual({ date: "2026-07-15" });
    expect(Object.keys(requests[0]?.params ?? {})).not.toContain("team_id");
  });
});

describe("api/wfh-monitoring — adminListWfhReports (envelope paginated)", () => {
  it("meneruskan semua filter terisi dan memetakan envelope → { reports, meta }", async () => {
    ok({
      success: true,
      data: [reportRow],
      message: null,
      meta: { current_page: 2, last_page: 5, per_page: 15, total: 71 },
    });

    const query: ListAdminReportsQuery = {
      per_page: 15,
      page: 2,
      status: "approved",
      team_id: 3,
      date_from: "2026-07-01",
      date_to: "2026-07-15",
    };
    const out = await adminListWfhReports(query);

    expect(requests[0]?.method).toBe("get");
    expect(requests[0]?.url).toBe("/admin/wfh/reports");
    expect(requests[0]?.params).toEqual(query);
    expect(out.reports).toEqual([reportRow]);
    expect(out.meta).toEqual({
      current_page: 2,
      last_page: 5,
      per_page: 15,
      total: 71,
    });
  });

  it("envelope tanpa meta → meta default aman (total 0, current_page 1)", async () => {
    ok({ success: true, data: [], message: null, meta: null });

    const out = await adminListWfhReports({ page: 1 });

    expect(out.reports).toEqual([]);
    expect(out.meta).toEqual({
      current_page: 1,
      last_page: 1,
      per_page: undefined,
      total: 0,
    });
  });

  it("per_page default (tidak di-set) tidak dikirim sebagai params", async () => {
    ok({ success: true, data: [], message: null, meta: null });

    await adminListWfhReports();

    expect(requests[0]?.params).toBeUndefined();
  });

  it("meneruskan sort/direction bila terisi dan tidak mengirim saat undefined", async () => {
    ok({ success: true, data: [], message: null, meta: null });
    ok({ success: true, data: [], message: null, meta: null });

    await adminListWfhReports({ sort: "status", direction: "desc" });
    expect(requests[0]?.params).toEqual({ sort: "status", direction: "desc" });

    await adminListWfhReports({ sort: undefined, direction: undefined });
    expect(requests[1]?.params).toBeUndefined();
  });

  it("query dengan properti undefined tidak menyertakan key kosong", async () => {
    ok({ success: true, data: [], message: null, meta: null });

    await adminListWfhReports({ status: undefined, date: "2026-08-10" });

    expect(requests[0]?.params).toEqual({ date: "2026-08-10" });
  });
});

describe("api/wfh-monitoring — remindWfhUsers (POST envelope)", () => {
  it("POST /admin/wfh/remind mengirim body {user_ids, date} dan melepas envelope → {sent}", async () => {
    ok({ success: true, data: { sent: 2 }, message: null, meta: null });

    const out = await remindWfhUsers({ user_ids: [3, 9], date: "2026-11-28" });

    expect(requests[0]?.method).toBe("post");
    expect(requests[0]?.url).toBe("/admin/wfh/remind");
    expect(JSON.parse(requests[0]?.data as string)).toEqual({
      user_ids: [3, 9],
      date: "2026-11-28",
    });
    expect(out).toEqual({ sent: 2 });
  });

  it("tanpa date body tidak memuat key date sama sekali", async () => {
    ok({ success: true, data: { sent: 1 }, message: null, meta: null });

    const out = await remindWfhUsers({ user_ids: [3] });

    const body = JSON.parse(requests[0]?.data as string) as Record<string, unknown>;
    expect(body).toEqual({ user_ids: [3] });
    expect(Object.keys(body)).not.toContain("date");
    expect(out).toEqual({ sent: 1 });
  });
});

describe("api/wfh-monitoring — exportTeamWfhPdf (blob bypass unwrap)", () => {
  it("GET /admin/wfh/teams/{team}/pdf dengan responseType blob, bytes apa adunya", async () => {
    const pdf = new Blob(["%PDF-1.7 fake"], { type: "application/pdf" });
    queue.push({ status: 200, body: pdf });

    const out = await exportTeamWfhPdf(3, { date: "2026-07-15", team_report_id: 12 });

    expect(requests[0]?.method).toBe("get");
    expect(requests[0]?.url).toBe("/admin/wfh/teams/3/pdf");
    expect(requests[0]?.params).toEqual({ date: "2026-07-15", team_report_id: 12 });
    expect(out).toBeInstanceOf(Blob);
  });

  it("date tanpa team_report_id tetap mengirim date saja", async () => {
    const pdf = new Blob(["%PDF-1.7 fake"], { type: "application/pdf" });
    queue.push({ status: 200, body: pdf });

    await exportTeamWfhPdf(3, { date: "2026-07-15" });

    expect(requests[0]?.params).toEqual({ date: "2026-07-15" });
  });

  it("team_report_id nullable → tak dikirim bila undefined", async () => {
    const pdf = new Blob(["%PDF-1.7 fake"], { type: "application/pdf" });
    queue.push({ status: 200, body: pdf });

    await exportTeamWfhPdf(3);

    expect(requests[0]?.params).toBeUndefined();
    expect(requests[0]?.url).toBe("/admin/wfh/teams/3/pdf");
  });

  it("4xx body Blob didekode ke pesan server (422 tanda tangan)", async () => {
    const errBody = new Blob(
      [JSON.stringify({ success: false, message: "Penandatangan belum atur tanda tangan." })],
      { type: "application/json" },
    );
    queue.push({ status: 422, body: errBody });

    await expect(exportTeamWfhPdf(3, { date: "2026-07-15" })).rejects.toMatchObject({
      kind: "validation",
      status: 422,
      message: "Penandatangan belum atur tanda tangan.",
    });
  });

  /** Ship review #22: pesan server 403 (bukan copy fallback) harus sampai
   *  ke halaman — decodeBlobEnvelope bekerja untuk status non-422 juga. */
  it("403 body Blob didekode ke pesan server (bukan fallback copy)", async () => {
    const errBody = new Blob(
      [JSON.stringify({ success: false, message: "Tim tidak ditemukan dalam bidang Anda." })],
      { type: "application/json" },
    );
    queue.push({ status: 403, body: errBody });

    await expect(exportTeamWfhPdf(3, { date: "2026-07-15" })).rejects.toMatchObject({
      kind: "http",
      status: 403,
      message: "Tim tidak ditemukan dalam bidang Anda.",
    });
  });

  it("4xx body Blob non-JSON → fallback 'Gagal mengunduh PDF.' (bukan teks axios)", async () => {
    queue.push({ status: 500, body: new Blob(["<html>boom</html>"], { type: "text/html" }) });

    await expect(exportTeamWfhPdf(3, { date: "2026-07-15" })).rejects.toMatchObject({
      status: 500,
      message: "Gagal mengunduh PDF.",
    });
  });
});

describe("api/wfh-monitoring — getMonitoringTeamDetail (envelope data)", () => {
  it("GET /admin/wfh/monitoring/teams/{id} membawa date dan melepas envelope data", async () => {
    ok({
      success: true,
      data: {
        team: { id: 3, name: "Tim Aplikasi", member_count: 2 },
        date: "2026-12-05",
        members: [
          {
            id: 7,
            name: "Ahmad Wijaya",
            nip: "199207102022011005",
            report_status: "approved",
            sessions: ["pagi", "siang"],
            activity_count: 1,
          },
          {
            id: 8,
            name: "Sari Dewi",
            nip: null,
            report_status: null,
            sessions: [],
            activity_count: 0,
          },
        ],
      },
      message: null,
      meta: null,
    });

    const out = await getMonitoringTeamDetail(3, { date: "2026-12-05" });

    expect(requests[0]?.method).toBe("get");
    expect(requests[0]?.url).toBe("/admin/wfh/monitoring/teams/3");
    expect(requests[0]?.params).toEqual({ date: "2026-12-05" });
    expect(out.team).toEqual({ id: 3, name: "Tim Aplikasi", member_count: 2 });
    expect(out.date).toBe("2026-12-05");
    expect(out.members).toHaveLength(2);
    // Member tanpa laporan tetap hadir dengan status null — halaman detail
    // harus bisa merender "Belum lapor" tanpa baris yang hilang.
    expect(out.members[1]?.report_status).toBeNull();
    expect(out.members[1]?.sessions).toEqual([]);
  });

  it("tanpa date mengirim tanpa params (backend memakai hari ini)", async () => {
    ok({
      success: true,
      data: {
        team: { id: 3, name: "Tim Aplikasi", member_count: 0 },
        date: "2026-12-05",
        members: [],
      },
      message: null,
      meta: null,
    });

    await getMonitoringTeamDetail(3);

    expect(requests[0]?.url).toBe("/admin/wfh/monitoring/teams/3");
    expect(requests[0]?.params).toBeUndefined();
  });

  it("envelope tanpa data dianggap bug dan gagal dengan nama operasi", async () => {
    ok({ success: true, data: null, message: null, meta: null });

    await expect(getMonitoringTeamDetail(3, { date: "2026-12-05" })).rejects.toThrow(
      "getMonitoringTeamDetail",
    );
  });
});
