/**
 * Unit test MonitoringPage (modul wfh-monitoring — plan Task 5, komposisi T9).
 * Kontrak yang dijaga:
 * - pemilik `wfh.monitoring.view` melihat dua tab (Papan Harian, Semua Laporan);
 * - mount → `fetchWfhBoard` dengan tanggal hari ini (lokal); pindah tanggal →
 *   refetch;
 * - board tab = komposisi dashboard: kartu navigasi tanggal (ringkasan +
 *   prev/next + "Hari ini"), tren 7 hari + delta, donut kepatuhan, kartu
 *   "Perlu Perhatian" + dialog pengingat, grid kartu kepatuhan per tim
 *   (tanpa kartu "Tanpa Tim"), dan "Laporan Terbaru" ≤10 baris dengan
 *   hand-off "Lihat semua" yang membawa tanggal terpilih ke tab laporan;
 * - tombol PDF di kartu tim hanya untuk pemilik `wfh.report.export_pdf`
 *   (user sintetik view-only → tombol hilang); klik → `exportTeamWfhPdf`
 *   dengan `{date}` = tanggal efektif board;
 * - tab Semua Laporan: dibuka → `fetchAdminReports({})`; filter (status, tim,
 *   rentang tanggal) berada di dropdown "Filter" pada header kartu tabel dan
 *   baru dikirim saat "Terapkan" (reset ke halaman 1); `per_page` default
 *   (15) tidak dikirim; pagination mempertahankan filter aktif; per-page
 *   dikendalikan dari footer (rightSlot pagination);
 * - klik baris → `/wfh/:reportId`;
 * - gagal fetch (403/422) → pesan server tampil dan TIDAK lenyap saat pindah
 *   tab / refetch (regresi a602c46).
 * jsdom tidak punya createObjectURL/revokeObjectURL → stub seperti
 * pdf-download.test.tsx (dipakai jalur unduh PDF tim).
 */
import { beforeEach, describe, expect, it, vi } from "vitest";
import { cleanup, render, screen, waitFor, within } from "@testing-library/react";
import { ApiError } from "@/api/client";
import { userEvent, pickDate, pickSelect } from "@/test/portal";
import type { Mock } from "vitest";
import { Provider } from "react-redux";
import { MemoryRouter, Route, Routes, useLocation } from "react-router-dom";
import type {
  ListAdminReportsQuery,
  MonitoringUser,
  PaginationMeta,
  WfhMonitoringData,
  WfhReport,
} from "@/api/types";

vi.mock("@/api/wfh-monitoring", () => ({
  getWfhMonitoring: vi.fn(),
  adminListWfhReports: vi.fn(),
  exportTeamWfhPdf: vi.fn(),
  remindWfhUsers: vi.fn(),
}));

vi.mock("@/api/wfh-team", () => ({
  listTeams: vi.fn(),
}));

vi.mock("@/api/wfh", () => ({
  getWfhSessionConfig: vi.fn(),
}));

import * as wfhMonitoringApi from "@/api/wfh-monitoring";
import * as wfhTeamApi from "@/api/wfh-team";
import * as wfhApi from "@/api/wfh";
import { MonitoringPage } from "@/pages/wfh/MonitoringPage";
import { makeStore } from "@/store";
import { setUser } from "@/store/authSlice";

const mockedBoard = wfhMonitoringApi.getWfhMonitoring as unknown as Mock;
const mockedList = wfhMonitoringApi.adminListWfhReports as unknown as Mock;
const mockedPdf = wfhMonitoringApi.exportTeamWfhPdf as unknown as Mock;
const mockedRemind = wfhMonitoringApi.remindWfhUsers as unknown as Mock;
const mockedSessionConfig = wfhApi.getWfhSessionConfig as unknown as Mock;
const mockedListTeams = wfhTeamApi.listTeams as unknown as Mock;

const meta: PaginationMeta = { current_page: 1, last_page: 2, per_page: 15, total: 12 };

const tanpaTim: MonitoringUser = {
  id: 3,
  name: "Budi Santoso",
  team_id: null,
  team: null,
};

const belumLaporanTimA: MonitoringUser = {
  id: 4,
  name: "Eka Putri",
  team_id: 3,
  team: { id: 3, name: "Tim Aplikasi" },
};

const boardData: WfhMonitoringData = {
  date: todayLocal(),
  team_id: null,
  field_id: null,
  no_report: [belumLaporanTimA, tanpaTim],
  teams: [{ id: 3, name: "Tim Aplikasi", member_count: 2, submitted: 1, not_submitted: 1 }],
  stats: { total_members: 4, compliant: 2, non_compliant: 2, not_checked_in: 2 },
  trend: [
    { date: "2026-07-06", count: 1 },
    { date: "2026-07-07", count: 2 },
    { date: "2026-07-08", count: 3 },
    { date: "2026-07-09", count: 4 },
    { date: "2026-07-10", count: 2 },
  ],
  trend_delta: 12,
  attention_total: 2,
};

/** 12 laporan untuk kartu "Laporan Terbaru" (dipangkas ke 10 baris di UI). */
const recentReports: WfhReport[] = Array.from({ length: 12 }, (_, index) => ({
  id: 20 + index,
  user_id: 1,
  report_date: "2026-07-10",
  status: "pending",
  activity_count: 1,
}));
const recentMeta: PaginationMeta = { current_page: 1, last_page: 2, per_page: 10, total: 12 };

