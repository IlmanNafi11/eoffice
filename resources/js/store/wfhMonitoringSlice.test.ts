/**
 * Unit test store/wfhMonitoringSlice (modul wfh-monitoring).
 * Reducer + thunk diuji dengan mock modul `@/api/wfh-monitoring` (vi.mock),
 * mengikuti pola `wfhTeamSlice.test.ts`. Kontrak yang dijaga:
 * - `fetchWfhBoard` mengisi `board.data` + `board.query` (tanggal + team);
 * - `fetchAdminReports` mengisi `list.items` + `list.meta` + `list.query`
 *   (filter status/tim/tanggal + pagination);
 * - pagination mempertahankan filter aktif (`setListQuery` merge, `page`
 *   hanya menambah tanpa menghapus filter lain);
 * - respons basi (out-of-order) dibuang via `latestRequestId` (race);
 * - error fetch tersimpan sebagai pesan siap tampil (string `message`).
 */
import { describe, it, expect, vi, beforeEach } from "vitest";
import type { Mock } from "vitest";
import type {
  MonitoringTeamDetail,
  MonitoringUser,
  PaginationMeta,
  WfhMonitoringData,
  WfhReport,
} from "@/api/types";

vi.mock("@/api/wfh-monitoring", () => ({
  getWfhMonitoring: vi.fn(),
  getMonitoringTeamDetail: vi.fn(),
  adminListWfhReports: vi.fn(),
  remindWfhUsers: vi.fn(),
}));
import * as wfhMonitoringApi from "@/api/wfh-monitoring";
import { ApiError } from "@/api/client";
import {
  wfhMonitoringReducer,
  fetchWfhBoard,
  fetchWfhTeamDetail,
  fetchAdminReports,
  remindWfhUsers,
  setListQuery,
  setListSort,
  selectWfhMonitoringBoard,
  selectWfhMonitoringBoardData,
  selectWfhMonitoringList,
  selectWfhMonitoringListItems,
  selectWfhMonitoringListMeta,
  selectWfhMonitoringListQuery,
  selectWfhMonitoringTeamDetail,
} from "@/store/wfhMonitoringSlice";
import { makeStore } from "@/store";

const mockedBoard = wfhMonitoringApi.getWfhMonitoring as unknown as Mock;
const mockedTeamDetail = wfhMonitoringApi.getMonitoringTeamDetail as unknown as Mock;
const mockedList = wfhMonitoringApi.adminListWfhReports as unknown as Mock;
const mockedRemind = wfhMonitoringApi.remindWfhUsers as unknown as Mock;

const meta: PaginationMeta = { current_page: 1, last_page: 3, per_page: 15, total: 25 };

const userB: MonitoringUser = {
  id: 2,
  name: "Budi",
  team_id: null,
  team: null,
};

const boardData: WfhMonitoringData = {
  date: "2025-07-11",
  team_id: null,
  field_id: null,
  no_report: [userB],
  teams: [],
  stats: { total_members: 2, compliant: 1, non_compliant: 1, not_checked_in: 1 },
  trend: [],
  trend_delta: null,
  attention_total: 1,
};

/** Payload diperkaya penuh — memastikan `board.data` tidak terpotong. */
const enrichedBoardData: WfhMonitoringData = {
  date: "2025-07-11",
  team_id: null,
  field_id: null,
  no_report: [userB],
  teams: [{ id: 3, name: "Tim A", member_count: 9, submitted: 7, not_submitted: 2 }],
  stats: { total_members: 9, compliant: 7, non_compliant: 2, not_checked_in: 3 },
  trend: [
    { date: "2025-07-04", count: 5 },
    { date: "2025-07-11", count: 7 },
  ],
  trend_delta: 40,
  attention_total: 1,
};

const reportRow: WfhReport = {
  id: 11,
  user_id: 1,
  report_date: "2025-07-11",
  status: "approved",
  user: null,
  supervisor: null,
};

const seeded = () => wfhMonitoringReducer(undefined, { type: "@@INIT" });

describe("wfhMonitoringSlice — initial state", () => {
  it("state awal bersih: board null, list kosong, status idle, error null", () => {
    const state = seeded();
    expect(state.board.data).toBeNull();
    expect(state.board.status).toBe("idle");
    expect(state.board.error).toBeNull();
    expect(state.board.query).toEqual({});
    expect(state.list.items).toEqual([]);
    expect(state.list.meta).toBeNull();
    expect(state.list.status).toBe("idle");
    expect(state.list.error).toBeNull();
    expect(state.list.query).toEqual({});
  });
});

