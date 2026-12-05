/**
 * Unit test TeamMonitoringDetailPage (modul wfh-monitoring — Task 6, plan
 * wfh-monitoring-ux). Kontrak yang dijaga:
 * - mount memuat detail lewat `(teamId dari route, date dari ?date= URL)`;
 * - header: nama tim + "N anggota" + tanggal panjang id-ID; back link
 *   `team-detail-back` kembali ke `/monitoring?date=<sama>` (supervisor
 *   tidak kehilangan tanggal yang sedang diperiksa);
 * - tabel: Nama (uppercase), NIP ("–" saat null), Sesi WFH chips (join,
 *   "–" saat kosong), Kegiatan (jumlah), Status Laporan badge — `null`
 *   dirender "Belum lapor";
 * - tim tanpa anggota → pesan kosong bahasa Indonesia;
 * - fetch gagal (403) → pesan `toUiError` di `team-detail-error`
 *   (`role="alert"`), tanpa tabel.
 * Tanggal di URL invalid/absen jatuh ke hari ini (kontrak sama dengan board).
 */
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import type { Mock } from "vitest";
import { cleanup, render, screen, waitFor, within } from "@testing-library/react";
import { createMemoryRouter, MemoryRouter, Route, Routes, RouterProvider } from "react-router-dom";
import { Provider } from "react-redux";
import type { MonitoringTeamDetail } from "@/api/types";
import { ApiError } from "@/api/client";

vi.mock("@/api/wfh-monitoring", () => ({
  getMonitoringTeamDetail: vi.fn(),
}));

import * as wfhMonitoringApi from "@/api/wfh-monitoring";
import { TeamMonitoringDetailPage } from "@/pages/wfh/TeamMonitoringDetailPage";
import { makeStore } from "@/store";
import { setUser } from "@/store/authSlice";

const mockedDetail = wfhMonitoringApi.getMonitoringTeamDetail as unknown as Mock;

const user = {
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
  permissions: ["wfh.monitoring.view"],
};

const detail: MonitoringTeamDetail = {
  team: { id: 7, name: "Tim Aplikasi", member_count: 2 },
  date: "2026-12-01",
  members: [
    {
      id: 11,
      name: "Andi Prasetyo",
      nip: "199001012023011001",
      report_status: "approved",
      sessions: ["pagi", "siang"],
      activity_count: 3,
    },
    {
      id: 12,
      name: "Budi Santoso",
      nip: null,
      report_status: null,
      sessions: [],
      activity_count: 0,
    },
  ],
};

/** Render halaman pada rute detail tim; default `/monitoring/teams/7?date=…`. */
function renderPage(path = "/monitoring/teams/7?date=2026-12-01") {
  const store = makeStore();
  store.dispatch(setUser(user));

  render(
    <Provider store={store}>
      <MemoryRouter initialEntries={[path]}>
        <Routes>
          <Route
            path="/monitoring/teams/:teamId"
            element={<TeamMonitoringDetailPage />}
          />
          <Route path="/monitoring" element={<p>papan-stub</p>} />
        </Routes>
      </MemoryRouter>
    </Provider>,
  );

  return store;
}

/** Hari ini (zona lokal) — sama seperti helper komponen. */
function todayLocal(): string {
  const d = new Date();
  const m = String(d.getMonth() + 1).padStart(2, "0");
  const day = String(d.getDate()).padStart(2, "0");
  return `${d.getFullYear()}-${m}-${day}`;
}

beforeEach(() => {
  vi.clearAllMocks();
  mockedDetail.mockResolvedValue(detail);
});

afterEach(() => {
  cleanup();
});