const reportA: WfhReport = {
  id: 10,
  user_id: 1,
  report_date: "2026-08-10",
  status: "pending",
  activity_count: 2,
};

const userAdmin = {
  id: 1,
  name: "Admin Utama",
  nip: "197001012000031001",
  email: "admin@kominfo.go.id",
  phone: null,
  position: "Administrator",
  rank: "Pembina Utama Muda",
  signature_url: null,
  must_change_password: false,
  is_active: true,
  roles: ["admin"],
  permissions: ["wfh.monitoring.view", "wfh.report.export_pdf"],
};

/** User sintetik: pemegang `monitoring.view` TANPA `export_pdf` (bukan role seeder). */
const userViewOnly = {
  ...userAdmin,
  id: 9,
  name: "Pengamat Only",
  roles: ["kepala_bidang"],
  permissions: ["wfh.monitoring.view"],
};

/** Kepala tim sintetik: pemegang monitoring.view TANPA export_pdf. */
const userKepalaTim = {
  ...userAdmin,
  id: 10,
  name: "Kepala Tim Utama",
  roles: ["kepala_tim"],
  permissions: ["wfh.monitoring.view"],
};

/** Staf pemegang monitoring.view — backend menolak detail tim untuk SEMUA id eksplisit. */
const userStafViewer = {
  ...userAdmin,
  id: 11,
  name: "Staf Pengamat",
  roles: ["staf"],
  permissions: ["wfh.monitoring.view"],
};

const teamResource = { id: 3, name: "Tim Aplikasi", leader_id: 5, field_id: 1 };
const teamResourceLain = { id: 4, name: "Tim Jaringan", leader_id: 6, field_id: 1 };

/** Hari ini (zona lokal) — sama seperti helper di komponen, proses yang sama. */
function todayLocal(): string {
  const d = new Date();
  const m = String(d.getMonth() + 1).padStart(2, "0");
  const day = String(d.getDate()).padStart(2, "0");
  return `${d.getFullYear()}-${m}-${day}`;
}
/** Probe lokasi: merekam location.state rute detail untuk asersi. */
let detailLocationState: unknown = null;

/** Probe query string halaman monitoring (kontrak `?date=`): dirender ke DOM
 *  agar asersi memakai lokasi router sungguhan, bukan `window.location`. */
function SearchProbe(): React.JSX.Element {
  return <span data-testid="location-search">{useLocation().search}</span>;
}

/** renderPage dengan user khusus (default: admin pemegang 2 permission). */
function renderPageAs(user: typeof userAdmin = userAdmin, entry = "/monitoring") {
  const store = makeStore();
  store.dispatch(setUser(user));

  render(
    <Provider store={store}>
      <MemoryRouter initialEntries={[entry]}>
        <Routes>
          <Route
            path="/monitoring"
            element={
              <>
                <MonitoringPage />
                <SearchProbe />
              </>
            }
          />
          <Route path="/wfh/:reportId" element={<DetailStateProbe />} />
        </Routes>
      </MemoryRouter>
    </Provider>,
  );

  return store;
}


beforeEach(() => {
  vi.clearAllMocks();
  mockedBoard.mockResolvedValue(boardData);
  // Fetch "Laporan Terbaru" selalu membawa `date`; fetch tab Semua Laporan
  // tidak pernah membawanya → dua hasil berbeda dari satu mock.
  mockedList.mockImplementation((query: ListAdminReportsQuery = {}) =>
    query.date !== undefined
      ? Promise.resolve({ reports: recentReports, meta: recentMeta })
      : Promise.resolve({ reports: [reportA], meta }),
  );
  mockedPdf.mockResolvedValue(new Blob(["pdf"], { type: "application/pdf" }));
  mockedRemind.mockResolvedValue({ sent: 1 });
  mockedSessionConfig.mockResolvedValue({ sessions: ["pagi", "siang", "sore"], allowed_days: [1, 2, 3, 4, 5] });
  mockedListTeams.mockResolvedValue([teamResource, teamResourceLain]);

  URL.createObjectURL = vi.fn(() => `blob:stub-${Math.random().toString(36).slice(2)}`);
  URL.revokeObjectURL = vi.fn();
  vi.spyOn(HTMLAnchorElement.prototype, "click").mockImplementation(() => {});
});

/** Buka tab "Semua Laporan" dan tunggu fetch tab-nya selesai. */
async function openReportsTab() {
  await userEvent.click(screen.getByTestId("monitoring-tab-reports"));
  await waitFor(() => {
    expect(mockedList).toHaveBeenLastCalledWith({});
  });
}

/** Buka dropdown filter (kontrol status/tim/tanggal berada di dalamnya). */
async function openFilter() {
  await userEvent.click(screen.getByTestId("monitoring-filter-trigger"));
}

/** Kosongkan DateInput lewat tombol hapus (no-op bila memang sudah kosong).
 * Clear button adalah sibling trigger (bukan nested), ship review #12. */
async function clearDate(label: string) {
  const trigger = screen.getByLabelText(label);
  const clearBtn = trigger.parentElement?.querySelector<HTMLButtonElement>(
    'button[aria-label="hapus tanggal"]',
  );
  if (clearBtn) await userEvent.click(clearBtn);
}


/** Tombol paginasi halaman (aria-label), bukan navigasi kalender/popover. */
function pageButton(name: "Berikutnya" | "Sebelumnya"): HTMLElement {
  return screen.getByRole("button", { name });
}

