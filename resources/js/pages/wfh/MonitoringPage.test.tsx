/**
 * Unit test MonitoringPage (modul wfh-monitoring — plan Task 5).
 * Kontrak yang dijaga:
 * - pemilik `wfh.monitoring.view` melihat dua tab (Papan Harian, Semua Laporan);
 * - mount → `fetchWfhBoard` dengan tanggal hari ini (lokal); pindah tanggal →
 *   refetch;
 * - board dikelompokkan per tim; grup "Tanpa Tim" tanpa tombol PDF;
 * - tombol PDF per grup tim hanya untuk pemilik `wfh.report.export_pdf`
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
import { render, screen, waitFor, within } from "@testing-library/react";
import { ApiError } from "@/api/client";
import { userEvent, pickDate, pickSelect } from "@/test/portal";
import type { Mock } from "vitest";
import { Provider } from "react-redux";
import { MemoryRouter, Route, Routes, useLocation } from "react-router-dom";
import type {
  MonitoringUser,
  PaginationMeta,
  WfhMonitoringData,
  WfhReport,
} from "@/api/types";

vi.mock("@/api/wfh-monitoring", () => ({
  getWfhMonitoring: vi.fn(),
  adminListWfhReports: vi.fn(),
  exportTeamWfhPdf: vi.fn(),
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
const mockedSessionConfig = wfhApi.getWfhSessionConfig as unknown as Mock;
const mockedListTeams = wfhTeamApi.listTeams as unknown as Mock;

const meta: PaginationMeta = { current_page: 1, last_page: 2, per_page: 15, total: 12 };

const timA: MonitoringUser = {
  id: 1,
  name: "Andi Prasetyo",
  nip: "199001012023011001",
  email: "andi@kominfo.go.id",
  is_active: true,
  team_id: 3,
  team: { id: 3, name: "Tim Aplikasi" },
};

const timAKedua: MonitoringUser = {
  id: 2,
  name: "Citra Dewi",
  nip: "199203012023011002",
  email: "citra@kominfo.go.id",
  is_active: true,
  team_id: 3,
  team: { id: 3, name: "Tim Aplikasi" },
};

const tanpaTim: MonitoringUser = {
  id: 3,
  name: "Budi Santoso",
  nip: "198805012020011003",
  email: "budi@kominfo.go.id",
  is_active: true,
  team_id: null,
  team: null,
};

const belumLaporanTimA: MonitoringUser = {
  id: 4,
  name: "Eka Putri",
  nip: "199504012024011004",
  email: "eka@kominfo.go.id",
  is_active: true,
  team_id: 3,
  team: { id: 3, name: "Tim Aplikasi" },
};

const boardData: WfhMonitoringData = {
  date: "2026-07-10",
  team_id: null,
  field_id: null,
  not_checked_in: [timA, tanpaTim, timAKedua],
  no_report: [belumLaporanTimA],
  teams: [],
  stats: { total_members: 4, compliant: 3, non_compliant: 1, not_checked_in: 3 },
  trend: [],
  trend_delta: null,
  attention_total: 1,
};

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

/** renderPage dengan user khusus (default: admin pemegang 2 permission). */
function renderPageAs(user: typeof userAdmin = userAdmin) {
  const store = makeStore();
  store.dispatch(setUser(user));

  render(
    <Provider store={store}>
      <MemoryRouter initialEntries={["/monitoring"]}>
        <Routes>
          <Route path="/monitoring" element={<MonitoringPage />} />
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
  mockedList.mockResolvedValue({ reports: [reportA], meta });
  mockedPdf.mockResolvedValue(new Blob(["pdf"], { type: "application/pdf" }));
  mockedSessionConfig.mockResolvedValue({ sessions: ["pagi", "siang", "sore"], allowed_days: [1, 2, 3, 4, 5] });
  mockedListTeams.mockResolvedValue([teamResource, teamResourceLain]);

  URL.createObjectURL = vi.fn(() => `blob:stub-${Math.random().toString(36).slice(2)}`);
  URL.revokeObjectURL = vi.fn();
  vi.spyOn(HTMLAnchorElement.prototype, "click").mockImplementation(() => {});
});