describe("TeamMonitoringDetailPage — muat & header", () => {
  it("memuat detail dengan teamId route + date dari URL", async () => {
    renderPage();

    await waitFor(() => {
      expect(mockedDetail).toHaveBeenCalledWith(7, { date: "2026-12-01" });
    });

    expect(await screen.findByText("Tim Aplikasi")).toBeTruthy();
    expect(screen.getByText("2 anggota")).toBeTruthy();
    // Tanggal panjang id-ID, bukan string mentah ISO.
    expect(screen.getByText("1 Desember 2026")).toBeTruthy();
  });

  it("back link kembali ke papan pada tanggal yang sama", async () => {
    renderPage();
    await screen.findByTestId("team-detail-table");

    const back = screen.getByTestId("team-detail-back");
    expect(back.getAttribute("href")).toBe("/monitoring?date=2026-12-01");
  });

  it("tanpa ?date= memakai hari ini", async () => {
    renderPage("/monitoring/teams/7");

    await waitFor(() => {
      expect(mockedDetail).toHaveBeenCalledWith(7, { date: todayLocal() });
    });
    expect(screen.getByTestId("team-detail-back").getAttribute("href")).toBe(
      `/monitoring?date=${todayLocal()}`,
    );
  });

  it("?date= invalid jatuh ke hari ini, bukan dikirim apa adanya", async () => {
    renderPage("/monitoring/teams/7?date=bukan-tanggal");

    await waitFor(() => {
      expect(mockedDetail).toHaveBeenCalledWith(7, { date: todayLocal() });
    });
  });

  it("?date= kalender nyata di masa depan dikirim apa adanya (pin perilaku)", async () => {
    // Board membatasi pemilihan lewat `maxDate` (UI picker), tapi halaman
    // DETAIL sengaja tidak memvalidasi masa depan: server yang memutuskan,
    // dan untuk tanggal tanpa laporan tabelnya kosong. Pin ini membuat
    // keputusan itu eksplisit — bila detail suatu saat harus menolak masa
    // depan, test ini diubah bersama implementasinya.
    renderPage("/monitoring/teams/7?date=2027-06-15");

    await waitFor(() => {
      expect(mockedDetail).toHaveBeenCalledWith(7, { date: "2027-06-15" });
    });
  });


  it("?date= berformat benar tapi bukan tanggal kalender (2026-02-30) jatuh ke hari ini", async () => {
    // Ship review #49 B6: regex `YYYY-MM-DD` saja menerima 2026-02-30 dan
    // mengirimkannya ke API; validasi harus memeriksa kalender sungguhan.
    renderPage("/monitoring/teams/7?date=2026-02-30");

    await waitFor(() => {
      expect(mockedDetail).toHaveBeenCalledWith(7, { date: todayLocal() });
    });
  });
});

describe("TeamMonitoringDetailPage — tabel anggota", () => {
  it("merender kolom Nama/NIP/Sesi WFH/Kegiatan/Status Laporan", async () => {
    renderPage();
    await screen.findByTestId("team-detail-table");

    const row = screen.getByTestId("team-detail-member-11");
    expect(within(row).getByText("Andi Prasetyo")).toBeTruthy();
    expect(within(row).getByText("199001012023011001")).toBeTruthy();
    // Sesi dirender sebagai chip per sesi, bukan satu string gabungan.
    expect(within(row).getByText("Pagi")).toBeTruthy();
    expect(within(row).getByText("Siang")).toBeTruthy();
    expect(within(row).getByText("3")).toBeTruthy();
    expect(within(row).getByTestId("wfh-status-badge").textContent).toBe("Disetujui");
  });

  it("nama dirender uppercase sesuai frame Pencil", async () => {
    renderPage();
    await screen.findByTestId("team-detail-table");

    const nameCell = screen.getByTestId("team-detail-member-11").querySelector("td");
    expect(nameCell?.className).toContain("uppercase");
  });

  it("anggota tanpa laporan: NIP & sesi '–', status 'Belum lapor'", async () => {
    renderPage();
    await screen.findByTestId("team-detail-table");

    const row = screen.getByTestId("team-detail-member-12");
    expect(within(row).getByText("Budi Santoso")).toBeTruthy();
    expect(within(row).getByText("Belum lapor")).toBeTruthy();
    // Tanpa laporan: NIP kosong dan sesi kosong sama-sama tanda pisah.
    expect(within(row).getAllByText("–")).toHaveLength(2);
    expect(within(row).queryByTestId("wfh-status-badge")).toBeNull();
  });

  it("tim tanpa anggota → pesan kosong bahasa Indonesia, bukan tabel kosong", async () => {
    mockedDetail.mockResolvedValueOnce({
      team: { id: 7, name: "Tim Aplikasi", member_count: 0 },
      date: "2026-12-01",
      members: [],
    });
    renderPage();

    expect(await screen.findByText(/belum memiliki anggota/i)).toBeTruthy();
    expect(screen.queryByTestId("team-detail-table")).toBeNull();
  });
});