describe("MonitoringPage — tab & papan harian", () => {
  it("pemilik monitoring.view melihat kedua tab; tab papan aktif default", async () => {
    renderPageAs();

    const boardTab = screen.getByTestId("monitoring-tab-board");
    const listTab = screen.getByTestId("monitoring-tab-reports");
    expect(boardTab.getAttribute("aria-selected")).toBe("true");
    expect(listTab.getAttribute("aria-selected")).toBe("false");

    // Board tab aktif: fetch board berjalan, list belum.
    await waitFor(() => {
      expect(mockedBoard).toHaveBeenCalledTimes(1);
    });
    expect(mockedBoard).toHaveBeenCalledWith({ date: todayLocal() });
    // Fetch "Laporan Terbaru" berjalan dengan tanggal efektif board; fetch
    // tab Semua Laporan (query polos) belum.
    expect(mockedList).toHaveBeenCalledWith({
      per_page: 10,
      sort: "report_date",
      direction: "desc",
      date: todayLocal(),
    });
    expect(mockedList).not.toHaveBeenCalledWith({});
  });

  it("board renders date navigation with summary counts", async () => {
    renderPageAs();

    // Ringkasan dari stats: 2 belum lapor.
    expect(await screen.findByText("2 belum lapor")).toBeTruthy();
    expect(screen.getByRole("button", { name: "Hari sebelumnya" })).toBeTruthy();
    expect(screen.getByRole("button", { name: "Hari berikutnya" })).toBeTruthy();
    expect(screen.getByRole("button", { name: "Hari ini" })).toBeTruthy();
  });

  it("board renders trend, donut, and attention sections", async () => {
    renderPageAs();

    expect(await screen.findByTestId("trend-chart")).toBeTruthy();
    expect(screen.getByTestId("trend-delta").textContent).toContain("+12%");
    expect(screen.getByTestId("compliance-donut")).toBeTruthy();
    expect(screen.getByTestId("donut-percent").textContent).toBe("50%");
    expect(screen.getByTestId("attention-badge").textContent).toBe("2 orang");
    expect(screen.getByRole("button", { name: "Lihat detail" })).toBeTruthy();
  });

  it("attention dialog opens and sends reminders", async () => {
    renderPageAs();
    await screen.findByTestId("attention-badge");

    await userEvent.click(screen.getByRole("button", { name: "Lihat detail" }));
    expect(await screen.findByRole("dialog")).toBeTruthy();

    await userEvent.click(screen.getByLabelText(/pilih eka putri/i));
    await userEvent.click(screen.getByRole("button", { name: "Kirim Pengingat (1)" }));

    await waitFor(() => {
      expect(mockedRemind).toHaveBeenCalledWith({ user_ids: [4], date: todayLocal() });
    });
  });

  it("team cards render per team without Tanpa Tim card", async () => {
    renderPageAs();

    const card = await screen.findByTestId("team-compliance-3");
    expect(within(card).getByText("Tim Aplikasi")).toBeTruthy();
    expect(within(card).getByText("2 anggota")).toBeTruthy();
    expect(within(card).getByTestId("team-stat-submitted").textContent).toBe("1 Sudah lapor");
    expect(within(card).getByTestId("team-stat-not-submitted").textContent).toBe("1 Belum lapor");

    // User tanpa tim tidak mendapat kartu sintetis (baris "Tanpa Tim" di
    // kartu Perlu Perhatian boleh ada).
    expect(within(card).queryByText("Tanpa Tim")).toBeNull();
    expect(screen.queryByTestId("team-compliance-none")).toBeNull();
  });

  it("board: pindah tanggal → refetch dengan tanggal baru", async () => {
    renderPageAs();
    await screen.findByTestId("trend-chart");

    await pickDate(screen.getByLabelText("Tanggal papan"), "2026-07-11");

    await waitFor(() => {
      expect(mockedBoard).toHaveBeenLastCalledWith({ date: "2026-07-11" });
    });
  });

  it("board: hapus tanggal → refetch dengan tanggal hari ini (bukan merge kosong)", async () => {
    // Ship review #33 B2: fetchWfhBoard({}) vs the board pending reducer's
    // MERGE left board.query.date pointing at the cleared-but-stale date
    // while board.data resolved to today — DateNavigation, Laporan Terbaru
    // and the "Lihat semua" hand-off all used the old date.
    renderPageAs();
    await screen.findByTestId("trend-chart");

    await pickDate(screen.getByLabelText("Tanggal papan"), "2026-07-11");
    await waitFor(() => {
      expect(mockedBoard).toHaveBeenLastCalledWith({ date: "2026-07-11" });
    });

    await userEvent.click(screen.getByLabelText("hapus tanggal"));

    const today = new Intl.DateTimeFormat("en-CA", {
      year: "numeric",
      month: "2-digit",
      day: "2-digit",
    }).format(new Date());
    await waitFor(() => {
      expect(mockedBoard).toHaveBeenLastCalledWith({ date: today });
    });
    // Hand-off memakai tanggal efektif baru, bukan tanggal basi.
    await userEvent.click(screen.getByRole("button", { name: /lihat semua/i }));
    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith(
        expect.objectContaining({ date_from: today, date_to: today, page: 1 }),
      );
    });
  });

  it("hand-off: per_page dan sort setelahnya tetap membawa rentang hand-off", async () => {
    // Ship review #33 T1: the R5 fix (per_page reset on hand-off) shipped
    // without a locking test, and hand-off → sort coverage was missing —
    // the review-#28 interaction-order class, one level deeper.
    renderPageAs();
    await screen.findByTestId("trend-chart");

    await pickDate(screen.getByLabelText("Tanggal papan"), "2026-07-11");
    await waitFor(() => {
      expect(mockedBoard).toHaveBeenLastCalledWith({ date: "2026-07-11" });
    });

    await userEvent.click(screen.getByRole("button", { name: /lihat semua/i }));
    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({
        date_from: "2026-07-11",
        date_to: "2026-07-11",
        page: 1,
      });
    });

    // per_page after hand-off: range must survive, page resets to 1.
    await pickSelect("Per halaman", "25");
    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({
        date_from: "2026-07-11",
        date_to: "2026-07-11",
        per_page: 25,
        page: 1,
      });
    });

    // sort after hand-off: range must survive, direction flips to asc.
    await userEvent.click(screen.getByRole("button", { name: /^tanggal$/i }));
    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({
        date_from: "2026-07-11",
        date_to: "2026-07-11",
        per_page: 25,
        sort: "report_date",
        direction: "asc",
        page: 1,
      });
    });
  });
});

