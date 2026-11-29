/**
 * Unit test store/wfhTeamSlice (modul wfh-team-reports).
 * Reducer + thunk diuji dengan mock modul `@/api/wfh-team` (vi.mock),
 * mengikuti pola `wfhSlice.test.ts`. Kontrak yang dijaga:
 * - `fetchWfhTeamReports` mengisi `list.items` + `list.meta` + `list.query`;
 * - mutasi create/approve/reject fulfilled → baris list di-update + daftar
 *   di-refetch dengan query aktif (sumber kebenaran = server);
 * - mutasi rejected → `list.actionError` tampil dan TIDAK dihapus refetch
 *   berikutnya (regresi `a602c46`: refetch tak boleh menyapu pesan 403/422);
 * - mutasi gagal TIDAK memicu refetch (akar bug `a602c46`).
 */
import { describe, it, expect, vi, beforeEach } from "vitest";
import type { Mock } from "vitest";
import type { PaginationMeta, WfhTeamReport, WfhTeamReportDetail } from "@/api/types";

vi.mock("@/api/wfh-team", () => ({
  listWfhTeamReports: vi.fn(),
  getWfhTeamReport: vi.fn(),
  createWfhTeamReport: vi.fn(),
  approveWfhTeamReport: vi.fn(),
  rejectWfhTeamReport: vi.fn(),
}));

import { ApiError } from "@/api/client";
import * as wfhTeamApi from "@/api/wfh-team";
import {
  wfhTeamReducer,
  fetchWfhTeamReports,
  createWfhTeamReport,
  approveWfhTeamReport,
  rejectWfhTeamReport,
  selectWfhTeamList,
  selectWfhTeamListItems,
  selectWfhTeamListMeta,
  selectWfhTeamListQuery,
  selectWfhTeamActionError,
  setTeamListQuery,
  fetchWfhTeamReportDetail,
  setTeamListSort,
  selectWfhTeamDetail,
} from "@/store/wfhTeamSlice";
import { makeStore } from "@/store";

const mockedList = wfhTeamApi.listWfhTeamReports as unknown as Mock;
const mockedCreate = wfhTeamApi.createWfhTeamReport as unknown as Mock;
const mockedApprove = wfhTeamApi.approveWfhTeamReport as unknown as Mock;
const mockedReject = wfhTeamApi.rejectWfhTeamReport as unknown as Mock;
const mockedDetail = wfhTeamApi.getWfhTeamReport as unknown as Mock;

const meta: PaginationMeta = { current_page: 1, last_page: 2, per_page: 10, total: 12 };

const reportPending: WfhTeamReport = {
  id: 1,
  team_id: 3,
  report_date: "2025-07-11",
  status: "pending",
  created_by: 7,
};

const reportSecond: WfhTeamReport = {
  id: 2,
  team_id: 4,
  report_date: "2025-07-12",
  status: "approved",
  created_by: 7,
};

const seeded = () => wfhTeamReducer(undefined, { type: "@@INIT" });

const detail: WfhTeamReportDetail = {
  ...reportPending,
  members: [
    {
      user_id: 42,
      name: "Budi Santoso",
      nip: "1987654321",
      report_id: 101,
      report_status: "pending",
      activities: [],
      attendances: [],
    },
  ],
};

describe("wfhTeamSlice — initial state", () => {
  it("state awal bersih: list kosong, meta null, error null, status idle", () => {
    const state = seeded();
    expect(state.list.items).toEqual([]);
    expect(state.list.meta).toBeNull();
    expect(state.list.query).toEqual({});
    expect(state.list.status).toBe("idle");
    expect(state.list.error).toBeNull();
    expect(state.list.actionError).toBeNull();
    expect(state.detail).toEqual({
      data: null,
      status: "idle",
      error: null,
      latestRequestId: null,
    });
  });
});

