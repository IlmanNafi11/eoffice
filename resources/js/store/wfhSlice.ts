/**
 * wfhSlice — state domain Laporan WFH personal (frontend-phase2).
 *
 * Kontrak (lihat `tasks/plan.md` Task "wfhSlice"):
 * - state `list { items, meta, query, status, error }`,
 *   `current { report, status, error }` — status fetch per-domain;
 * - thunks memanggil modul `@/api/wfh` (satu-satunya tempat yang tahu
 *   bentuk request), bukan axios langsung;
 * - mutasi transisi/metadata meng-update `current.report` DAN baris
 *   yang cocok di `list.items` (in-place, posisi terjaga) agar halaman
 *   list & detail selalu konsisten tanpa refetch paksa;
 * - `deleteWfhReport` menghapus baris di list dan membersihkan
 *   `current.report` bila id-nya sama (detail yang terhapus jangan tertampil).
 */

import { createAsyncThunk, createSlice } from "@reduxjs/toolkit";
import type { PayloadAction } from "@reduxjs/toolkit";
import { toUiError } from "@/lib/ui-errors";
import * as wfhApi from "@/api/wfh";
import type { Messaged } from "@/api/client";
import type {
  ActivityInput,
  ActivityUpdateInput,
  ListWfhReportsQuery,
  PaginationMeta,
  WfhReport,
  WfhReportActivity,
  WfhSession,
} from "@/api/types";

export type WfhFetchStatus = "idle" | "loading" | "succeeded" | "failed";

export interface WfhListState {
  items: WfhReport[];
  meta: PaginationMeta | null;
  query: ListWfhReportsQuery;
  status: WfhFetchStatus;
  error: string | null;
  /** requestId dispatch list terakhir — untuk membuang respons basi (race). */
  latestRequestId: string | null;
}

export interface WfhCurrentState {
  report: WfhReport | null;
  status: WfhFetchStatus;
  error: string | null;
}

export interface WfhState {
  list: WfhListState;
  current: WfhCurrentState;
}

export function initialWfhState(): WfhState {
  return {
    list: {
      items: [],
      meta: null,
      query: {},
      status: "idle",
      error: null,
      latestRequestId: null,
    },
    current: { report: null, status: "idle", error: null },
  };
}

/**
 * Pesan error siap tampil lewat seam `toUiError` (detail transport tidak
 * pernah sampai ke UI; pesan domain server tetap diteruskan apa adanya).
 */
function messageOf(error: unknown): string {
  return toUiError(error).message;
}

// ── Thunks ──────────────────────────────────────────────────────────

/** GET /wfh/reports — simpan items+meta dan query aktif (untuk paginate/filter). */
export const fetchWfhReports = createAsyncThunk<
  { reports: WfhReport[]; meta: PaginationMeta | null },
  ListWfhReportsQuery | undefined
>(
  "wfh/fetchReports",
  async (query, { rejectWithValue }) => {
    try {
      return await wfhApi.listWfhReports(query ?? {});
    } catch (error) {
      return rejectWithValue(messageOf(error));
    }
  },
);

/** GET /wfh/reports/{report} — detail dengan attendances. */
export const fetchWfhReport = createAsyncThunk<WfhReport, number>(
  "wfh/fetchReport",
  async (reportId, { rejectWithValue }) => {
    try {
      return await wfhApi.getWfhReport(reportId);
    } catch (error) {
      return rejectWithValue(messageOf(error));
    }
  },
);

// ── Mutasi: hasilnya resource WfhReport → update current + baris list ──

/** POST /wfh/reports/{report}/submit. */
export const submitWfhReport = createAsyncThunk<WfhReport, number>(
  "wfh/submitReport",
  async (reportId, { rejectWithValue }) => {
    try {
      return await wfhApi.submitWfhReport(reportId);
    } catch (error) {
      return rejectWithValue(messageOf(error));
    }
  },
);