/** `?date=` pada URL: mount menghidrasi papan dari query, ganti tanggal
 *  menulis ulang query (replace) — keputusan owner di design doc 2026-12-05. */
describe("MonitoringPage — tanggal papan di URL", () => {
  it("mount dengan ?date= valid → fetch board memakai tanggal itu", async () => {
    renderPageAs(userAdmin, "/monitoring?date=2026-12-01");

    await waitFor(() => {
      expect(mockedBoard).toHaveBeenCalledTimes(1);
    });
    expect(mockedBoard).toHaveBeenCalledWith({ date: "2026-12-01" });
    // Sumber kebenaran tetap Redux: "Laporan Terbaru" ikut tanggal URL.
    expect(mockedList).toHaveBeenCalledWith(
      expect.objectContaining({ date: "2026-12-01" }),
    );
  });

  it("mount dengan ?date= tidak valid → jatuh ke hari ini", async () => {
    renderPageAs(userAdmin, "/monitoring?date=bukan-tanggal");

    await waitFor(() => {
      expect(mockedBoard).toHaveBeenCalledTimes(1);
    });
    expect(mockedBoard).toHaveBeenCalledWith({ date: todayLocal() });
  });

  it("mount dengan ?date= tanggal kalender mustahil → jatuh ke hari ini", async () => {
    // Ship review #49 B6: `2026-02-30` lolos regex format tapi bukan tanggal
    // nyata; board tidak boleh mengirimnya ke API.
    renderPageAs(userAdmin, "/monitoring?date=2026-02-30");

    await waitFor(() => {
      expect(mockedBoard).toHaveBeenCalledTimes(1);
    });
    expect(mockedBoard).toHaveBeenCalledWith({ date: todayLocal() });
  });

  it("pindah tanggal lewat navigasi → URL ditulis ulang dengan tanggal baru", async () => {
    renderPageAs(userAdmin, "/monitoring?date=2026-07-10");
    await waitFor(() => {
      expect(mockedBoard).toHaveBeenLastCalledWith({ date: "2026-07-10" });
    });
    await screen.findByTestId("trend-chart");

    // Tanggal di masa depan ditolak tombol next (maxDate) — mundur dulu satu
    // hari agar tombol aktif.
    await userEvent.click(screen.getByRole("button", { name: "Hari sebelumnya" }));

    await waitFor(() => {
      expect(mockedBoard).toHaveBeenLastCalledWith({ date: "2026-07-09" });
    });
    expect(screen.getByTestId("location-search").textContent).toBe("?date=2026-07-09");
  });
});

describe("MonitoringPage — ekspor PDF tim", () => {
  it("tombol PDF di kartu tim; klik → exportTeamWfhPdf dgn tanggal board", async () => {
    renderPageAs();
    await screen.findByTestId("team-compliance-3");

    const card = screen.getByTestId("team-compliance-3");
    await userEvent.click(within(card).getByRole("button", { name: /unduh pdf/i }));

    await waitFor(() => {
      expect(mockedPdf).toHaveBeenCalledWith(3, { date: todayLocal() });
    });
  });

  it("user pemegang monitoring.view TANPA export_pdf → semua tombol PDF tersembunyi", async () => {
    renderPageAs(userViewOnly);
    await screen.findByTestId("team-compliance-3");

    expect(screen.queryByRole("button", { name: /unduh pdf/i })).toBeNull();
  });

  it("regresi H2: exportTeamWfhPdf gagal 422 → pesan server tampil dekat tombol", async () => {
    mockedPdf.mockRejectedValue(
      new ApiError("validation", "Penandatangan belum atur tanda tangan.", { status: 422 }),
    );
    renderPageAs();
    await screen.findByTestId("team-compliance-3");

    const card = screen.getByTestId("team-compliance-3");
    await userEvent.click(within(card).getByRole("button", { name: /unduh pdf/i }));

    expect(await within(card).findByText(/penandatangan belum atur tanda tangan/i)).toBeTruthy();
  });
});