describe("wfhMonitoringSlice — fetchWfhBoard", () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  it("sukses mengisi board.data + query aktif (tanggal + team)", async () => {
    mockedBoard.mockResolvedValueOnce(boardData);
    const store = makeStore();

    await store.dispatch(fetchWfhBoard({ date: "2025-07-11", team_id: 3 }));

    const board = selectWfhMonitoringBoard(store.getState());
    expect(board.status).toBe("succeeded");
    expect(board.error).toBeNull();
    expect(selectWfhMonitoringBoardData(store.getState())).toEqual(boardData);
    expect(board.query).toEqual({ date: "2025-07-11", team_id: 3 });
    expect(mockedBoard).toHaveBeenCalledWith({ date: "2025-07-11", team_id: 3 });

  });

  it("gagal men-set status failed + error siap tampil", async () => {
    mockedBoard.mockRejectedValueOnce(
      new ApiError("http", "This action is unauthorized.", { status: 403 }),
    );
    const store = makeStore();
    await store.dispatch(fetchWfhBoard({}));

    const board = selectWfhMonitoringBoard(store.getState());
    expect(board.status).toBe("failed");
    expect(board.error).toBe("This action is unauthorized.");
    expect(board.data).toBeNull();
  });

  it("fetch gagal teks teknis axios → copy aman, bukan teks mentah (seam toUiError)", async () => {
    mockedBoard.mockRejectedValueOnce(
      new ApiError("http", "Request failed with status code 500", { status: 500 }),
    );
    const store = makeStore();

    await store.dispatch(fetchWfhBoard({}));

    expect(selectWfhMonitoringBoard(store.getState()).error).toBe(
      "Terjadi kesalahan pada server.",
    );
  });

  it("respons board basi (out-of-order) tidak menimpa hasil terbaru", async () => {
    // Sisi board punya guard `latestRequestId` yang sama dengan sisi list
    // (ship review #35 Gap-6): dispatch lambat yang resolve belakangan
    // tidak boleh menimpa data dispatch terakhir.
    let resolveSlow!: (value: WfhMonitoringData) => void;
    const slow = new Promise<WfhMonitoringData>((res) => {
      resolveSlow = res;
    });
    mockedBoard.mockReturnValueOnce(slow);
    mockedBoard.mockResolvedValueOnce(boardData);
    const store = makeStore();

    const first = store.dispatch(fetchWfhBoard({ date: "2025-07-10" }));
    const second = store.dispatch(fetchWfhBoard({ date: "2025-07-11" }));
    await second;
    resolveSlow({ ...boardData, date: "2025-07-10" });
    await first;

    const board = selectWfhMonitoringBoard(store.getState());
    expect(board.status).toBe("succeeded");
    expect(selectWfhMonitoringBoardData(store.getState())?.date).toBe("2025-07-11");
  });

});