/** POST /wfh/reports/{report}/approve. */
export const approveWfhReport = createAsyncThunk<WfhReport, number>(
  "wfh/approveReport",
  async (reportId, { rejectWithValue }) => {
    try {
      return await wfhApi.approveWfhReport(reportId);
    } catch (error) {
      return rejectWithValue(messageOf(error));
    }
  },
);

/** POST /wfh/reports/{report}/reject — alasan wajib (argumen berpasangan). */
export const rejectWfhReport = createAsyncThunk<WfhReport, { reportId: number; reason: string }>(
  "wfh/rejectReport",
  async ({ reportId, reason }, { rejectWithValue }) => {
    try {
      return await wfhApi.rejectWfhReport(reportId, reason);
    } catch (error) {
      return rejectWithValue(messageOf(error));
    }
  },
);

/** PUT /wfh/reports/{report} — metadata only. */
export const updateWfhReportMetadata = createAsyncThunk<
  WfhReport,
  { reportId: number; reportDate: string }
>(
  "wfh/updateReportMetadata",
  async ({ reportId, reportDate }, { rejectWithValue }) => {
    try {
      return await wfhApi.updateWfhReportMetadata(reportId, reportDate);
    } catch (error) {
      return rejectWithValue(messageOf(error));
    }
  },
);

/** DELETE /wfh/reports/{report} — void; reducer yang membersihkan state. */
export const deleteWfhReport = createAsyncThunk<number, number>(
  "wfh/deleteReport",
  async (reportId, { rejectWithValue }) => {
    try {
      await wfhApi.deleteWfhReport(reportId);
      return reportId;
    } catch (error) {
      return rejectWithValue(messageOf(error));
    }
  },
);

// ── Sub-resource activity/attendance (bukan resource utama → refetch) ──

/** POST /wfh/reports/{report}/activities — tambah satu kegiatan (JSON). */
export const addReportActivity = createAsyncThunk<
  WfhReportActivity,
  { reportId: number; input: ActivityInput }
>(
  "wfh/addActivity",
  async ({ reportId, input }, { rejectWithValue }) => {
    try {
      return await wfhApi.addReportActivity(reportId, input);
    } catch (error) {
      return rejectWithValue(messageOf(error));
    }
  },
);

/** DELETE /wfh/reports/{report}/activities/{activity}. */
export const deleteReportActivity = createAsyncThunk<
  void,
  { reportId: number; activityId: number }
>(
  "wfh/deleteActivity",
  async ({ reportId, activityId }, { rejectWithValue }) => {
    try {
      await wfhApi.deleteReportActivity(reportId, activityId);
    } catch (error) {
      return rejectWithValue(messageOf(error));
    }
  },
);

/** PUT /wfh/reports/{report}/activities/{activity} — links id-diff. */
export const updateReportActivity = createAsyncThunk<
  WfhReportActivity,
  { reportId: number; activityId: number; input: ActivityUpdateInput }
>(
  "wfh/updateActivity",
  async ({ reportId, activityId, input }, { rejectWithValue }) => {
    try {
      return await wfhApi.updateReportActivity(reportId, activityId, input);
    } catch (error) {
      return rejectWithValue(messageOf(error));
    }
  },
);

/** PATCH /wfh/reports/{report}/activities/reorder — {ids} urutan persis. */
export const reorderReportActivities = createAsyncThunk<
  void,
  { reportId: number; ids: number[] }
>(
  "wfh/reorderActivities",
  async ({ reportId, ids }, { rejectWithValue }) => {
    try {
      await wfhApi.reorderReportActivities(reportId, { ids });
    } catch (error) {
      return rejectWithValue(messageOf(error));
    }
  },
);

/** POST /wfh/reports/{report}/attendances — multipart {session, photo}. */
export const addReportAttendance = createAsyncThunk<
  void,
  { reportId: number; session: WfhSession; photo: Blob }
>(
  "wfh/addAttendance",
  async ({ reportId, session, photo }, { rejectWithValue }) => {
    try {
      await wfhApi.addReportAttendance(reportId, { session, photo });
    } catch (error) {
      return rejectWithValue(messageOf(error));
    }
  },
);