describe("MonitoringPage — tautan detail tim (gate per role)", () => {
  /**
   * Ship review #50 B1: gate lama hanya kepala bidang/kepala tim, sehingga
   * admin — yang backend izinkan membuka SETIAP tim — kehilangan tautan.
   * Wiring halaman→kartu juga belum pernah diuji: regresi di predikat
   * halaman lolos hijau meski test kartu tetap lulus.
   */
  it("admin melihat tautan detail tim untuk SETIAP kartu", async () => {
    renderPageAs(userAdmin);
    await screen.findByTestId("team-compliance-3");

    expect(screen.getByTestId("team-detail-3").getAttribute("href")).toBe(
      `/monitoring/teams/3?date=${todayLocal()}`,
    );
  });

  it("kepala bidang dan kepala tim melihat tautan detail tim", async () => {
    renderPageAs(userViewOnly);
    await screen.findByTestId("team-compliance-3");
    expect(screen.getByTestId("team-detail-3")).toBeTruthy();

    cleanup();
    renderPageAs(userKepalaTim);
    await screen.findByTestId("team-compliance-3");
    expect(screen.getByTestId("team-detail-3")).toBeTruthy();
  });

  /**
   * Ship review #53 INFO: the gate now requires the PERMISSION
   * (`wfh.monitoring.view`) AND the role. A role-holder whose permission
   * was revoked must not see a link whose every open ends 403 — the two
   * existing "kepala melihat tautan" tests carry the permission, so this
   * half of the conjunction needs its own actors.
   */
  it("kepala TANPA monitoring.view tidak melihat tautan detail tim", async () => {
    renderPageAs({ ...userViewOnly, permissions: [] });
    await screen.findByTestId("team-compliance-3");
    expect(screen.queryByTestId("team-detail-3")).toBeNull();

    cleanup();
    renderPageAs({ ...userKepalaTim, permissions: [] });
    await screen.findByTestId("team-compliance-3");
    expect(screen.queryByTestId("team-detail-3")).toBeNull();
  });


  it("staf pemegang monitoring.view tidak melihat tautan yang selalu 403", async () => {
    renderPageAs(userStafViewer);
    const card = await screen.findByTestId("team-compliance-3");

    expect(screen.queryByTestId("team-detail-3")).toBeNull();
    expect(within(card).queryByText("Lihat detail")).toBeNull();
  });
});

describe("MonitoringPage — Laporan Terbaru", () => {
  it("recent reports show at most ten rows with dynamic subtitle", async () => {
    renderPageAs();

    // Fetch khusus Laporan Terbaru: per_page 10 + sort report_date desc + date.
    await waitFor(() => {
      expect(mockedList).toHaveBeenCalledWith({
        per_page: 10,
        sort: "report_date",
        direction: "desc",
        date: todayLocal(),
      });
    });

    // 12 laporan di mock → maksimal 10 baris ter-render.
    await screen.findByTestId("wfh-report-row-20");
    const renderedRows = recentReports
      .map((r) => screen.queryByTestId(`wfh-report-row-${r.id}`))
      .filter(Boolean);
    expect(renderedRows).toHaveLength(10);

    // Subtitle dinamis: tanggal board = hari ini → "hari ini".
    expect(screen.getByText("12 laporan masuk hari ini")).toBeTruthy();
  });

  it("lihat_semua_applies_selected_date_to_reports_tab", async () => {
    renderPageAs();
    await screen.findByTestId("wfh-report-row-20");

    // Pilih tanggal lain di papan dulu → hand-off harus membawa tanggal itu,
    // bukan tanggal fetch awal.
    await pickDate(screen.getByLabelText("Tanggal papan"), "2026-07-11");
    await waitFor(() => {
      expect(mockedBoard).toHaveBeenLastCalledWith({ date: "2026-07-11" });
    });
    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({
        per_page: 10,
        sort: "report_date",
        direction: "desc",
        date: "2026-07-11",
      });
    });

    await userEvent.click(screen.getByRole("button", { name: "Lihat semua" }));

    // Tab Semua Laporan aktif dan fetch-nya membawa rentang tanggal terpilih.
    expect(screen.getByTestId("monitoring-tab-reports").getAttribute("aria-selected")).toBe("true");
    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({
        date_from: "2026-07-11",
        date_to: "2026-07-11",
        page: 1,
      });
    });
  });

  it("fetch recent gagal → fallback UI, board tetap utuh", async () => {
    // Ship review #35 (test-engineer Gap-5): jalur `recent.status === "failed"`
    // belum pernah diuji — kartu harus menyajikan fallback, bukan kosong
    // diam-diam, dan papan tidak boleh ikut gagal.
    mockedList.mockImplementation((query: ListAdminReportsQuery = {}) =>
      query.date !== undefined
        ? Promise.reject(new ApiError("http", "boom", { status: 500 }))
        : Promise.resolve({ reports: [reportA], meta }),
    );
    renderPageAs();

    await screen.findByText("Laporan terbaru tidak dapat dimuat.");
    // Papan tetap termuat — kegagalan recent tidak menelan board.
    expect(screen.getByLabelText("Tanggal papan")).toBeTruthy();
    expect(screen.queryByTestId("monitoring-board-error")).toBeNull();
  });

  it("subtitle recent menyebut tanggal papan saat bukan hari ini", async () => {
    // Ship review #35 (test-engineer Gap-4): varian subtitle non-hari-ini
    // (formatLongDate) belum pernah diassert.
    renderPageAs();
    await screen.findByTestId("wfh-report-row-20");

    // Board refetch melaporkan tanggal terpilih → subtitle recent memakai
    // formatLongDate, bukan label "hari ini". Pasang mock SEBELUM memilih
    // tanggal agar refetch tidak menangkap boardData lama.
    mockedBoard.mockResolvedValue({ ...boardData, date: "2026-07-11" });
    await pickDate(screen.getByLabelText("Tanggal papan"), "2026-07-11");
    await waitFor(() => {
      expect(mockedBoard).toHaveBeenLastCalledWith({ date: "2026-07-11" });
    });
    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({
        per_page: 10,
        sort: "report_date",
        direction: "desc",
        date: "2026-07-11",
      });
    });

    const subtitle = await screen.findByText(/laporan masuk/);
    expect(subtitle.textContent).toContain("11 Juli 2026");
  });

  it("respons recent yang datang terlambat untuk tanggal lama tidak menimpa kartu", async () => {
    // Ship review #39 (test-engineer Medium): the `cancelled` cleanup flag in
    // the recent effect is the same out-of-order class pinned for the slice
    // list, but it had no test. Resolve the OLD date's request only after
    // the board moved on; the card must keep the newer date's reports.
    const pending: {
      resolve?: (value: { reports: WfhReport[]; meta: PaginationMeta }) => void;
    } = {};
    mockedList.mockImplementation((query: ListAdminReportsQuery = {}) => {
      if (query.date === todayLocal()) {
        return new Promise<{ reports: WfhReport[]; meta: PaginationMeta }>((resolve) => {
          pending.resolve = resolve;
        });
      }
      if (query.date !== undefined) {
        return Promise.resolve({
          reports: [{ ...reportA, id: 999, report_date: "2026-07-11" }],
          meta: recentMeta,
        });
      }
      return Promise.resolve({ reports: [reportA], meta });
    });

    renderPageAs();
    // Board refetch melaporkan tanggal terpilih (subtitle + kartu tim),
    // seperti test tetangga "subtitle recent ...".
    mockedBoard.mockResolvedValue({ ...boardData, date: "2026-07-11" });
    // Tunggu papan ter-mount: label baru ada setelah board succeeded.
    await pickDate(await screen.findByLabelText("Tanggal papan"), "2026-07-11");
    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({
        per_page: 10,
        sort: "report_date",
        direction: "desc",
        date: "2026-07-11",
      });
    });

    // The stale (today) response lands last; the card must NOT show it.
    pending.resolve?.({ reports: recentReports, meta: recentMeta });

    const row = await screen.findByTestId("wfh-report-row-999");
    expect(row).toBeTruthy();
    expect(screen.queryByTestId("wfh-report-row-20")).toBeNull();
    expect(screen.getByText(/laporan masuk/).textContent).toContain("11 Juli 2026");
  });
});