/** Buka tab "Semua Laporan" dan tunggu fetch pertama selesai. */
async function openReportsTab() {
  await userEvent.click(screen.getByTestId("monitoring-tab-reports"));
  await waitFor(() => {
    expect(mockedList).toHaveBeenCalledTimes(1);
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
    expect(mockedList).not.toHaveBeenCalled();
  });

  it("board: user nama terkelompokkan per tim di dua kolom Belum Absen/Belum Laporan", async () => {
    renderPageAs();

    const groupTimA = await screen.findByTestId("monitoring-group-team-3");
    expect(within(groupTimA).getByText("Tim Aplikasi")).toBeTruthy();
    expect(within(groupTimA).getByText("Belum Absen (2)")).toBeTruthy();
    expect(within(groupTimA).getByText("Andi Prasetyo")).toBeTruthy();
    expect(within(groupTimA).getByText("Citra Dewi")).toBeTruthy();
    expect(within(groupTimA).getByText("Belum Laporan (1)")).toBeTruthy();
    expect(within(groupTimA).getByText("Eka Putri")).toBeTruthy();

    const groupTanpaTim = screen.getByTestId("monitoring-group-none");
    expect(within(groupTanpaTim).getByText("Tanpa Tim")).toBeTruthy();
    expect(within(groupTanpaTim).getByText("Budi Santoso")).toBeTruthy();

  });

  it("board: pindah tanggal → refetch dengan tanggal baru", async () => {
    renderPageAs();
    await screen.findByTestId("monitoring-group-team-3");

    await pickDate(screen.getByLabelText("Tanggal papan"), "2026-07-11");

    await waitFor(() => {
      expect(mockedBoard).toHaveBeenLastCalledWith({ date: "2026-07-11" });
    });
  });
});

describe("MonitoringPage — ekspor PDF tim", () => {
  it("tombol PDF per grup tim (bukan grup Tanpa Tim); klik → exportTeamWfhPdf dgn tanggal board", async () => {
    renderPageAs();
    await screen.findByTestId("monitoring-group-team-3");

    const pdfWrap = screen.getByTestId("monitoring-pdf-team-3");
    await userEvent.click(within(pdfWrap).getByRole("button", { name: /unduh pdf/i }));

    await waitFor(() => {
      expect(mockedPdf).toHaveBeenCalledWith(3, { date: "2026-07-10" });
    });
  });

  it("grup Tanpa Tim tidak punya tombol PDF", async () => {
    renderPageAs();
    await screen.findByTestId("monitoring-group-none");

    expect(within(screen.getByTestId("monitoring-group-none")).queryAllByRole("button")).toHaveLength(0);
  });

  it("user pemegang monitoring.view TANPA export_pdf → semua tombol PDF tersembunyi", async () => {
    renderPageAs(userViewOnly);
    await screen.findByTestId("monitoring-group-team-3");

    expect(screen.queryByTestId("monitoring-pdf-team-3")).toBeNull();
  });

  it("regresi H2: exportTeamWfhPdf gagal 422 → pesan server tampil dekat tombol", async () => {
    mockedPdf.mockRejectedValue(
      new ApiError("validation", "Penandatangan belum atur tanda tangan.", { status: 422 }),
    );
    renderPageAs();
    await screen.findByTestId("monitoring-group-team-3");

    const pdfWrap = screen.getByTestId("monitoring-pdf-team-3");
    await userEvent.click(within(pdfWrap).getByRole("button", { name: /unduh pdf/i }));

    expect(await within(pdfWrap).findByText(/penandatangan belum atur tanda tangan/i)).toBeTruthy();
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
      expect(mockedList).toHaveBeenCalledTimes(1);
    });
    await userEvent.click(screen.getByTestId("monitoring-tab-board"));

    expect(screen.getByTestId("monitoring-board-error")).toBeTruthy();
  });

  it("list 422 → pesan server tampil dan selamat dari pindah tab", async () => {
    mockedList.mockRejectedValueOnce(
      new ApiError("http", "User tidak terhubung dengan bidang manapun.", { status: 422 }),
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