describe("TeamMonitoringDetailPage — status & error", () => {
  it("memuat → skeleton loading", async () => {
    let resolve!: (value: MonitoringTeamDetail) => void;
    mockedDetail.mockReturnValueOnce(new Promise<MonitoringTeamDetail>((res) => {
      resolve = res;
    }));
    renderPage();

    expect(await screen.findByTestId("team-detail-loading")).toBeTruthy();
    resolve(detail);
    expect(await screen.findByTestId("team-detail-table")).toBeTruthy();
  });

  it("403 menampilkan pesan domain di alert tanpa tabel", async () => {
    mockedDetail.mockRejectedValueOnce(
      new ApiError("http", "Tim tidak berada dalam cakupan monitoring Anda.", { status: 403 }),
    );
    renderPage();

    const alert = await screen.findByTestId("team-detail-error");
    expect(alert.getAttribute("role")).toBe("alert");
    expect(alert.textContent).toBe("Tim tidak berada dalam cakupan monitoring Anda.");
    expect(screen.queryByTestId("team-detail-table")).toBeNull();
  });

  it("error teknis 500 → copy aman lewat toUiError", async () => {
    mockedDetail.mockRejectedValueOnce(
      new ApiError("http", "Request failed with status code 500", { status: 500 }),
    );
    renderPage();

    const alert = await screen.findByTestId("team-detail-error");
    expect(alert.textContent).toBe("Terjadi kesalahan pada server.");
  });
});
describe("TeamMonitoringDetailPage — stale data lintas tim/tanggal", () => {
  /**
   * Bug yang dipin: guard basi lama hanya membandingkan `teamId` (bukan
   * `date`) dan branch error mensyaratkan `!detail.data`, sehingga fetch
   * tim/tanggal lain yang GAGAL merender data tim/tanggal sebelumnya
   * tanpa indikator error apa pun. Navigasi harus terjadi di SATU store
   * yang sama (seperti back/forward sungguhan) — remount dengan store
   * baru tidak akan pernah mereproduksinya.
   */
  function renderWithNavigation(initialPath: string) {
    const store = makeStore();
    store.dispatch(setUser(user));
    const router = createMemoryRouter(
      [
        { path: "/monitoring/teams/:teamId", element: <TeamMonitoringDetailPage /> },
        { path: "/monitoring", element: <p>papan-stub</p> },
      ],
      { initialEntries: [initialPath] },
    );
    render(
      <Provider store={store}>
        <RouterProvider router={router} />
      </Provider>,
    );
    return router;
  }

  it("sukses tim A → navigasi tim B gagal → error, bukan baris tim A", async () => {
    const router = renderWithNavigation("/monitoring/teams/7?date=2026-12-01");
    expect(await screen.findByText("Tim Aplikasi")).toBeTruthy();

    mockedDetail.mockRejectedValueOnce(
      new ApiError("http", "Tim tidak berada dalam cakupan monitoring Anda.", { status: 403 }),
    );
    await router.navigate("/monitoring/teams/9?date=2026-12-01");

    const alert = await screen.findByTestId("team-detail-error");
    expect(alert.getAttribute("role")).toBe("alert");
    expect(screen.queryByTestId("team-detail-table")).toBeNull();
    expect(screen.queryByText("Tim Aplikasi")).toBeNull();
  });

  it("sukses tim A (tanggal D1) → navigasi tanggal D2 gagal → error, bukan baris D1", async () => {
    const router = renderWithNavigation("/monitoring/teams/7?date=2026-12-01");
    expect(await screen.findByText("Tim Aplikasi")).toBeTruthy();

    mockedDetail.mockRejectedValueOnce(
      new ApiError("http", "Request failed with status code 500", { status: 500 }),
    );
    await router.navigate("/monitoring/teams/7?date=2026-12-02");

    const alert = await screen.findByTestId("team-detail-error");
    expect(alert.textContent).toBe("Terjadi kesalahan pada server.");
    expect(screen.queryByTestId("team-detail-table")).toBeNull();
  });

  /**
   * Ship review #52: separuh "tanggal" dari guard stale tidak terpin —
   * test di atas hanya mengamati state AKHIR setelah fetch gagal, sehingga
   * menghapus `|| detail.query.date !== date` tetap hijau. Test ini
   * menahan fetch D2 (promise belum resolve) dan mengamati jendela
   * in-flight: baris D1 TIDAK boleh tampak tanpa indikator, skeleton harus
   * muncul. Baru setelah resolve, baris D2 menggantikan skeleton.
   */
  it("sukses tim A (D1) → navigasi D2 in-flight → skeleton, bukan baris D1", async () => {
    const router = renderWithNavigation("/monitoring/teams/7?date=2026-12-01");
    expect(await screen.findByText("Tim Aplikasi")).toBeTruthy();
    expect(screen.getByTestId("team-detail-table")).toBeTruthy();

    let resolve!: (value: MonitoringTeamDetail) => void;
    mockedDetail.mockReturnValueOnce(
      new Promise<MonitoringTeamDetail>((r) => {
        resolve = r;
      }),
    );
    await router.navigate("/monitoring/teams/7?date=2026-12-02");

    // In-flight D2: skeleton, bukan baris D1 (tim sama, tanggal beda).
    expect(await screen.findByTestId("team-detail-loading")).toBeTruthy();
    expect(screen.queryByTestId("team-detail-table")).toBeNull();
    expect(screen.queryByText("Tim Aplikasi")).toBeNull();

    resolve({ ...detail, date: "2026-12-02" });
    expect(await screen.findByTestId("team-detail-table")).toBeTruthy();
  });

  /**
   * Ship review #53 G3: the D1→D2 in-flight window was only pinned for a
   * DATE change. A TEAM change must behave identically: while team B's
   * fetch is in flight the loading branch keeps the D1 table hidden
   * (mutation-verified). The slice's `pending` handler overwrites
   * `query`, so the guard's query disjuncts stay slice-level
   * defense-in-depth, pinned at `wfhMonitoringSlice.test.ts`.
   */
  it("sukses tim A → navigasi tim B in-flight → skeleton, bukan baris tim A", async () => {
    const router = renderWithNavigation("/monitoring/teams/7?date=2026-12-01");
    expect(await screen.findByText("Tim Aplikasi")).toBeTruthy();
    expect(screen.getByTestId("team-detail-table")).toBeTruthy();

    mockedDetail.mockReturnValueOnce(new Promise<MonitoringTeamDetail>(() => {}));
    await router.navigate("/monitoring/teams/9?date=2026-12-01");

    expect(await screen.findByTestId("team-detail-loading")).toBeTruthy();
    expect(screen.queryByTestId("team-detail-table")).toBeNull();
    expect(screen.queryByText("Tim Aplikasi")).toBeNull();
  });

  /**
   * The in-flight REJECTION path: a failed refetch must land on the
   * error branch, never flash the old rows back as if nothing happened
   * (mutation-verified on the error condition).
   */
  it("sukses tim A → refetch D2 gagal in-flight → error, bukan baris D1", async () => {
    const router = renderWithNavigation("/monitoring/teams/7?date=2026-12-01");
    expect(await screen.findByText("Tim Aplikasi")).toBeTruthy();
    expect(screen.getByTestId("team-detail-table")).toBeTruthy();

    mockedDetail.mockRejectedValueOnce(
      new ApiError("http", "Request failed with status code 500", { status: 500 }),
    );
    await router.navigate("/monitoring/teams/7?date=2026-12-02");

    const alert = await screen.findByTestId("team-detail-error");
    expect(alert.textContent).toBe("Terjadi kesalahan pada server.");
    expect(screen.queryByTestId("team-detail-table")).toBeNull();
    expect(screen.queryByText("Tim Aplikasi")).toBeNull();
  });
});