describe("wfhTeamSlice — fetch list", () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  it("fetchWfhTeamReports sukses mengisi items + meta + query aktif", async () => {
    mockedList.mockResolvedValueOnce({
      reports: [reportPending, reportSecond],
      meta,
    });
    const store = makeStore();

    await store.dispatch(fetchWfhTeamReports({ page: 2, per_page: 10 }));

    const list = selectWfhTeamList(store.getState());
    expect(list.status).toBe("succeeded");
    expect(list.error).toBeNull();
    expect(selectWfhTeamListItems(store.getState())).toEqual([reportPending, reportSecond]);
    expect(selectWfhTeamListMeta(store.getState())).toEqual(meta);
    expect(selectWfhTeamListQuery(store.getState())).toEqual({ page: 2, per_page: 10 });
  });

  /** Ship review: `setTeamListQuery` dipakai mount untuk reset — merge
   *  membuat sisa `page`/`per_page` navigasi sebelumnya selamat, lalu refetch
   *  mutasi melompat balik ke halaman basi. Reset penuh memangkasnya. */
  it("setTeamListQuery reset penuh: kunci yang tidak dikirim ikut hilang", () => {
    const store = makeStore();
    store.dispatch(fetchWfhTeamReports.pending("", { page: 3, per_page: 25 }, ""));
    store.dispatch(setTeamListQuery({}));

    expect(selectWfhTeamListQuery(store.getState())).toEqual({});
  });
  /** Sort-by Task 12: header tabel mengganti sort tanpa menghapus filter
   *  aktif, dan pagination kembali ke halaman 1. */
  it("setTeamListSort merge sort/direction ke query aktif + reset halaman 1", () => {
    const store = makeStore();
    store.dispatch(setTeamListQuery({ status: "pending", date_from: "2026-08-01", page: 3 }));
    store.dispatch(setTeamListSort({ sort: "report_date", direction: "asc" }));

    expect(selectWfhTeamListQuery(store.getState())).toEqual({
      status: "pending",
      date_from: "2026-08-01",
      sort: "report_date",
      direction: "asc",
      page: 1,
    });
  });


  it("fetchWfhTeamReports gagal men-set status failed + error", async () => {
    mockedList.mockRejectedValueOnce(
      new ApiError("http", "This action is unauthorized.", { status: 403 }),
    );
    const store = makeStore();

    await store.dispatch(fetchWfhTeamReports({}));

    const list = selectWfhTeamList(store.getState());
    expect(list.status).toBe("failed");
    expect(list.error).toBe("This action is unauthorized.");
    expect(list.items).toEqual([]);
  });

  it("fetch gagal teks teknis axios → copy aman, bukan teks mentah (seam toUiError)", async () => {
    mockedList.mockRejectedValueOnce(
      new ApiError("http", "Request failed with status code 500", { status: 500 }),
    );
    const store = makeStore();

    await store.dispatch(fetchWfhTeamReports({}));

    expect(selectWfhTeamList(store.getState()).error).toBe("Terjadi kesalahan pada server.");
  });


  it("respons fetch basi (out-of-order) tidak menimpa hasil terbaru", async () => {
    let resolveSlow!: (value: { reports: WfhTeamReport[]; meta: PaginationMeta }) => void;
    const slow = new Promise<{ reports: WfhTeamReport[]; meta: PaginationMeta }>((res) => {
      resolveSlow = res;
    });
    mockedList.mockReturnValueOnce(slow);
    mockedList.mockResolvedValueOnce({ reports: [reportPending], meta });
    const store = makeStore();

    const first = store.dispatch(fetchWfhTeamReports({ page: 2 }));
    const second = store.dispatch(fetchWfhTeamReports({ page: 1 }));
    await second;
    resolveSlow({ reports: [reportSecond], meta: { ...meta, current_page: 2 } });
    await first;

    // Yang menang: dispatch TERAKHIR (halaman 1), bukan resolver terakhir.
    expect(selectWfhTeamListMeta(store.getState())?.current_page).toBe(1);
    expect(selectWfhTeamListItems(store.getState())).toEqual([reportPending]);
  });
});

