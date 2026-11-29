/**
 * Unit test TeamDetailPage (modul organization-management — plan Task 11).
 * - pilih 2 anggota → "Pindahkan terpilih…" memanggil
 *   `assignTeamMembers(teamTarget, [ids])` lalu refresh;
 * - konfirmasi pindah yang menyebut ketua tim lain (nama eksplisit);
 * - menu baris: "Jadikan ketua" memanggil `updateTeam(id, {leader_id})`;
 *   "Keluarkan" memanggil `removeTeamMember`;
 * - menu header: "Lepas ketua", "Tambah anggota", "Hapus tim"; tombol
 *   "Pindahkan terpilih…" tetap di luar menu;
 * - hapus tim: copy menyebut arsip laporan tetap ada → `deleteTeam`.
 */
import { beforeEach, describe, expect, it, vi } from "vitest";
import type { Mock } from "vitest";
import { ApiError } from "@/api/client";
import { userEvent } from "@/test/portal";
import { act, render, screen, waitFor } from "@testing-library/react";
import { MemoryRouter, Route, Routes } from "react-router-dom";
import { Provider } from "react-redux";
import type { TeamDetailResource, TeamListResource } from "@/api/types";

vi.mock("@/api/organization", () => ({
  getTeam: vi.fn(),
  listTeamMembers: vi.fn(),
  assignTeamMembers: vi.fn(),
  removeTeamMember: vi.fn(),
  updateTeam: vi.fn(),
  deleteTeam: vi.fn(),
  listOrganizationTeams: vi.fn(),
  createTeam: vi.fn(),
  listAssignableUsers: vi.fn(),
  getField: vi.fn(),
  updateField: vi.fn(),
}));

import * as organizationApi from "@/api/organization";
import { TeamDetailPage } from "@/pages/admin/TeamDetailPage";
import { makeStore } from "@/store";
import { setUser } from "@/store/authSlice";
import { Toaster } from "@/components/ui/sonner";

const mockedGetTeam = organizationApi.getTeam as unknown as Mock;
const mockedAssign = organizationApi.assignTeamMembers as unknown as Mock;
const mockedRemove = organizationApi.removeTeamMember as unknown as Mock;
const mockedUpdate = organizationApi.updateTeam as unknown as Mock;
const mockedDelete = organizationApi.deleteTeam as unknown as Mock;
const mockedListTeams = organizationApi.listOrganizationTeams as unknown as Mock;
const mockedListAssignable = organizationApi.listAssignableUsers as unknown as Mock;

const teamDetail: TeamDetailResource = {
  id: 3,
  name: "Tim Aplikasi",
  field_id: 1,
  leader_id: 12,
  leader_name: "Sari Dewi",
  members_count: 3,
  members: [
    { id: 12, name: "Sari Dewi", nip: "199101012024011002", position: "Analis", team_id: 3, is_leader: true },
    { id: 13, name: "Budi Santoso", nip: "199001012024011001", position: "Pranata", team_id: 3, is_leader: false },
    { id: 14, name: "Rina Kartika", nip: "199201012024011003", position: null, team_id: 3, is_leader: false },
  ],
};