describe("TeamMonitoringDetailPage — route & label contracts", () => {
  /**
   * Ship review #50: route `:teamId` tidak dibatasi digit di FE (SPA path),
   * jadi segmen non-numerik harus ditangkap komponen — tanpa fetch, tanpa
   * crash, sebagai pesan domain di role="alert".
   */
  it("teamId non-numerik → 'ID tim tidak valid.' tanpa fetch", async () => {
    renderPage("/monitoring/teams/abc?date=2026-12-01");

    const alert = await screen.findByRole("alert");
    expect(alert.textContent).toBe("ID tim tidak valid.");
    expect(mockedDetail).not.toHaveBeenCalled();
    expect(screen.queryByTestId("team-detail-table")).toBeNull();
    // Escape hatch: the invalid-id branch still offers the way back.
    expect(screen.getByTestId("team-detail-back").getAttribute("href")).toBe(
      "/monitoring?date=2026-12-01",
    );
  });

  /**
   * Ship review #50: label sesi tak dikenal dilewatkan apa adanya. The
   * server filters chips to the configured session universe, so a value
   * outside `WFH_SESSION_LABELS` should never arrive — this pins the
   * render-side defense-in-depth (a stale snapshot must not render as an
   * empty chip or crash the label lookup).
   */
  it("sesi tak dikenal dirender apa adanya, bukan kosong", async () => {
    mockedDetail.mockResolvedValueOnce({
      ...detail,
      members: [
        { id: 13, name: "Citra Dewi", nip: "123", report_status: "pending", sessions: ["malam" as never], activity_count: 1 },
      ],
    });
    renderPage();

    expect(await screen.findByText("malam")).toBeTruthy();
  });
});