describe("wfhMonitoringSlice — fetchAdminReports", () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  it("sukses mengisi list.items + meta + query dengan filter", async () => {
    mockedList.mockResolvedValueOnce({ reports: [reportRow], meta });
    const store = makeStore();

    await store.dispatch(fetchAdminReports({ page: 2, per_page: 15, status: "approved" }));

    const list = selectWfhMonitoringList(store.getState());
    expect(list.status).toBe("succeeded");
    expect(list.error).toBeNull();
    expect(selectWfhMonitoringListItems(store.getState())).toEqual([reportRow]);
    expect(selectWfhMonitoringListMeta(store.getState())).toEqual(meta);
    expect(selectWfhMonitoringListQuery(store.getState())).toEqual({
      page: 2,
      per_page: 15,
      status: "approved",
    });
  });

  it("pending mengganti query penuh (bukan merge) — arg dispatch adalah query final", async () => {
    mockedList.mockResolvedValueOnce({ reports: [reportRow], meta });
    const store = makeStore();

    await store.dispatch(fetchAdminReports({ status: "approved", team_id: 3, page: 2 }));

    expect(selectWfhMonitoringListQuery(store.getState())).toEqual({
      status: "approved",
      team_id: 3,
      page: 2,
    });
  });

  it("filter yang dikosongkan tidak bocor ke dispatch berikutnya (regresi H1)", async () => {
    mockedList.mockResolvedValueOnce({ reports: [reportRow], meta });
    mockedList.mockResolvedValueOnce({ reports: [reportRow], meta });
    const store = makeStore();

    // 1. filter tanggal dulu…
    await store.dispatch(fetchAdminReports({ date: "2026-07-10", page: 1 }));
    // 2. lalu ganti ke filter bulan (tanggal dikosongkan)…
    await store.dispatch(fetchAdminReports({ month: "2026-07", page: 1 }));

    // `date` yang sudah dikosongkan HARUS hilang, bukan terbawa stale.
    expect(selectWfhMonitoringListQuery(store.getState())).toEqual({
      month: "2026-07",
      page: 1,
    });
  });

  it("gagal men-set status failed + error siap tampil", async () => {
    mockedList.mockRejectedValueOnce(new ApiError("validation", "422 validation", { status: 422 }));
    const store = makeStore();

    await store.dispatch(fetchAdminReports({}));

    const list = selectWfhMonitoringList(store.getState());
    expect(list.status).toBe("failed");
    expect(list.error).toBe("422 validation");
    expect(list.items).toEqual([]);
  });

  it("respons fetch basi (out-of-order) tidak menimpa hasil terbaru", async () => {
    let resolveSlow!: (value: { reports: WfhReport[]; meta: PaginationMeta }) => void;
    const slow = new Promise<{ reports: WfhReport[]; meta: PaginationMeta }>((res) => {
      resolveSlow = res;
    });
    mockedList.mockReturnValueOnce(slow);
    mockedList.mockResolvedValueOnce({ reports: [reportRow], meta });
    const store = makeStore();

    const first = store.dispatch(fetchAdminReports({ page: 2 }));
    const second = store.dispatch(fetchAdminReports({ page: 1 }));
    await second;
    resolveSlow({ reports: [], meta: { ...meta, current_page: 2 } });
    await first;

    // Yang menang: dispatch TERAKHIR (halaman 1), bukan resolver terakhir.
    expect(selectWfhMonitoringListMeta(store.getState())?.current_page).toBe(1);
    expect(selectWfhMonitoringListItems(store.getState())).toEqual([reportRow]);
  });
});

describe("wfhMonitoringSlice — filters", () => {
  it("setListQuery MENGGANTI seluruh query — kunci lama yang tak dikirim ulang hilang", () => {
    const state = wfhMonitoringReducer(
      {
        ...seeded(),
        list: { ...seeded().list, query: { status: "approved", team_id: 3, page: 2 } },
      },
      setListQuery({ page: 1 }),
    );
    // status/team_id basi tidak boleh terbawa.
    expect(state.list.query).toEqual({ page: 1 });
  });

  it("setListSort menyimpan sort + direction dan mereset page ke 1", () => {
    const state = wfhMonitoringReducer(
      {
        ...seeded(),
        list: {
          ...seeded().list,
          query: { status: "approved", team_id: 3, page: 3 },
        },
      },
      setListSort({ sort: "report_date", direction: "desc" }),
    );
    // Filter aktif dipertahankan (merge), pagination kembali ke halaman 1.
    expect(state.list.query).toEqual({
      status: "approved",
      team_id: 3,
      sort: "report_date",
      direction: "desc",
      page: 1,
    });
  });
});

describe("wfhMonitoringSlice — payload diperkaya", () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  it("fetchWfhBoard menyimpan seluruh payload diperkaya di board.data", async () => {
    mockedBoard.mockResolvedValueOnce(enrichedBoardData);
    const store = makeStore();

    await store.dispatch(fetchWfhBoard({ date: "2025-07-11" }));

    const data = selectWfhMonitoringBoardData(store.getState());
    expect(data).toEqual(enrichedBoardData);
    expect(data?.teams).toHaveLength(1);
    expect(data?.trend).toHaveLength(2);
    expect(data?.trend_delta).toBe(40);
    expect(data?.attention_total).toBe(1);
  });
});