describe("MonitoringPage — Semua Laporan", () => {
  it("dibuka → fetchAdminReports({}) dan baris ter-render; klik baris → /wfh/:id", async () => {
    renderPageAs();
    await openReportsTab();

    expect(mockedList).toHaveBeenCalledWith({});
    expect(await screen.findByTestId("wfh-report-row-10")).toBeTruthy();

    // Kolom Status WFH: pill per sesi aktif tampil di tabel admin juga.
    expect(screen.getByRole("columnheader", { name: "Status WFH" })).toBeTruthy();
    expect(screen.getByRole("columnheader", { name: "Kegiatan" })).toBeTruthy();
    expect(screen.getByTestId("wfh-attendance-status")).toBeTruthy();
    // Monitoring tidak mengirim prop `actions` → tanpa kolom Aksi (opt-in).
    expect(screen.queryByRole("columnheader", { name: "Aksi" })).toBeNull();
    expect(screen.queryByRole("button", { name: "Aksi" })).toBeNull();
    expect(screen.getByLabelText("Pagi belum absen")).toBeTruthy();

    await userEvent.click(screen.getByTestId("wfh-report-row-10"));
    expect(await screen.findByText("wfh-detail-stub")).toBeTruthy();

    // Detail harus tahu dari mana ia dibuka agar tombol back kembali ke sini.
    expect(detailLocationState).toEqual({ from: "/monitoring" });
  });

  it("Terapkan: status + tim + pasangan tanggal → satu query + halaman 1", async () => {
    renderPageAs();
    await openReportsTab();
    await openFilter();

    await pickSelect("Status", "approved");
    await pickSelect("Tim", "Tim Aplikasi");
    await pickDate(screen.getByLabelText("Dari tanggal"), "2026-07-01");
    await pickDate(screen.getByLabelText("Sampai tanggal"), "2026-07-31");

    await userEvent.click(screen.getByRole("button", { name: /terapkan/i }));

    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({
        status: "approved",
        team_id: 3,
        date_from: "2026-07-01",
        date_to: "2026-07-31",
        page: 1,
      });
    });
  });

  it("Terapkan menghapus per_page terpilih (reset yang disengaja)", async () => {
    // Ship review #33 T10: the reset is deliberate (footer select must not
    // lie), so the negative behaviour needs a pin — a future "preserve
    // per_page" merge should break this test, not silently ship.
    renderPageAs();
    await openReportsTab();

    await pickSelect("Per halaman", "25");
    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({ per_page: 25, page: 1 });
    });

    await openFilter();
    await pickSelect("Status", "approved");
    await userEvent.click(screen.getByRole("button", { name: /terapkan/i }));

    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({ status: "approved", page: 1 });
    });
  });

  it("kebersihan query rentang: from saja terkirim, kosong = semua; per_page 15 default tak dikirim", async () => {
    renderPageAs();
    await openReportsTab();

    // from tanpa to → date_from saja terkirim.
    await openFilter();
    await pickDate(screen.getByLabelText("Dari tanggal"), "2026-07-01");
    await userEvent.click(screen.getByRole("button", { name: /terapkan/i }));
    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({ date_from: "2026-07-01", page: 1 });
    });

    // from dikosongkan → tidak ada filter tanggal terkirim.
    await openFilter();
    await clearDate("Dari tanggal");
    await userEvent.click(screen.getByRole("button", { name: /terapkan/i }));
    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({ page: 1 });
    });
  });

  it("pagination mempertahankan filter aktif; Terapkan mengembalikan ke halaman 1", async () => {
    renderPageAs();
    await openReportsTab();
    await openFilter();

    await pickSelect("Status", "pending");
    await userEvent.click(screen.getByRole("button", { name: /terapkan/i }));
    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({ status: "pending", page: 1 });
    });
    await userEvent.click(pageButton("Berikutnya"));
    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({ status: "pending", page: 2 });
    });

    // Terapkan lagi → reset ke halaman 1.
    await openFilter();
    await userEvent.click(screen.getByRole("button", { name: /terapkan/i }));
    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({ status: "pending", page: 1 });
    });
  });

  it("regresi H1: filter rentang dikosongkan tidak bocor ke pagination berikutnya", async () => {
    renderPageAs();
    await openReportsTab();

    await openFilter();

    // 1. terapkan filter rentang…
    await pickDate(screen.getByLabelText("Dari tanggal"), "2026-07-01");
    await pickDate(screen.getByLabelText("Sampai tanggal"), "2026-07-31");
    await userEvent.click(screen.getByRole("button", { name: /terapkan/i }));
    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({
        date_from: "2026-07-01",
        date_to: "2026-07-31",
        page: 1,
      });
    });

    // 2. kosongkan rentang, terapkan ulang…
    await openFilter();
    await clearDate("Dari tanggal");
    await clearDate("Sampai tanggal");
    await userEvent.click(screen.getByRole("button", { name: /terapkan/i }));
    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({ page: 1 });
    });

    // 3. pagination HARUS memakai query baru (tanpa rentang), bukan rentang basi.
    await userEvent.click(pageButton("Berikutnya"));
    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({ page: 2 });
    });
  });

  it("M2 regresi: opsi Semua status & Semua tim mengembalikan filter ke semua", async () => {
    renderPageAs();
    await openReportsTab();
    await openFilter();

    // Set filter aktif…
    await pickSelect("Status", "approved");
    await pickSelect("Tim", "Tim Aplikasi");
    await userEvent.click(screen.getByRole("button", { name: /terapkan/i }));
    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({
        status: "approved",
        team_id: 3,
        page: 1,
      });
    });

    // …lalu reset keduanya lewat opsi "Semua" dan terapkan ulang.
    await openFilter();
    await pickSelect("Status", "Semua status");
    await pickSelect("Tim", "Semua tim");
    await userEvent.click(screen.getByRole("button", { name: /terapkan/i }));
    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({ page: 1 });
    });
  });

  it("list kosong → empty state bahasa Indonesia", async () => {
    mockedList.mockResolvedValue({ reports: [], meta: { ...meta, total: 0, last_page: 1 } });
    renderPageAs();
    await openReportsTab();

    expect(await screen.findByText(/belum ada laporan wfh/i)).toBeTruthy();
    expect(screen.queryByTestId("wfh-report-row-10")).toBeNull();
  });

  it("dropdown tim memakai listTeams pinjaman (bukan duplikasi)", async () => {
    renderPageAs();
    await openReportsTab();
    expect(mockedListTeams).toHaveBeenCalledTimes(1);
    await openFilter();
    await userEvent.click(screen.getByLabelText("Tim"));
    expect(await screen.findByRole("option", { name: "Tim Aplikasi" })).toBeTruthy();
    expect(screen.getByRole("option", { name: "Tim Jaringan" })).toBeTruthy();
    await userEvent.keyboard("{Escape}");

  });

  it("Per halaman → fetch dengan per_page baru, filter aktif tetap, halaman 1", async () => {
    renderPageAs();
    await openReportsTab();
    await openFilter();

    await pickSelect("Status", "approved");
    await userEvent.click(screen.getByRole("button", { name: /terapkan/i }));
    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({ status: "approved", page: 1 });
    });

    // Paginasi ke halaman 2 dulu, lalu ubah per_page — harus balik ke halaman 1.
    await userEvent.click(pageButton("Berikutnya"));
    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({ status: "approved", page: 2 });
    });

    await pickSelect("Per halaman", "25");
    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({
        status: "approved",
        per_page: 25,
        page: 1,
      });
    });
  });

  /** Regresi wiring sort (commit e5e1cdd): spread `date_to` di applyPerPage
   *  tertimpa spread sort — ganti per halaman tidak boleh menghapus filter
   *  rentang atas. */
  it("Per halaman tetap membawa rentang tanggal aktif (date_to tidak hilang)", async () => {
    renderPageAs();
    await openReportsTab();
    await openFilter();

    await pickDate(screen.getByLabelText("Dari tanggal"), "2026-07-01");
    await pickDate(screen.getByLabelText("Sampai tanggal"), "2026-07-31");
    await userEvent.click(screen.getByRole("button", { name: /terapkan/i }));
    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({
        date_from: "2026-07-01",
        date_to: "2026-07-31",
        page: 1,
      });
    });

    await pickSelect("Per halaman", "25");
    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({
        date_from: "2026-07-01",
        date_to: "2026-07-31",
        per_page: 25,
        page: 1,
      });
    });
  });

});

