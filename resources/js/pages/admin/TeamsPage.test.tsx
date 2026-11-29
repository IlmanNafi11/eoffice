/**
 * Unit test TeamsPage (modul organization-management — plan Task 10).
 * Kontrak yang dijaga:
 * - mount → `listOrganizationTeams` (tabel nama/ketua/jumlah anggota);
 * - dialog Buat Tim: memilih ketua yang masih anggota tim lain menampilkan
 *   copy `Anda akan memindahkan <nama> dari Tim <tim lama>.`; submit memanggil
 *   `createTeam` dengan body persis lalu refresh tabel;
 * - warning pindah leader TIDAK muncul bila ketua tanpa tim;
 * - hapus tim → konfirmasi menyebut arsip laporan tetap ada → `deleteTeam`.
 */
import { beforeEach, describe, expect, it, vi } from "vitest";
import type { Mock } from "vitest";
import { userEvent, settlePortal } from "@/test/portal";
import { act, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter, Route, Routes, useLocation } from "react-router-dom";
import { Provider } from "react-redux";
import type { TeamListResource } from "@/api/types";

vi.mock("@/api/organization", () => ({
  listOrganizationTeams: vi.fn(),
  createTeam: vi.fn(),
  updateTeam: vi.fn(),
  deleteTeam: vi.fn(),
  getField: vi.fn(),
  updateField: vi.fn(),
  listAssignableUsers: vi.fn(),
}));

import * as organizationApi from "@/api/organization";
import { TeamsPage } from "@/pages/admin/TeamsPage";
import { makeStore } from "@/store";
import { setUser } from "@/store/authSlice";
import { ApiError } from "@/api/client";
import { Toaster } from "@/components/ui/sonner";

const mockedList = organizationApi.listOrganizationTeams as unknown as Mock;
const mockedCreate = organizationApi.createTeam as unknown as Mock;
const mockedDelete = organizationApi.deleteTeam as unknown as Mock;
const mockedListAssignableUsers = organizationApi.listAssignableUsers as unknown as Mock;

const teams: TeamListResource[] = [
  { id: 3, name: "Tim Aplikasi", leader_id: 12, field_id: 1, leader_name: "Sari Dewi", members_count: 4 },
  { id: 5, name: "Tim Jaringan", leader_id: null, field_id: 1, leader_name: null, members_count: 0 },
];

const pickerUsers = [
  { id: 12, name: "Sari Dewi", nip: "199101012024011002", team: { id: 3, name: "Tim Aplikasi" } },
  { id: 20, name: "Budi Santoso", nip: "199001012024011001", team: null },
];

const adminUser = {
  id: 1,
  name: "Admin Utama",
  nip: "198001012023011001",
  email: "admin@kominfo.go.id",
  must_change_password: false,
  is_active: true,
  roles: ["admin"],
  permissions: ["organization.manage"],
};

/** Probe lokasi: merekam URL rute tujuan saat baris/menu diklik. */
let teamDetailPath: string | null = null;

function TeamDetailProbe() {
  const location = useLocation();
  teamDetailPath = location.pathname;
  return <div>team-detail-stub</div>;
}

function renderPageWithRoutes() {
  const store = makeStore();
  store.dispatch(setUser(adminUser));
  render(
    <Provider store={store}>
      <MemoryRouter initialEntries={["/organization/teams"]}>
        <Routes>
          <Route path="/organization/teams" element={<TeamsPage />} />
          <Route path="/organization/teams/:teamId" element={<TeamDetailProbe />} />
        </Routes>
      </MemoryRouter>
    </Provider>,
  );
}

function renderPage() {
  const store = makeStore();
  store.dispatch(setUser(adminUser));
  render(
    <Provider store={store}>
      <MemoryRouter>
        <Toaster position="top-right" richColors />
        <TeamsPage />
      </MemoryRouter>
    </Provider>,
  );
}

/** The debounced picker effect runs 250ms after mount; flush it deterministically. */
async function waitForPickerLoaded() {
  await act(async () => {
    await new Promise((resolve) => setTimeout(resolve, 260));
  });
}

beforeEach(() => {
  vi.clearAllMocks();
  mockedList.mockResolvedValue(teams);
  mockedListAssignableUsers.mockResolvedValue(pickerUsers);
  mockedCreate.mockImplementation(async (input: { name: string; leader_id?: number | null }) => {
    const created: TeamListResource = {
      id: 9,
      name: input.name,
      leader_id: input.leader_id ?? null,
      field_id: 1,
      leader_name: null,
      members_count: 0,
    };
    // The page refetches after a successful create.
    mockedList.mockResolvedValue([...teams, created]);
    return created;
  });
  mockedDelete.mockResolvedValue(undefined);
});