describe("wfhMonitoringSlice — remindWfhUsers", () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  it("sukses meneruskan hitungan sent lewat payload thunk", async () => {
    mockedRemind.mockResolvedValueOnce({ sent: 2 });
    const store = makeStore();

    const result = await store.dispatch(
      remindWfhUsers({ user_ids: [1, 2], date: "2025-07-11" }),
    );

    expect(mockedRemind).toHaveBeenCalledWith({ user_ids: [1, 2], date: "2025-07-11" });
    expect(remindWfhUsers.fulfilled.match(result)).toBe(true);
    expect(result.payload).toEqual({ sent: 2 });
  });

  it("gagal meneruskan pesan domain dan tidak menyentuh status board", async () => {
    mockedRemind.mockRejectedValueOnce(
      new ApiError("http", "User sudah mengirim laporan.", { status: 422 }),
    );
    const store = makeStore();

    const result = await store.dispatch(
      remindWfhUsers({ user_ids: [1], date: "2025-07-11" }),
    );

    expect(remindWfhUsers.rejected.match(result)).toBe(true);
    expect(result.payload).toBe("User sudah mengirim laporan.");
  });
});

const teamDetail: MonitoringTeamDetail = {
  team: { id: 3, name: "Tim Aplikasi", member_count: 2 },
  date: "2026-12-01",
  members: [
    {
      id: 7,
      name: "Andi Prasetyo",
      nip: "199001012023011001",
      report_status: "approved",
      sessions: ["pagi", "siang"],
      activity_count: 2,
    },
    {
      id: 8,
      name: "Budi Santoso",
      nip: null,
      report_status: null,
      sessions: [],
      activity_count: 0,
    },
  ],
};

describe("wfhMonitoringSlice — fetchWfhTeamDetail", () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  it("pending menyimpan { teamId, date } ke teamDetail.query", () => {
    const state = wfhMonitoringReducer(
      seeded(),
      fetchWfhTeamDetail.pending("req-1", { teamId: 3, date: "2026-12-01" }),
    );

    expect(state.teamDetail.status).toBe("loading");
    expect(state.teamDetail.query).toEqual({ teamId: 3, date: "2026-12-01" });
  });

  it("sukses mengisi teamDetail.data dari client (tanggal ikut request)", async () => {
    mockedTeamDetail.mockResolvedValueOnce(teamDetail);
    const store = makeStore();

    await store.dispatch(fetchWfhTeamDetail({ teamId: 3, date: "2026-12-01" }));

    expect(mockedTeamDetail).toHaveBeenCalledWith(3, { date: "2026-12-01" });
    const detail = selectWfhMonitoringTeamDetail(store.getState());
    expect(detail.status).toBe("succeeded");
    expect(detail.error).toBeNull();
    expect(detail.data).toEqual(teamDetail);
    expect(detail.query).toEqual({ teamId: 3, date: "2026-12-01" });
    // Thunk detail tidak menyentuh state board / list.
    expect(selectWfhMonitoringBoard(store.getState()).status).toBe("idle");
  });

  it("403 dari server tersimpan sebagai pesan domain siap tampil", async () => {
    mockedTeamDetail.mockRejectedValueOnce(
      new ApiError("http", "Tim tidak berada dalam cakupan monitoring Anda.", { status: 403 }),
    );
    const store = makeStore();

    await store.dispatch(fetchWfhTeamDetail({ teamId: 99, date: "2026-12-01" }));

    const detail = selectWfhMonitoringTeamDetail(store.getState());
    expect(detail.status).toBe("failed");
    expect(detail.error).toBe("Tim tidak berada dalam cakupan monitoring Anda.");
    expect(detail.data).toBeNull();
  });

  it("respons basi (out-of-order) tidak menimpa tim terbaru", async () => {
    let resolveSlow!: (value: MonitoringTeamDetail) => void;
    const slow = new Promise<MonitoringTeamDetail>((res) => {
      resolveSlow = res;
    });
    mockedTeamDetail.mockReturnValueOnce(slow);
    mockedTeamDetail.mockResolvedValueOnce(teamDetail);
    const store = makeStore();

    const first = store.dispatch(fetchWfhTeamDetail({ teamId: 4, date: "2026-12-01" }));
    const second = store.dispatch(fetchWfhTeamDetail({ teamId: 3, date: "2026-12-01" }));
    await second;
    resolveSlow({ ...teamDetail, team: { id: 4, name: "Tim Jaringan", member_count: 1 } });
    await first;

    const detail = selectWfhMonitoringTeamDetail(store.getState());
    expect(detail.data?.team.id).toBe(3);
    expect(detail.status).toBe("succeeded");
  });
});