describe("wfhTeamSlice — mutasi create/approve/reject", () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  it("approve fulfilled meng-update baris di list dan memicu refetch dengan query aktif", async () => {
    mockedList.mockResolvedValueOnce({ reports: [reportPending, reportSecond], meta });
    const store = makeStore();
    await store.dispatch(fetchWfhTeamReports({ page: 2, per_page: 10 }));

    const approved: WfhTeamReport = { ...reportPending, status: "approved" };
    // T7b: API mutasi mengembalikan `message` envelope untuk toast sukses.
    mockedApprove.mockResolvedValueOnce({
      ...approved,
      message: "Laporan tim berhasil disetujui.",
    });
    // Refetch pasca-mutasi membalas daftar baru dari server.
    mockedList.mockResolvedValueOnce({
      reports: [approved, reportSecond],
      meta: { ...meta, current_page: 2 },
    });

    const result = await store.dispatch(approveWfhTeamReport(1));

    expect(mockedApprove).toHaveBeenCalledWith(1);
    // Refetch dipanggil dengan query aktif (page 2), bukan reset ke halaman 1.
    expect(mockedList).toHaveBeenLastCalledWith({ page: 2, per_page: 10 });
    const items = selectWfhTeamListItems(store.getState());
    expect(items.find((r) => r.id === 1)?.status).toBe("approved");
    // `message` tidak bocor ke cache resource, tetapi tetap diteruskan thunk.
    expect(items.find((r) => r.id === 1)).toEqual(approved);
    expect(result.payload).toEqual({
      ...approved,
      message: "Laporan tim berhasil disetujui.",
    });
  });

  it("reject fulfilled mengirim alasan dan meng-update baris", async () => {
    mockedList.mockResolvedValueOnce({ reports: [reportPending], meta });
    const store = makeStore();
    await store.dispatch(fetchWfhTeamReports({}));

    const rejected: WfhTeamReport = {
      ...reportPending,
      status: "rejected",
      reject_reason: "Data tidak lengkap",
    };
    mockedReject.mockResolvedValueOnce({ ...rejected, message: "Laporan tim ditolak." });
    mockedList.mockResolvedValueOnce({ reports: [rejected], meta });

    await store.dispatch(rejectWfhTeamReport({ teamReportId: 1, reason: "Data tidak lengkap" }));

    expect(mockedReject).toHaveBeenCalledWith(1, { reason: "Data tidak lengkap" });
    expect(selectWfhTeamListItems(store.getState())[0]?.status).toBe("rejected");
  });

  it("create fulfilled memicu refetch; baris baru datang dari server", async () => {
    mockedList.mockResolvedValueOnce({ reports: [], meta });
    const store = makeStore();
    await store.dispatch(fetchWfhTeamReports({}));

    const created: WfhTeamReport = { ...reportPending, id: 9 };
    mockedCreate.mockResolvedValueOnce({ ...created, message: "Laporan tim berhasil dibuat." });
    mockedList.mockResolvedValueOnce({ reports: [created], meta });

    await store.dispatch(createWfhTeamReport({ team_id: 3, report_date: "2025-07-11" }));

    expect(mockedCreate).toHaveBeenCalledWith({ team_id: 3, report_date: "2025-07-11" });
    expect(mockedList).toHaveBeenCalledTimes(2);
    expect(selectWfhTeamListItems(store.getState())).toEqual([created]);
  });

  it("mutasi rejected men-set actionError dan TIDAK memicu refetch (akar a602c46)", async () => {
    mockedList.mockResolvedValueOnce({ reports: [reportPending], meta });
    const store = makeStore();
    await store.dispatch(fetchWfhTeamReports({}));

    mockedApprove.mockRejectedValueOnce(
      new ApiError("api", "Laporan tidak berada dalam bidang Anda."),
    );
    await store.dispatch(approveWfhTeamReport(1));

    expect(mockedList).toHaveBeenCalledTimes(1); // hanya fetch awal — tak ada refetch
    expect(selectWfhTeamActionError(store.getState())).toBe(
      "Laporan tidak berada dalam bidang Anda.",
    );
    // Baris lama tidak terkorupsi.
    expect(selectWfhTeamListItems(store.getState())[0]?.status).toBe("pending");
  });

  it("REGRESI a602c46: refetch list berikutnya TIDAK menghapus actionError", async () => {
    mockedList.mockResolvedValueOnce({ reports: [reportPending], meta });
    const store = makeStore();
    await store.dispatch(fetchWfhTeamReports({}));

    mockedApprove.mockRejectedValueOnce(
      new ApiError("http", "This action is unauthorized.", { status: 403 }),
    );
    await store.dispatch(approveWfhTeamReport(1));
    expect(selectWfhTeamActionError(store.getState())).toBe("This action is unauthorized.");

    // Pengguna paginate → refetch sukses — pesan mutasi harus tetap tampil.
    mockedList.mockResolvedValueOnce({
      reports: [reportPending],
      meta: { ...meta, current_page: 2 },
    });
    await store.dispatch(fetchWfhTeamReports({ page: 2 }));

    const list = selectWfhTeamList(store.getState());
    expect(list.status).toBe("succeeded");
    expect(list.error).toBeNull(); // error fetch bersih
    expect(list.actionError).toBe("This action is unauthorized."); // pesan mutasi selamat
  });

  it("mutasi berikutnya yang sukses membersihkan actionError lama", async () => {
    mockedList.mockResolvedValueOnce({ reports: [reportPending], meta });
    const store = makeStore();
    await store.dispatch(fetchWfhTeamReports({}));

    mockedApprove.mockRejectedValueOnce(new ApiError("api", "Gagal"));
    await store.dispatch(approveWfhTeamReport(1));
    expect(selectWfhTeamActionError(store.getState())).toBe("Gagal");

    const approved: WfhTeamReport = { ...reportPending, status: "approved" };
    mockedApprove.mockResolvedValueOnce(approved);
    mockedList.mockResolvedValueOnce({ reports: [approved], meta });
    await store.dispatch(approveWfhTeamReport(1));

    expect(selectWfhTeamActionError(store.getState())).toBeNull();
  });

  it("mutasi sukses + refetch GAGAL → thunk tetap fulfilled (refetch non-fatal), baris ter-update", async () => {
    mockedList.mockResolvedValueOnce({ reports: [reportPending], meta });
    const store = makeStore();
    await store.dispatch(fetchWfhTeamReports({}));

    const approved: WfhTeamReport = { ...reportPending, status: "approved" };
    mockedApprove.mockResolvedValueOnce(approved);
    // Refetch pasca-mutasi gagal — tidak boleh mengubah hasil mutasi (sudah sukses).
    mockedList.mockRejectedValueOnce(new ApiError("http", "refetch gagal", { status: 500 }));

    const result = await store.dispatch(approveWfhTeamReport(1));

    // Thunk terpenuhi (bukan rejected): mutasi sukses, refetch gagal hanya error fetch.
    expect(result.type).toBe(approveWfhTeamReport.fulfilled.type);
    // Baris tetap diperbarui in-place dari payload mutasi.
    expect(selectWfhTeamListItems(store.getState()).find((r) => r.id === 1)?.status).toBe(
      "approved",
    );
    // Tidak ada actionError asing (pesan mutasi). Gagal refetch = error fetch terpisah.
    expect(selectWfhTeamActionError(store.getState())).toBeNull();
  });
});