/** DELETE /wfh/reports/{report}/attendances/{attendance}. */
export const deleteReportAttendance = createAsyncThunk<
  void,
  { reportId: number; attendanceId: number }
>(
  "wfh/deleteAttendance",
  async ({ reportId, attendanceId }, { rejectWithValue }) => {
    try {
      await wfhApi.deleteReportAttendance(reportId, attendanceId);
    } catch (error) {
      return rejectWithValue(messageOf(error));
    }
  },
);

// ── Slice ───────────────────────────────────────────────────────────

/**
 * Regex tipe aksi mutasi yang fulfilled-nya membawa `WfhReport` — dipakai
 * `addMatcher` sehingga satu handler melayani submit/approve/reject/
 * metadata (semuanya mengembalikan resource yang sama, update response).
 */
const WFH_MUTATION_FULFILLED =
  /^wfh\/(submit|approve|reject)Report\/fulfilled$|^wfh\/updateReportMetadata\/fulfilled$/;
const WFH_MUTATION_SETTLED =
  /^wfh\/(submit|approve|reject)Report\/(pending|rejected)$|^wfh\/updateReportMetadata\/(pending|rejected)$/;

/** Aksi mutasi settled (pending|rejected) — payload adalah message string. */
interface WfhMutationSettled {
  type: string;
  payload?: unknown;
  error?: { message?: string };
}