const otherTeams: TeamListResource[] = [
  { id: 3, name: "Tim Aplikasi", leader_id: 12, field_id: 1, leader_name: "Sari Dewi", members_count: 3 },
  { id: 5, name: "Tim Jaringan", leader_id: null, field_id: 1, leader_name: null, members_count: 0 },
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

function renderPage() {
  const store = makeStore();
  store.dispatch(setUser(adminUser));
  render(
    <Provider store={store}>
      <MemoryRouter initialEntries={["/organization/teams/3"]}>
        <Toaster position="top-right" richColors />
        <Routes>
          <Route path="/organization/teams/:teamId" element={<TeamDetailPage />} />
        </Routes>
      </MemoryRouter>
    </Provider>,
  );
}

/** Full router so a successful delete can actually navigate to the list. */
function renderWithRoutes() {
  const store = makeStore();
  store.dispatch(setUser(adminUser));
  render(
    <Provider store={store}>
      <MemoryRouter initialEntries={["/organization/teams/3"]}>
        <Toaster position="top-right" richColors />
        <Routes>
          <Route path="/organization/teams" element={<div data-testid="teams-list-marker" />} />
          <Route path="/organization/teams/:teamId" element={<TeamDetailPage />} />
        </Routes>
      </MemoryRouter>
    </Provider>,
  );
}

function renderReadOnly() {
  const store = makeStore();
  // makeStore() may hydrate an admin from localStorage — overwrite it so the
  // read-only assertions exercise a user without organization.manage.
  store.dispatch(setUser({ ...adminUser, permissions: [], roles: [] }));
  render(
    <Provider store={store}>
      <MemoryRouter initialEntries={["/organization/teams/3"]}>
        <Toaster position="top-right" richColors />
        <Routes>
          <Route path="/organization/teams/:teamId" element={<TeamDetailPage />} />
        </Routes>
      </MemoryRouter>
    </Provider>,
  );
}

beforeEach(() => {
  vi.clearAllMocks();
  mockedGetTeam.mockResolvedValue(teamDetail);
  mockedListTeams.mockResolvedValue(otherTeams);
  mockedListAssignable.mockResolvedValue([]);
  mockedAssign.mockResolvedValue(teamDetail.members);
  mockedRemove.mockResolvedValue(undefined);
  mockedUpdate.mockResolvedValue(otherTeams[0]);
  mockedDelete.mockResolvedValue(undefined);
});

/** Satu siklus buka menu per test (portal Radix tetap mount setelah close). */
async function openTeamMenu() {
  await userEvent.click(screen.getByTestId("team-actions-trigger"));
}

async function openRowMenu(memberId: number) {
  await userEvent.click(screen.getByTestId(`row-actions-${memberId}`));
}

describe("TeamDetailPage — render", () => {
  it("memuat detail tim: nama, ketua, dan anggota", async () => {
    renderPage();

    await waitFor(() => expect(screen.getByText("Tim Aplikasi")).toBeTruthy());
    expect(screen.getByText("Sari Dewi")).toBeTruthy();
    expect(screen.getByText("Budi Santoso")).toBeTruthy();
    expect(screen.getByTestId("member-row-12")).toBeTruthy();
    expect(screen.getByTestId("member-row-14")).toBeTruthy();
    expect(mockedGetTeam).toHaveBeenCalledWith(3, {});
  });
});

describe("TeamDetailPage — pindahkan anggota", () => {
  it("memilih 2 anggota lalu konfirmasi memanggil assignTeamMembers(target, [ids]) dan refresh", async () => {
    renderPage();
    await waitFor(() => expect(screen.getByTestId("member-row-13")).toBeTruthy());

    await userEvent.click(screen.getByTestId("member-select-13"));
    await userEvent.click(screen.getByTestId("member-select-14"));
    await userEvent.click(screen.getByTestId("move-members-button"));
    await userEvent.click(screen.getByTestId("move-target-5"));
    await userEvent.click(screen.getByTestId("confirm-move-members"));

    await waitFor(() => expect(mockedAssign).toHaveBeenCalledWith(5, [13, 14]));
    expect(mockedGetTeam).toHaveBeenCalledTimes(2);
  });

  it("konfirmasi pindah menyebut nama ketua tim lain yang ikut terpindah", async () => {
    renderPage();
    await waitFor(() => expect(screen.getByTestId("member-row-12")).toBeTruthy());

    // Sari Dewi is the leader of this very team; moving her out is explicit.
    await userEvent.click(screen.getByTestId("member-select-12"));
    await userEvent.click(screen.getByTestId("move-members-button"));
    await userEvent.click(screen.getByTestId("move-target-5"));

    expect(screen.getByTestId("move-leader-warning").textContent).toContain("Sari Dewi");
  });
});

describe("TeamDetailPage — menu aksi baris", () => {
  it("Jadikan ketua memanggil updateTeam dengan leader_id baris itu", async () => {
    renderPage();
    await waitFor(() => expect(screen.getByTestId("row-actions-13")).toBeTruthy());

    await openRowMenu(13);
    await userEvent.click(await screen.findByRole("menuitem", { name: "Jadikan ketua" }));

    await waitFor(() => expect(mockedUpdate).toHaveBeenCalledWith(3, { name: "Tim Aplikasi", leader_id: 13 }));
  });

  it("Keluarkan memanggil removeTeamMember lalu refresh", async () => {
    renderPage();
    await waitFor(() => expect(screen.getByTestId("row-actions-14")).toBeTruthy());

    await openRowMenu(14);
    await userEvent.click(await screen.findByRole("menuitem", { name: "Keluarkan" }));

    await waitFor(() => expect(mockedRemove).toHaveBeenCalledWith(3, 14));
    expect(mockedGetTeam).toHaveBeenCalledTimes(2);
  });

  it("baris ketua tidak menawarkan Jadikan ketua", async () => {
    renderPage();
    await waitFor(() => expect(screen.getByTestId("row-actions-12")).toBeTruthy());

    await openRowMenu(12);

    expect(await screen.findByRole("menuitem", { name: "Keluarkan" })).toBeTruthy();
    expect(screen.queryByRole("menuitem", { name: "Jadikan ketua" })).toBeNull();
  });
});

describe("TeamDetailPage — hapus tim", () => {
  it("copy hapus menyebut arsip laporan tetap ada lalu memanggil deleteTeam", async () => {
    renderPage();
    await waitFor(() => expect(screen.getByTestId("team-actions-trigger")).toBeTruthy());

    await openTeamMenu();
    await userEvent.click(await screen.findByRole("menuitem", { name: "Hapus tim" }));

    expect(screen.getByText(/arsip laporan WFH tim tetap ada/i)).toBeTruthy();

    await userEvent.click(screen.getByTestId("confirm-delete-team"));

    await waitFor(() => expect(mockedDelete).toHaveBeenCalledWith(3));
  });
});

describe("TeamDetailPage — tambah anggota", () => {
  it("dialog tambah memanggil assignTeamMembers(team, [ids]) lalu refresh", async () => {
    mockedListAssignable.mockResolvedValue([
      { id: 20, name: "Dewi Lestari", nip: "199501012024011004", team: null },
    ]);
    renderPage();
    await waitFor(() => expect(screen.getByTestId("team-actions-trigger")).toBeTruthy());
    // The debounced candidate fetch runs 250ms after mount; flush it.
    await act(async () => {
      await new Promise((resolve) => setTimeout(resolve, 260));
    });

    await openTeamMenu();
    await userEvent.click(await screen.findByRole("menuitem", { name: "Tambah anggota" }));
    await userEvent.click(screen.getByTestId("add-candidate-20"));
    await userEvent.click(screen.getByTestId("confirm-add-members"));

    await waitFor(() => expect(mockedAssign).toHaveBeenCalledWith(3, [20]));
    expect(mockedGetTeam).toHaveBeenCalledTimes(2);
  });

  it("gagal hapus tim menampilkan toast error tanpa crash", async () => {
    mockedDelete.mockRejectedValue(new ApiError("api", "Tim masih memiliki anggota aktif.", { status: 422 }));
    renderPage();
    await waitFor(() => expect(screen.getByTestId("team-actions-trigger")).toBeTruthy());

    await openTeamMenu();
    await userEvent.click(await screen.findByRole("menuitem", { name: "Hapus tim" }));
    await userEvent.click(screen.getByTestId("confirm-delete-team"));

    await waitFor(() => expect(screen.getByText("Tim masih memiliki anggota aktif.")).toBeTruthy());
    expect(screen.getByTestId("team-actions-trigger")).toBeTruthy();
  });
});

describe("TeamDetailPage — navigasi setelah hapus", () => {
  it("sukses hapus tim kembali ke daftar tim", async () => {
    renderWithRoutes();
    await waitFor(() => expect(screen.getByTestId("team-actions-trigger")).toBeTruthy());

    await openTeamMenu();
    await userEvent.click(await screen.findByRole("menuitem", { name: "Hapus tim" }));
    await userEvent.click(screen.getByTestId("confirm-delete-team"));

    await waitFor(() => expect(screen.getByTestId("teams-list-marker")).toBeTruthy());
    expect(screen.queryByTestId("team-actions-trigger")).toBeNull();
  });
});

describe("TeamDetailPage — lepas ketua", () => {
  it("Lepas ketua memanggil updateTeam dengan leader_id null lalu me-refresh", async () => {
    renderPage();
    await waitFor(() => expect(screen.getByTestId("team-actions-trigger")).toBeTruthy());

    await openTeamMenu();
    await userEvent.click(await screen.findByRole("menuitem", { name: "Lepas ketua" }));

    await waitFor(() => expect(mockedUpdate).toHaveBeenCalledWith(3, { name: "Tim Aplikasi", leader_id: null }));
    expect(mockedGetTeam).toHaveBeenCalledTimes(2);
  });

  it("menu tidak menawarkan Lepas ketua saat tim belum punya ketua", async () => {
    mockedGetTeam.mockResolvedValue({
      ...teamDetail,
      leader_id: null,
      leader_name: null,
      members: teamDetail.members.map((m) => ({ ...m, is_leader: false })),
    });
    renderPage();

    await waitFor(() => expect(screen.getByTestId("member-row-12")).toBeTruthy());
    await openTeamMenu();

    expect(await screen.findByRole("menuitem", { name: "Hapus tim" })).toBeTruthy();
    expect(screen.queryByRole("menuitem", { name: "Lepas ketua" })).toBeNull();
  });
});

describe("TeamDetailPage — state setelah pindah", () => {
  it("setelah pindah: pilihan kosong dan lencana ketua mengikuti data server terbaru", async () => {
    const afterMove: TeamDetailResource = {
      ...teamDetail,
      leader_id: 13,
      leader_name: "Budi Santoso",
      members_count: 2,
      members: [
        { id: 13, name: "Budi Santoso", nip: "199001012024011001", position: "Pranata", team_id: 3, is_leader: true },
        { id: 14, name: "Rina Kartika", nip: "199201012024011003", position: null, team_id: 3, is_leader: false },
      ],
    };
    mockedGetTeam.mockResolvedValueOnce(teamDetail).mockResolvedValue(afterMove);

    renderPage();
    await waitFor(() => expect(screen.getByTestId("member-row-12")).toBeTruthy());

    await userEvent.click(screen.getByTestId("member-select-14"));
    await userEvent.click(screen.getByTestId("move-members-button"));
    await userEvent.click(screen.getByTestId("move-target-5"));
    await userEvent.click(screen.getByTestId("confirm-move-members"));

    await waitFor(() => expect(screen.getByTestId("member-row-13")).toBeTruthy());

    // Selection is cleared: the move button is disabled and no row is checked.
    expect((screen.getByTestId("move-members-button") as HTMLButtonElement).disabled).toBe(true);
    expect(screen.queryByTestId("member-row-12")).toBeNull();
    expect(screen.queryByTestId("set-leader-13")).toBeNull();
    expect(screen.getByText("Ketua: Budi Santoso · 2 anggota")).toBeTruthy();
  });

  it("peringatan pindah memakai daftar tim terbaru setelah satu kali pindah", async () => {
    // The target team now has a leader; the stale list would miss it.
    mockedListTeams.mockResolvedValueOnce(otherTeams).mockResolvedValue([
      otherTeams[0],
      { ...otherTeams[1], leader_id: 14, leader_name: "Rina Kartika" },
    ]);
    mockedGetTeam
      .mockResolvedValueOnce(teamDetail)
      .mockResolvedValue({
        ...teamDetail,
        leader_id: 13,
        leader_name: "Budi Santoso",
        members: teamDetail.members.map((m) => ({ ...m, is_leader: m.id === 13 })),
      });

    renderPage();
    await waitFor(() => expect(screen.getByTestId("member-row-14")).toBeTruthy());

    await userEvent.click(screen.getByTestId("member-select-13"));
    await userEvent.click(screen.getByTestId("move-members-button"));
    await userEvent.click(screen.getByTestId("move-target-5"));
    await userEvent.click(screen.getByTestId("confirm-move-members"));

    await waitFor(() => expect(screen.getByTestId("member-row-14")).toBeTruthy());

    // Second move: Rina is now the leader of the destination team.
    await userEvent.click(screen.getByTestId("member-select-14"));
    await userEvent.click(screen.getByTestId("move-members-button"));
    await userEvent.click(screen.getByTestId("move-target-5"));

    expect(screen.getByTestId("move-leader-warning").textContent).toContain("Rina Kartika");
  });
});

describe("TeamDetailPage — read-only", () => {
  it("user tanpa organization.manage melihat data tanpa kontrol pengelolaan", async () => {
    renderReadOnly();

    await waitFor(() => expect(screen.getByText("Tim Aplikasi")).toBeTruthy());
    expect(screen.getByText("Sari Dewi")).toBeTruthy();
    expect(screen.getByTestId("member-row-12")).toBeTruthy();

    expect(screen.queryByTestId("team-actions-trigger")).toBeNull();
    expect(screen.queryByTestId("move-members-button")).toBeNull();
    expect(screen.queryByTestId("row-actions-13")).toBeNull();
    expect(screen.queryByTestId("row-actions-14")).toBeNull();
    expect((screen.getByTestId("member-select-13") as HTMLButtonElement).disabled).toBe(true);
  });
});
describe("TeamDetailPage — sort kolom Nama anggota (Task 15)", () => {
  /** Header sortable kolom Nama (satu-satunya kolom di whitelist backend teams). */
  const nameHeader = () => screen.getByRole("button", { name: /^nama$/i });

  it("klik header Nama → refetch getTeam sort=name asc + aria-sort ascending", async () => {
    renderPage();
    await waitFor(() => expect(screen.getByTestId("member-row-12")).toBeTruthy());

    await userEvent.click(nameHeader());

    await waitFor(() =>
      expect(mockedGetTeam).toHaveBeenLastCalledWith(3, { sort: "name", direction: "asc" }),
    );
    expect(
      screen.getByRole("columnheader", { name: /^nama$/i }).getAttribute("aria-sort"),
    ).toBe("ascending");
  });

  it("klik header Nama aktif men-toggle arah ke desc", async () => {
    renderPage();
    await waitFor(() => expect(screen.getByTestId("member-row-12")).toBeTruthy());

    await userEvent.click(nameHeader());
    await waitFor(() =>
      expect(mockedGetTeam).toHaveBeenLastCalledWith(3, { sort: "name", direction: "asc" }),
    );

    await userEvent.click(nameHeader());
    await waitFor(() =>
      expect(mockedGetTeam).toHaveBeenLastCalledWith(3, { sort: "name", direction: "desc" }),
    );
    expect(
      screen.getByRole("columnheader", { name: /^nama$/i }).getAttribute("aria-sort"),
    ).toBe("descending");
  });

  it("keluarkan anggota me-refresh dengan sort aktif", async () => {
    renderPage();
    await waitFor(() => expect(screen.getByTestId("member-row-12")).toBeTruthy());

    await userEvent.click(nameHeader());
    await waitFor(() =>
      expect(mockedGetTeam).toHaveBeenLastCalledWith(3, { sort: "name", direction: "asc" }),
    );

    await openRowMenu(14);
    await userEvent.click(await screen.findByRole("menuitem", { name: "Keluarkan" }));

    await waitFor(() => expect(mockedRemove).toHaveBeenCalledWith(3, 14));
    await waitFor(() =>
      expect(mockedGetTeam).toHaveBeenLastCalledWith(3, { sort: "name", direction: "asc" }),
    );
  });
});