describe("MonitoringPage — sort kolom", () => {
  it("klik header Tanggal → refetch report_date asc + aria-sort ascending", async () => {
    renderPageAs();
    await openReportsTab();
    await screen.findByTestId("wfh-report-row-10");
    mockedList.mockClear();

    await userEvent.click(screen.getByRole("button", { name: /^tanggal$/i }));

    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({
        sort: "report_date",
        direction: "asc",
        page: 1,
      });
    });
    const header = screen.getByRole("columnheader", { name: /^tanggal/i });
    expect(header.getAttribute("aria-sort")).toBe("ascending");
  });

  it("klik header aktif men-toggle arah ke desc", async () => {
    renderPageAs();
    await openReportsTab();
    await screen.findByTestId("wfh-report-row-10");

    await userEvent.click(screen.getByRole("button", { name: /^status$/i }));
    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({
        sort: "status",
        direction: "asc",
        page: 1,
      });
    });

    await userEvent.click(screen.getByRole("button", { name: /^status$/i }));
    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({
        sort: "status",
        direction: "desc",
        page: 1,
      });
    });
  });

  it("sort dari halaman 2 → page 1 dengan filter aktif; Terapkan tidak menghapus sort", async () => {
    renderPageAs();
    await openReportsTab();
    await openFilter();
    await pickSelect("Status", "pending");
    await userEvent.click(screen.getByRole("button", { name: /terapkan/i }));
    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({ status: "pending", page: 1 });
    });

    await userEvent.click(pageButton("Berikutnya"));
    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({ status: "pending", page: 2 });
    });

    await userEvent.click(screen.getByRole("button", { name: /^tanggal$/i }));
    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({
        status: "pending",
        sort: "report_date",
        direction: "asc",
        page: 1,
      });
    });

    // Filter baru tetap membawa sort aktif (pending reducer mengganti query).
    await openFilter();
    await pickSelect("Status", "approved");
    await userEvent.click(screen.getByRole("button", { name: /terapkan/i }));
    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({
        status: "approved",
        sort: "report_date",
        direction: "asc",
        page: 1,
      });
    });
  });

  it("pagination dan per-page membawa sort aktif", async () => {
    renderPageAs();
    await openReportsTab();
    await screen.findByTestId("wfh-report-row-10");

    await userEvent.click(screen.getByRole("button", { name: /^tanggal$/i }));
    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({
        sort: "report_date",
        direction: "asc",
        page: 1,
      });
    });

    await userEvent.click(pageButton("Berikutnya"));
    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({
        sort: "report_date",
        direction: "asc",
        page: 2,
      });
    });

    await pickSelect("Per halaman", "25");
    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({
        sort: "report_date",
        direction: "asc",
        per_page: 25,
        page: 1,
      });
    });
  });
});