const slice = createSlice({
  name: "wfh",
  initialState: initialWfhState,
  reducers: {
    /** Ganti query filter list tanpa menyentuh items/status. */
    setListQuery(state, action: PayloadAction<ListWfhReportsQuery>) {
      state.list.query = action.payload;
    },
    /** Ganti kolom/arah sort dari header tabel → selalu kembali ke halaman 1. */
    setListSort(
      state,
      action: PayloadAction<{
        sort: NonNullable<ListWfhReportsQuery["sort"]>;
        direction: "asc" | "desc";
      }>,
    ) {
      state.list.query = { ...state.list.query, ...action.payload, page: 1 };
    },
  },
  extraReducers: (builder) => {
    // Semua addCase lebih dulu; addMatcher HARUS setelahnya (aturan RTK).
    builder
      // ── List ──────────────────────────────────────────────────
      .addCase(fetchWfhReports.pending, (state, action) => {
        state.list.status = "loading";
        state.list.error = null;
        if (action.meta.arg) state.list.query = { ...state.list.query, ...action.meta.arg };
        // Catat requestId dispatch TERBARU — respons fetch lama yang balik
        // belakangan harus dibuang (ship review #4: race out-of-order, hal
        // 2 lambat menimpa hal 1 yang cepat).
        state.list.latestRequestId = action.meta.requestId;
      })
      .addCase(fetchWfhReports.fulfilled, (state, action) => {
        if (state.list.latestRequestId !== action.meta.requestId) return;
        state.list.status = "succeeded";
        state.list.items = action.payload.reports;
        state.list.meta = action.payload.meta;
        state.list.error = null;
      })
      .addCase(fetchWfhReports.rejected, (state, action) => {
        if (state.list.latestRequestId !== action.meta.requestId) return;
        state.list.status = "failed";
        state.list.error =
          (action.payload as string | undefined) ?? action.error.message ?? "Gagal memuat daftar.";
      })
      // ── Detail ────────────────────────────────────────────────
      .addCase(fetchWfhReport.pending, (state) => {
        state.current.status = "loading";
        state.current.error = null;
      })
      .addCase(fetchWfhReport.fulfilled, (state, action) => {
        state.current.status = "succeeded";
        state.current.report = action.payload;
        state.current.error = null;
      })
      .addCase(fetchWfhReport.rejected, (state, action) => {
        state.current.status = "failed";
        state.current.error =
          (action.payload as string | undefined) ?? action.error.message ?? "Gagal memuat laporan.";
      })
      // ── Delete ────────────────────────────────────────────────
      .addCase(deleteWfhReport.pending, (state) => {
        state.current.status = "loading";
        state.current.error = null;
      })
      .addCase(deleteWfhReport.fulfilled, (state, action) => {
        state.current.status = "succeeded";
        const idx = state.list.items.findIndex((r) => r.id === action.payload);
        if (idx !== -1) state.list.items.splice(idx, 1);
        if (state.current.report?.id === action.payload) state.current.report = null;
        state.current.error = null;
      })
      .addCase(deleteWfhReport.rejected, (state, action) => {
        state.current.status = "failed";
        state.current.error =
          (action.payload as string | undefined) ?? action.error.message ?? "Gagal menghapus laporan.";
      })
      // ── Mutasi WfhReport: update current + baris list yang cocok ──
      .addMatcher(
        (action): action is { type: string; payload: Messaged<WfhReport> } =>
          WFH_MUTATION_FULFILLED.test(action.type),
        (state, action) => {
          // `message` milik envelope toast — jangan bocor ke cache resource.
          const { message: _message, ...resource } = action.payload;
          state.current.status = "succeeded";
          state.current.report = resource;
          state.current.error = null;
          const idx = state.list.items.findIndex((r) => r.id === resource.id);
          if (idx !== -1) state.list.items[idx] = resource;
        },
      )
      .addMatcher(
        (action): action is WfhMutationSettled => WFH_MUTATION_SETTLED.test(action.type),
        (state, action) => {
          if (action.type.endsWith("/pending")) {
            state.current.status = "loading";
            state.current.error = null;
          } else {
            state.current.status = "failed";
            state.current.error =
              (action.payload as string | undefined) ?? action.error?.message ?? "Aksi gagal.";
          }
        },
      )
      // ── Sub-resource activity/absensi: resource utama berubah di backend ──
      // (attendances hadir di show, activity_count di list) tapi payload-nya
      // BUKAN WfhReport → jalur tunggal: pending→loading, fulfilled→succeeded
      // (halaman refetch detail), rejected→error tampil.
      .addMatcher(
        (action): action is WfhMutationSettled =>
          /^wfh\/(add|update|reorder|delete)(Activity|Activities|Attendance)\/pending$/.test(
            action.type,
          ),
        (state) => {
          state.current.status = "loading";
          state.current.error = null;
        },
      )
      .addMatcher(
        (action): action is { type: string } =>
          /^wfh\/(add|update|reorder|delete)(Activity|Activities|Attendance)\/fulfilled$/.test(
            action.type,
          ),
        (state) => {
          state.current.status = "succeeded";
          state.current.error = null;
        },
      )
      .addMatcher(
        (action): action is WfhMutationSettled =>
          /^wfh\/(add|update|reorder|delete)(Activity|Activities|Attendance)\/rejected$/.test(
            action.type,
          ),
        (state, action) => {
          state.current.status = "failed";
          state.current.error =
            (action.payload as string | undefined) ?? action.error?.message ?? "Aksi gagal.";
        },
      );
  },
});

export const { setListQuery, setListSort } = slice.actions;
export const wfhReducer = slice.reducer;

// ── Selectors ───────────────────────────────────────────────────────

/** Bentuk state minimal yang dibutuhkan selector (aman untuk RootState penuh). */
interface WithWfh {
  wfh: WfhState;
}

export const selectWfhList = (state: WithWfh): WfhListState => state.wfh.list;
export const selectWfhListItems = (state: WithWfh): WfhReport[] => state.wfh.list.items;
export const selectWfhListMeta = (state: WithWfh): PaginationMeta | null => state.wfh.list.meta;
export const selectWfhListQuery = (state: WithWfh): ListWfhReportsQuery => state.wfh.list.query;
export const selectWfhCurrent = (state: WithWfh): WfhCurrentState => state.wfh.current;
export const selectWfhCurrentReport = (state: WithWfh): WfhReport | null => state.wfh.current.report;