describe("wfhTeamSlice — detail laporan tim", () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  it("fetchWfhTeamReportDetail menyimpan data detail dan membuka status succeeded", async () => {
    mockedDetail.mockResolvedValueOnce(detail);
    const store = makeStore();

    await store.dispatch(fetchWfhTeamReportDetail(1));

    expect(mockedDetail).toHaveBeenCalledWith(1);
    const state = selectWfhTeamDetail(store.getState());
    expect(state.data).toEqual(detail);
    expect(state.status).toBe("succeeded");
    expect(state.error).toBeNull();
    expect(state.latestRequestId).not.toBeNull();
  });

  it("fetchWfhTeamReportDetail gagal men-set status failed + pesan domain, data tetap null", async () => {
    mockedDetail.mockRejectedValueOnce(
      new ApiError("api", "Laporan tidak berada dalam bidang Anda."),
    );
    const store = makeStore();

    await store.dispatch(fetchWfhTeamReportDetail(1));

    const state = selectWfhTeamDetail(store.getState());
    expect(state.status).toBe("failed");
    expect(state.error).toBe("Laporan tidak berada dalam bidang Anda.");
    expect(state.data).toBeNull();
  });

  it("approve sukses me-refetch detail yang sedang aktif selain list", async () => {
    mockedList.mockResolvedValueOnce({ reports: [reportPending], meta });
    mockedDetail.mockResolvedValueOnce(detail);
    const store = makeStore();
    await store.dispatch(fetchWfhTeamReports({}));
    await store.dispatch(fetchWfhTeamReportDetail(1));

    const approved: WfhTeamReport = { ...reportPending, status: "approved" };
    const approvedDetail: WfhTeamReportDetail = { ...detail, status: "approved" };
    mockedApprove.mockResolvedValueOnce(approved);
    mockedList.mockResolvedValueOnce({ reports: [approved], meta });
    mockedDetail.mockResolvedValueOnce(approvedDetail);

    await store.dispatch(approveWfhTeamReport(1));

    expect(mockedDetail).toHaveBeenCalledTimes(2);
    expect(mockedDetail).toHaveBeenLastCalledWith(1);
    expect(selectWfhTeamDetail(store.getState()).data?.status).toBe("approved");
  });

  it("approve tanpa detail aktif tidak memicu fetch detail", async () => {
    mockedList.mockResolvedValueOnce({ reports: [reportPending], meta });
    const store = makeStore();
    await store.dispatch(fetchWfhTeamReports({}));

    mockedApprove.mockResolvedValueOnce({ ...reportPending, status: "approved" });
    mockedList.mockResolvedValueOnce({ reports: [{ ...reportPending, status: "approved" }], meta });

    await store.dispatch(approveWfhTeamReport(1));

    expect(mockedDetail).not.toHaveBeenCalled();
  });

  it("reject sukses me-refetch detail yang sedang aktif selain list", async () => {
    mockedList.mockResolvedValueOnce({ reports: [reportPending], meta });
    mockedDetail.mockResolvedValueOnce(detail);
    const store = makeStore();
    await store.dispatch(fetchWfhTeamReports({}));
    await store.dispatch(fetchWfhTeamReportDetail(1));

    const rejected: WfhTeamReport = { ...reportPending, status: "rejected" };
    const rejectedDetail: WfhTeamReportDetail = { ...detail, status: "rejected" };
    mockedReject.mockResolvedValueOnce(rejected);
    mockedList.mockResolvedValueOnce({ reports: [rejected], meta });
    mockedDetail.mockResolvedValueOnce(rejectedDetail);

    await store.dispatch(rejectWfhTeamReport({ teamReportId: 1, reason: "Tidak lengkap." }));

    expect(mockedDetail).toHaveBeenCalledTimes(2);
    expect(mockedDetail).toHaveBeenLastCalledWith(1);
    expect(selectWfhTeamDetail(store.getState()).data?.status).toBe("rejected");
  });

  it("respons detail basi (out-of-order) tidak menggantikan detail terbaru", async () => {
    let resolveSlow!: (value: WfhTeamReportDetail) => void;
    const slow = new Promise<WfhTeamReportDetail>((res) => {
      resolveSlow = res;
    });
    const stale: WfhTeamReportDetail = { ...detail, id: 13 } as WfhTeamReportDetail;
    const fresh: WfhTeamReportDetail = { ...detail, id: 14 } as WfhTeamReportDetail;

    mockedDetail.mockReturnValueOnce(slow); // laporan 13 lambat
    mockedDetail.mockResolvedValueOnce(fresh); // laporan 14 cepat
    const store = makeStore();

    const first = store.dispatch(fetchWfhTeamReportDetail(13));
    const second = store.dispatch(fetchWfhTeamReportDetail(14));
    await second;
    resolveSlow(stale);
    await first;

    // Yang menang: dispatch TERAKHIR (14), bukan resolver terakhir (13).
    const state = selectWfhTeamDetail(store.getState());
    expect(state.data).toEqual(fresh);
    expect(state.status).toBe("succeeded");
    expect(state.error).toBeNull();
  });

  /** Ship review #22: detail basi yang REJECTED juga dibuang guard — hanya
   *  jalur fulfilled yang teruji sebelumnya. */
  it("respons detail basi berupa rejection tidak menggantikan detail terbaru", async () => {
    let rejectSlow!: (reason?: unknown) => void;
    const slow = new Promise<WfhTeamReportDetail>((_, rej) => {
      rejectSlow = rej;
    });
    const fresh: WfhTeamReportDetail = { ...detail, id: 15 } as WfhTeamReportDetail;

    mockedDetail.mockReturnValueOnce(slow); // laporan 16 lambat, lalu gagal
    mockedDetail.mockResolvedValueOnce(fresh); // laporan 15 cepat, sukses
    const store = makeStore();

    const first = store.dispatch(fetchWfhTeamReportDetail(16));
    const second = store.dispatch(fetchWfhTeamReportDetail(15));
    await second;
    rejectSlow(new Error("stale failure"));
    await first.catch(() => {});

    const state = selectWfhTeamDetail(store.getState());
    expect(state.data).toEqual(fresh);
    expect(state.status).toBe("succeeded");
    expect(state.error).toBeNull();
  });
});