describe("TeamsPage — tabel tim", () => {
  it("mount memuat daftar tim dengan nama, ketua, dan jumlah anggota", async () => {
    renderPage();

    await waitFor(() => expect(screen.getByText("Tim Aplikasi")).toBeTruthy());
    expect(screen.getByText("Sari Dewi")).toBeTruthy();
    expect(screen.getByText("Tim Jaringan")).toBeTruthy();
    expect(screen.getByTestId("team-row-3")).toBeTruthy();
    expect(screen.getByTestId("team-row-5")).toBeTruthy();
  });

  it("menampilkan pesan kosong bila belum ada tim", async () => {
    mockedList.mockResolvedValue([]);
    renderPage();

    await waitFor(() => expect(screen.getByText(/Belum ada tim/)).toBeTruthy());
  });
});

describe("TeamsPage — dialog Buat Tim", () => {
  it("submit memanggil createTeam dengan body persis lalu refresh tabel", async () => {
    renderPage();
    await waitFor(() => expect(screen.getByTestId("team-row-3")).toBeTruthy());

    await userEvent.click(screen.getByTestId("create-team-button"));
    await userEvent.type(screen.getByLabelText("Nama Tim"), "Tim Baru");
    await userEvent.click(screen.getByTestId("create-team-submit"));

    await waitFor(() => expect(mockedCreate).toHaveBeenCalledTimes(1));
    expect(mockedCreate).toHaveBeenCalledWith({ name: "Tim Baru", leader_id: null });
    expect(mockedList).toHaveBeenCalledTimes(2);
    expect(screen.getByTestId("team-row-9")).toBeTruthy();
  });

  it("menampilkan warning pindah leader hanya saat ketua masih anggota tim lain", async () => {
    renderPage();
    await waitFor(() => expect(screen.getByTestId("team-row-3")).toBeTruthy());
    await waitForPickerLoaded();

    await userEvent.click(screen.getByTestId("create-team-button"));

    // No leader chosen yet → no warning.
    expect(screen.queryByText(/Anda akan memindahkan/)).toBeNull();

    // Choose Sari Dewi (member of Tim Aplikasi) → warning with both names.
    await userEvent.click(screen.getByTestId("leader-option-12"));
    const warning = screen.getByTestId("leader-move-warning");
    expect(warning.textContent).toBe("Anda akan memindahkan Sari Dewi dari Tim Aplikasi.");

    // Switch to Budi (team-less) → warning disappears.
    await userEvent.click(screen.getByTestId("leader-option-20"));
    expect(screen.queryByText(/Anda akan memindahkan/)).toBeNull();
  });

  it("gagal create menampilkan toast error tanpa crash", async () => {
    mockedCreate.mockRejectedValue(new ApiError("api", "Nama tim sudah dipakai.", { status: 422 }));
    renderPage();
    await waitFor(() => expect(screen.getByTestId("team-row-3")).toBeTruthy());

    await userEvent.click(screen.getByTestId("create-team-button"));
    await userEvent.type(screen.getByLabelText("Nama Tim"), "Tim Aplikasi");
    await userEvent.click(screen.getByTestId("create-team-submit"));

    await waitFor(() => expect(screen.getByText("Nama tim sudah dipakai.")).toBeTruthy());
    expect(screen.getByTestId("team-row-3")).toBeTruthy();
  });
});

describe("TeamsPage — hapus tim", () => {
  it("konfirmasi hapus menyebut arsip laporan lalu memanggil deleteTeam", async () => {
    renderPage();
    await waitFor(() => expect(screen.getByTestId("team-row-3")).toBeTruthy());

    await userEvent.click(screen.getByTestId("team-actions-3"));
    await userEvent.click(await screen.findByRole("menuitem", { name: /hapus/i }));
    await settlePortal();

    expect(screen.getByText(/arsip laporan WFH tim tetap ada/i)).toBeTruthy();

    await userEvent.click(screen.getByTestId("confirm-delete-team"));

    await waitFor(() => expect(mockedDelete).toHaveBeenCalledWith(3));
    expect(mockedList).toHaveBeenCalledTimes(2);
  });
});

describe("TeamsPage — read-only", () => {
  it("user tanpa organization.manage melihat daftar tim tanpa kontrol pengelolaan", async () => {
    const store = makeStore();
    store.dispatch(setUser({ ...adminUser, permissions: [] }));
    render(
      <Provider store={store}>
        <MemoryRouter>
          <Toaster position="top-right" richColors />
          <TeamsPage />
        </MemoryRouter>
      </Provider>,
    );

    await waitFor(() => expect(screen.getByTestId("team-row-3")).toBeTruthy());

    expect(screen.queryByTestId("create-team-button")).toBeNull();
    expect(screen.queryByTestId("delete-team-3")).toBeNull();
    expect(screen.getByText("Tim Aplikasi")).toBeTruthy();
  });
});