describe("MonitoringPage — regresi visibilitas error (a602c46)", () => {
  it("board 403 → pesan tampil dan TETAP tampil setelah pindah tab & kembali", async () => {
    mockedBoard.mockRejectedValueOnce(
      new ApiError("http", "This action is unauthorized.", { status: 403 }),
    );
    renderPageAs();

    const alert = await screen.findByTestId("monitoring-board-error");
    expect(alert.textContent).toContain("This action is unauthorized.");

    await userEvent.click(screen.getByTestId("monitoring-tab-reports"));
    await waitFor(() => {
      expect(mockedList).toHaveBeenCalledWith({});
    });
    await userEvent.click(screen.getByTestId("monitoring-tab-board"));

    expect(screen.getByTestId("monitoring-board-error")).toBeTruthy();
  });

  it("list 422 → pesan server tampil dan selamat dari pindah tab", async () => {
    // Reject hanya fetch tab Semua Laporan (query polos), bukan fetch
    // Laporan Terbaru yang membawa `date`.
    mockedList.mockImplementation((query: ListAdminReportsQuery = {}) =>
      query.date === undefined
        ? Promise.reject(
            new ApiError("http", "User tidak terhubung dengan bidang manapun.", { status: 422 }),
          )
        : Promise.resolve({ reports: recentReports, meta: recentMeta }),
    );
    renderPageAs();
    await openReportsTab();

    const alert = await screen.findByTestId("monitoring-list-error");
    expect(alert.textContent).toContain("User tidak terhubung dengan bidang manapun.");

    await userEvent.click(screen.getByTestId("monitoring-tab-board"));
    await userEvent.click(screen.getByTestId("monitoring-tab-reports"));

    expect(screen.getByTestId("monitoring-list-error")).toBeTruthy();
  });
});

/** Komponen stub yang merekam location.state rute detail. */
function DetailStateProbe(): React.JSX.Element {
  detailLocationState = useLocation().state;
  return <div>wfh-detail-stub</div>;
}

/** Ship review #28: commit e5e1cdd dropped `per_page` from fetchPage, so
 *  after choosing a per-page size the next pagination silently fell back
 *  to the server default (15) while the select still showed the old value
 *  (same desync class as #22/#23). */
describe("MonitoringPage — pagination × per-page (ship review #28)", () => {
  it("pagination setelah ganti per halaman tetap mengirim per_page terpilih", async () => {
    renderPageAs();
    await openReportsTab();
    await screen.findByTestId("wfh-report-row-10");
    mockedList.mockClear();

    await pickSelect("Per halaman", "25");
    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({ per_page: 25, page: 1 });
    });

    await userEvent.click(pageButton("Berikutnya"));
    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({ per_page: 25, page: 2 });
    });
  });
});