describe("TeamsPage — akses detail & aksi baris", () => {
  beforeEach(() => {
    teamDetailPath = null;
  });

  it("klik di mana saja pada baris membuka detail tim", async () => {
    renderPageWithRoutes();
    await waitFor(() => expect(screen.getByTestId("team-row-3")).toBeTruthy());

    await userEvent.click(within(screen.getByTestId("team-row-3")).getByText("Sari Dewi"));

    expect(await screen.findByText("team-detail-stub")).toBeTruthy();
    expect(teamDetailPath).toBe("/organization/teams/3");
  });

  it("kolom aksi memakai satu menu dropdown berisi Detail dan Hapus", async () => {
    renderPageWithRoutes();
    await waitFor(() => expect(screen.getByTestId("team-row-3")).toBeTruthy());

    const trigger = screen.getByTestId("team-actions-3");
    expect(trigger.getAttribute("aria-label")).toBe("Aksi Tim Aplikasi");
    await userEvent.click(trigger);

    const detail = await screen.findByRole("menuitem", { name: /detail/i });
    expect(screen.getByRole("menuitem", { name: /hapus/i })).toBeTruthy();
    await userEvent.click(detail);

    expect(await screen.findByText("team-detail-stub")).toBeTruthy();
    expect(teamDetailPath).toBe("/organization/teams/3");
  });

  it("menu Hapus tetap membuka dialog konfirmasi", async () => {
    renderPageWithRoutes();
    await waitFor(() => expect(screen.getByTestId("team-row-3")).toBeTruthy());

    await userEvent.click(screen.getByTestId("team-actions-3"));
    await userEvent.click(await screen.findByRole("menuitem", { name: /hapus/i }));
    await settlePortal();

    expect(screen.getByText(/arsip laporan WFH tim tetap ada/i)).toBeTruthy();
    expect(screen.getByTestId("confirm-delete-team")).toBeTruthy();
  });

  it("tombol Buat Tim berada di header halaman, sejajar dengan judul", async () => {
    renderPageWithRoutes();
    await waitFor(() => expect(screen.getByTestId("team-row-3")).toBeTruthy());

    const button = screen.getByTestId("create-team-button");
    const header = screen.getByRole("heading", { name: "Tim" }).parentElement;

    expect(header?.contains(button)).toBe(true);
    expect(screen.getByText("Daftar Tim").closest("div")?.contains(button)).toBe(false);
  });
});
describe("TeamsPage — sort kolom Nama (Task 15)", () => {
  /** Header sortable kolom Nama (satu-satunya kolom di whitelist backend teams). */
  const nameHeader = () => screen.getByRole("button", { name: /^nama$/i });

  it("klik header Nama → refetch sort=name asc + aria-sort ascending", async () => {
    renderPage();
    await waitFor(() => expect(screen.getByTestId("team-row-3")).toBeTruthy());

    await userEvent.click(nameHeader());

    await waitFor(() =>
      expect(mockedList).toHaveBeenLastCalledWith({ sort: "name", direction: "asc" }),
    );
    expect(
      screen.getByRole("columnheader", { name: /^nama$/i }).getAttribute("aria-sort"),
    ).toBe("ascending");
  });

  it("klik header Nama aktif men-toggle arah ke desc", async () => {
    renderPage();
    await waitFor(() => expect(screen.getByTestId("team-row-3")).toBeTruthy());

    await userEvent.click(nameHeader());
    await waitFor(() =>
      expect(mockedList).toHaveBeenLastCalledWith({ sort: "name", direction: "asc" }),
    );

    await userEvent.click(nameHeader());
    await waitFor(() =>
      expect(mockedList).toHaveBeenLastCalledWith({ sort: "name", direction: "desc" }),
    );
    expect(
      screen.getByRole("columnheader", { name: /^nama$/i }).getAttribute("aria-sort"),
    ).toBe("descending");
  });

  it("create sukses me-refresh daftar dengan sort aktif", async () => {
    renderPage();
    await waitFor(() => expect(screen.getByTestId("team-row-3")).toBeTruthy());

    await userEvent.click(nameHeader());
    await waitFor(() =>
      expect(mockedList).toHaveBeenLastCalledWith({ sort: "name", direction: "asc" }),
    );

    await userEvent.click(screen.getByTestId("create-team-button"));
    await userEvent.type(screen.getByLabelText("Nama Tim"), "Tim Baru");
    await userEvent.click(screen.getByTestId("create-team-submit"));

    await waitFor(() =>
      expect(mockedList).toHaveBeenLastCalledWith({ sort: "name", direction: "asc" }),
    );
    expect(screen.getByTestId("team-row-9")).toBeTruthy();
  });
});
