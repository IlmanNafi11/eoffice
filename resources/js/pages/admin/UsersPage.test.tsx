/**
 * Unit test UsersPage (modul admin — Task 4).
 * Kontrak yang dijaga (plan Task 4):
 * - mount → dispatch `fetchUsers` query bersih (halaman 1);
 * - tabel render nama/NIP/email/tim/role/aktif; pagination → fetch halaman
 *   tujuan dengan per_page aktif;
 * - gate permission sintetik (bukan role): tanpa `user.create` tanpa tombol
 *   "Buat User", tanpa `user.import` tanpa "Import", tanpa `user.delete`
 *   tanpa hapus; gate by DATA resource (`can()`), never by role name;
 * - import: file input `.xlsx,.xls,.csv` → panel hasil {imported, skipped,
 *   errors[]}; list di-refresh pasca import sukses;
 * - hapus per baris + confirm dialog; list refresh pasca hapus sukses;
 * - klik baris → navigasi ke `/admin/users/{id}/edit`;
 * - error pasca-mutasi TIDAK lenyap saat refetch (a602c46 di level slice).
 */
import { beforeEach, describe, expect, it, vi } from "vitest";
import type { Mock } from "vitest";
import userEvent from "@testing-library/user-event";
import type { UserEvent } from "@testing-library/user-event";
import { fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter, Route, Routes } from "react-router-dom";
import { Provider } from "react-redux";
import type { AdminUser, PaginationMeta } from "@/api/types";
const mockNavigate = vi.fn();
vi.mock("react-router-dom", async () => {
  const actual = await vi.importActual<typeof import("react-router-dom")>("react-router-dom");
  return { ...actual, useNavigate: () => mockNavigate };
});

vi.mock("@/api/admin", () => ({
  listUsers: vi.fn(),
  createUser: vi.fn(),
  getUserById: vi.fn(),
  updateUser: vi.fn(),
  deleteUser: vi.fn(),
  importUsers: vi.fn(),
  listRoles: vi.fn(),
  updateRolePermissions: vi.fn(),
  listPermissions: vi.fn(),
  listSettings: vi.fn(),
  updateSetting: vi.fn(),
}));

import * as adminApi from "@/api/admin";
import { UsersPage } from "@/pages/admin/UsersPage";
import { makeStore } from "@/store";
import { setUser } from "@/store/authSlice";
import { ApiError } from "@/api/client";
import { Toaster } from "@/components/ui/sonner";

const mockedListUsers = adminApi.listUsers as unknown as Mock;
const mockedDelete = adminApi.deleteUser as unknown as Mock;
const mockedImport = adminApi.importUsers as unknown as Mock;

const meta: PaginationMeta = { current_page: 1, last_page: 2, per_page: 15, total: 18 };

const userA: AdminUser = {
  id: 12,
  name: "Dewi Lestari",
  nip: "199503152024011002",
  email: "dewi@kominfo.go.id",
  is_active: true,
  roles: ["staf"],
  permissions: ["wfh.report.create"],
  team: { id: 3, name: "Tim Aplikasi", leader: { id: 5, name: "Siti" }, field: { id: 1, name: "Bidang TI" } },
};

const userB: AdminUser = {
  id: 13,
  name: "Budi Santoso",
  nip: "199001012023011001",
  email: "budi@kominfo.go.id",
  is_active: false,
  roles: ["kepala_tim"],
  permissions: [],
};

// Role di luar kontrak `AdminRoleName` → fallback nama mentah, tidak crash.
const userC: AdminUser = {
  id: 14,
  name: "Rara Amara",
  nip: "199701012025011001",
  email: "rara@kominfo.go.id",
  is_active: true,
  roles: ["superadmin" as AdminUser["roles"][number]],
  permissions: [],
};

const adminUser = {
  id: 1,
  name: "Admin Utama",
  nip: "198001012023011001",
  email: "admin@kominfo.go.id",
  must_change_password: false,
  is_active: true,
  roles: ["admin"],
  permissions: ["user.manage", "user.create", "user.update", "user.delete", "user.import"],
};

function renderPageAs(permissions: string[]) {
  const store = makeStore();
  store.dispatch(setUser({ ...adminUser, permissions }));
  mockNavigate.mockClear();
  render(
    <Provider store={store}>
      {/* Toaster asli: toast dirender ke document.body (portal sonner). */}
      <Toaster position="top-right" richColors />
      <MemoryRouter initialEntries={["/admin/users"]}>
        <Routes>
          <Route path="/admin/users" element={<UsersPage />} />
        </Routes>
      </MemoryRouter>
    </Provider>,
  );
  return store;
}

beforeEach(() => {
  vi.clearAllMocks();
  mockedListUsers.mockResolvedValue({ users: [userA, userB, userC], meta });
});

/** Input file tersembunyi milik `FileInput` (sr-only, id dari halaman). */
function importInput(): HTMLInputElement {
  return document.getElementById("admin-import-file") as HTMLInputElement;
}

describe("UsersPage — list & pagination", () => {
  it("mount → fetchUsers query bersih (tanpa params, page 1)", async () => {
    renderPageAs(["user.manage"]);
    await waitFor(() => expect(screen.getByText("Dewi Lestari")).toBeTruthy());
    expect(mockedListUsers).toHaveBeenCalledWith({});
  });

  it("baris render nama, NIP, email, tim, role, status aktif", async () => {
    renderPageAs(["user.manage"]);
    await waitFor(() => expect(screen.getByText("Dewi Lestari")).toBeTruthy());

    const row = screen.getByTestId("user-row-12");
    expect(within(row).getByText("199503152024011002")).toBeTruthy();
    expect(within(row).getByText("dewi@kominfo.go.id")).toBeTruthy();
    expect(within(row).getByText("Tim Aplikasi")).toBeTruthy();
    expect(within(row).getByText("Staf")).toBeTruthy();
    expect(within(row).getByText("Aktif")).toBeTruthy();

    const rowB = screen.getByTestId("user-row-13");
    expect(within(rowB).getByText("Nonaktif")).toBeTruthy();

    const rowC = screen.getByTestId("user-row-14");
    expect(within(rowC).getByText("superadmin")).toBeTruthy();
  });

  it("pagination → fetch halaman 2 (per_page ikut meta efektif)", async () => {
    const u = userEvent.setup();
    renderPageAs(["user.manage"]);
    await waitFor(() => expect(screen.getByText("Dewi Lestari")).toBeTruthy());

    await u.click(screen.getByRole("button", { name: "Berikutnya" }));

    await waitFor(() =>
      expect(mockedListUsers).toHaveBeenLastCalledWith({ page: 2, per_page: 15 }),
    );
  });
});

describe("UsersPage — permission gates (sintetik, bukan role)", () => {
  it("admin penuh melihat tombol Buat User, Import, hapus per baris", async () => {
    const u = userEvent.setup();
    renderPageAs(["user.manage", "user.create", "user.import", "user.delete"]);
    await waitFor(() => expect(screen.getByText("Dewi Lestari")).toBeTruthy());

    expect(screen.getByRole("button", { name: /buat user/i })).toBeTruthy();
    expect(screen.getByLabelText("Pilih file import")).toBeTruthy(); // tombol FileInput
    await u.click(screen.getByTestId("user-actions-12"));
    expect(await screen.findByTestId(`delete-user-12`)).toBeTruthy();
  });

  it("tanpa user.create → tanpa tombol Buat User", async () => {
    renderPageAs(["user.manage", "user.import", "user.delete"]);
    await waitFor(() => expect(screen.getByText("Dewi Lestari")).toBeTruthy());
    expect(screen.queryByRole("button", { name: /buat user/i })).toBeNull();
    expect(screen.getByLabelText("Pilih file import")).toBeTruthy(); // tombol FileInput
  });

  it("tanpa user.import → tanpa input file import", async () => {
    renderPageAs(["user.manage", "user.create", "user.delete"]);
    await waitFor(() => expect(screen.getByText("Dewi Lestari")).toBeTruthy());
    expect(screen.queryByLabelText("Pilih file import")).toBeNull();
  });

  it("tanpa user.update maupun user.delete → kolom Aksi + trigger absen", async () => {
    renderPageAs(["user.manage", "user.create", "user.import"]);
    await waitFor(() => expect(screen.getByText("Dewi Lestari")).toBeTruthy());
    expect(screen.queryByTestId("user-actions-12")).toBeNull();
    expect(screen.queryByTestId("delete-user-12")).toBeNull();
  });

  it("admin penuh: trigger dropdown per baris ada; item Perbarui navigasi ke edit", async () => {
    const u = userEvent.setup();
    renderPageAs(["user.manage", "user.update", "user.delete"]);
    await waitFor(() => expect(screen.getByText("Dewi Lestari")).toBeTruthy());

    const trigger = screen.getByTestId("user-actions-12");
    expect(trigger.getAttribute("aria-label")).toBe("Aksi Dewi Lestari");
    await u.click(trigger);

    const edit = await screen.findByTestId("edit-user-12");
    await u.click(edit);
    expect(mockNavigate).toHaveBeenCalledWith("/admin/users/12/edit");
  });

  it("admin penuh: item Hapus membuka dialog konfirmasi lama", async () => {
    const u = userEvent.setup();
    renderPageAs(["user.manage", "user.update", "user.delete"]);
    await waitFor(() => expect(screen.getByText("Dewi Lestari")).toBeTruthy());

    await u.click(screen.getByTestId("user-actions-13"));
    await u.click(await screen.findByTestId("delete-user-13"));

    expect(await screen.findByRole("dialog")).toBeTruthy();
  });

  it("pemegang hanya user.update: dropdown ada, item Hapus absen", async () => {
    renderPageAs(["user.manage", "user.update"]);
    await waitFor(() => expect(screen.getByText("Dewi Lestari")).toBeTruthy());

    expect(screen.getByTestId("user-actions-12")).toBeTruthy();
    const u = userEvent.setup();
    await u.click(screen.getByTestId("user-actions-12"));
    expect(await screen.findByTestId("edit-user-12")).toBeTruthy();
    expect(screen.queryByTestId("delete-user-12")).toBeNull();
  });

  it("pemegang hanya user.delete: dropdown ada, item Perbarui absen", async () => {
    renderPageAs(["user.manage", "user.delete"]);
    await waitFor(() => expect(screen.getByText("Dewi Lestari")).toBeTruthy());

    expect(screen.getByTestId("user-actions-12")).toBeTruthy();
    const u = userEvent.setup();
    await u.click(screen.getByTestId("user-actions-12"));
    expect(await screen.findByTestId("delete-user-12")).toBeTruthy();
    expect(screen.queryByTestId("edit-user-12")).toBeNull();
  });
});

describe("UsersPage — import", () => {
  it("upload file → importUsers(file) → panel hasil {imported, skipped, errors[]} + list refresh", async () => {
    const u = userEvent.setup();
    mockedImport.mockResolvedValueOnce({
      imported: 3,
      skipped: 1,
      errors: ["Baris 4: NIP 199001012023011001 sudah terdaftar."],
    });
    renderPageAs(["user.manage", "user.import"]);
    await waitFor(() => expect(screen.getByText("Dewi Lestari")).toBeTruthy());

    const file = new File(["nip,name"], "users.csv", { type: "text/csv" });
    await u.upload(importInput(), file);

    await waitFor(() => expect(mockedImport).toHaveBeenCalledTimes(1));
    expect(mockedImport.mock.calls[0]?.[0]).toBeInstanceOf(File);

    // Panel hasil tersaji.
    await waitFor(() => expect(screen.getByTestId("import-result")).toBeTruthy());
    const panel = screen.getByTestId("import-result");
    // Perubahan status diumumkan ke screen reader tanpa memindahkan fokus.
    expect(panel.getAttribute("role")).toBe("status");
    expect(within(panel).getByText(/3.*diimpor/i)).toBeTruthy();
    expect(within(panel).getByText(/1.*dilewati/i)).toBeTruthy();
    expect(
      within(panel).getByText("Baris 4: NIP 199001012023011001 sudah terdaftar."),
    ).toBeTruthy();

    // List di-refresh pasca import sukses.
    await waitFor(() =>
      expect(mockedListUsers).toHaveBeenCalledTimes(2),
    );
  });

  it("import ekstensi tak diizinkan → pesan format tersaji, importUsersThunk tak dipanggil", async () => {
    renderPageAs(["user.manage", "user.import"]);
    await waitFor(() => expect(screen.getByText("Dewi Lestari")).toBeTruthy());

    // fireEvent (bukan userEvent.upload): user-event v14 mematuhi `accept`,
    // meng-drop evil.exe sebelum onChange; ini menguji guard ekstensi kita.
    fireEvent.change(importInput(), {
      target: { files: [new File(["x"], "evil.exe", { type: "application/octet-stream" })] },
    });

    expect(await screen.findByText("Format file harus .xlsx, .xls, atau .csv.")).toBeTruthy();
    expect(mockedImport).not.toHaveBeenCalled();
  });

  it("import gagal (422) → pesan server tersaji; list tidak di-refresh", async () => {
    mockedImport.mockRejectedValueOnce(
      new ApiError("validation", "Import gagal. Silakan periksa format file.", { status: 422 }),
    );
    const u = userEvent.setup();
    renderPageAs(["user.manage", "user.import"]);
    await waitFor(() => expect(screen.getByText("Dewi Lestari")).toBeTruthy());

    await u.upload(importInput(), new File(["x"], "bad.csv", { type: "text/csv" }));

    await waitFor(() =>
      expect(screen.getByText("Import gagal. Silakan periksa format file.")).toBeTruthy(),
    );
    expect(mockedListUsers).toHaveBeenCalledTimes(1);
  });
});

describe("UsersPage — hapus user", () => {
  it("klik hapus → confirm dialog → deleteUser → list refresh", async () => {
    const u = userEvent.setup();
    mockedDelete.mockResolvedValueOnce("User berhasil dihapus.");
    renderPageAs(["user.manage", "user.delete"]);
    await waitFor(() => expect(screen.getByText("Dewi Lestari")).toBeTruthy());
    await u.click(screen.getByTestId("user-actions-13"));
    await u.click(await screen.findByTestId("delete-user-13"));
    // Confirm dialog muncul.
    const dialog = await screen.findByRole("dialog");
    expect(dialog).toBeTruthy();


    await u.click(within(dialog).getByRole("button", { name: /hapus/i }));

    await waitFor(() => expect(mockedDelete).toHaveBeenCalledWith(13));
    // List di-refresh pasca hapus sukses.
    await waitFor(() => expect(mockedListUsers).toHaveBeenCalledTimes(2));
  });

  it("hapus gagal → pesan server dirender DI DALAM dialog; user tidak hilang", async () => {
    const u = userEvent.setup();
    mockedDelete.mockRejectedValueOnce(
      new ApiError("http", "This action is unauthorized.", { status: 403 }),
    );
    renderPageAs(["user.manage", "user.delete"]);
    await waitFor(() => expect(screen.getByText("Dewi Lestari")).toBeTruthy());

    await u.click(screen.getByTestId("user-actions-13"));
    await u.click(await screen.findByTestId("delete-user-13"));
    const dialog = await screen.findByRole("dialog");
    await u.click(within(dialog).getByRole("button", { name: /hapus/i }));

    // Pesan server dirender di dalam DialogContent (overlay tak menutupinya).
    await waitFor(() =>
      expect(within(dialog).getByText("This action is unauthorized.")).toBeTruthy(),
    );
    expect(within(dialog).getByTestId("delete-error")).toBeTruthy();
    expect(screen.getByText("Budi Santoso")).toBeTruthy();
    expect(mockedListUsers).toHaveBeenCalledTimes(1);
  });

  it("import >10 MB → pesan ukuran tersaji, tidak memanggil importUsersThunk", async () => {
    const u = userEvent.setup();
    renderPageAs(["user.manage", "user.import"]);
    await waitFor(() => expect(screen.getByText("Dewi Lestari")).toBeTruthy());

    const file = new File(["x".repeat(10 * 1024 * 1024 + 1)], "big.csv", {
      type: "text/csv",
    });
    await u.upload(importInput(), file);

    expect(screen.getByText("Ukuran file melebihi 10 MB.")).toBeTruthy();
    expect(mockedImport).not.toHaveBeenCalled();
  });
});

describe("UsersPage — spinner pending + toast hapus (T7a)", () => {
  function openDeleteDialog(u: UserEvent) {
    return (async () => {
      await u.click(screen.getByTestId("user-actions-13"));
      await u.click(await screen.findByTestId("delete-user-13"));
      return await screen.findByRole("dialog");
    })();
  }

  it("sukses hapus → toast sukses teks server + dialog tertutup", async () => {
    const u = userEvent.setup();
    mockedDelete.mockResolvedValueOnce("User berhasil dihapus.");
    renderPageAs(["user.manage", "user.delete"]);
    await waitFor(() => expect(screen.getByText("Dewi Lestari")).toBeTruthy());

    const dialog = await openDeleteDialog(u);
    await u.click(within(dialog).getByRole("button", { name: /hapus/i }));

    await waitFor(() => {
      const toast = document.querySelector("[data-sonner-toast]");
      expect(toast).toBeTruthy();
      expect(toast!.textContent).toContain("User berhasil dihapus.");
    });
    expect(screen.queryByRole("dialog")).toBeNull();
  });

  it("gagal hapus → toast pesan server + banner inline DI DALAM dialog tetap", async () => {
    const u = userEvent.setup();
    mockedDelete.mockRejectedValueOnce(
      new ApiError("http", "This action is unauthorized.", { status: 403 }),
    );
    renderPageAs(["user.manage", "user.delete"]);
    await waitFor(() => expect(screen.getByText("Dewi Lestari")).toBeTruthy());

    const dialog = await openDeleteDialog(u);
    await u.click(within(dialog).getByRole("button", { name: /hapus/i }));

    await waitFor(() => {
      const toast = document.querySelector("[data-sonner-toast]");
      expect(toast).toBeTruthy();
      expect(toast!.textContent).toContain("This action is unauthorized.");
    });
    // Banner inline di dalam dialog tetap dirender.
    expect(within(dialog).getByTestId("delete-error").textContent).toContain(
      "This action is unauthorized.",
    );
  });

  it("tombol Hapus aria-busy selama deleteUser in-flight (mock never-resolves)", async () => {
    const u = userEvent.setup();
    mockedDelete.mockImplementation(() => new Promise(() => {}));
    renderPageAs(["user.manage", "user.delete"]);
    await waitFor(() => expect(screen.getByText("Dewi Lestari")).toBeTruthy());

    const dialog = await openDeleteDialog(u);
    const hapus = within(dialog).getByRole("button", { name: /hapus/i });
    await u.click(hapus);

    await waitFor(() => {
      expect(hapus.getAttribute("aria-busy")).toBe("true");
    });
  });
});

describe("UsersPage — navigasi edit", () => {
  it("nama user adalah Link keyboard-reachable ke /admin/users/{id}/edit", async () => {
    renderPageAs(["user.manage"]);
    await waitFor(() => expect(screen.getByText("Dewi Lestari")).toBeTruthy());

    const link = screen.getByRole("link", { name: "Dewi Lestari" });
    expect(link.getAttribute("href")).toBe("/admin/users/12/edit");
  });
});

describe("UsersPage — sort kolom Nama (Task 14)", () => {
  /** Header sortable kolom Nama (satu-satunya kolom di whitelist backend users). */
  const nameHeader = () => screen.getByRole("button", { name: /^nama$/i });

  it("klik header Nama → refetch sort=name asc page 1 + aria-sort ascending", async () => {
    const u = userEvent.setup();
    renderPageAs(["user.manage"]);
    await waitFor(() => expect(screen.getByText("Dewi Lestari")).toBeTruthy());
    mockedListUsers.mockClear();

    await u.click(nameHeader());

    await waitFor(() => {
      expect(mockedListUsers).toHaveBeenLastCalledWith({
        sort: "name",
        direction: "asc",
        page: 1,
      });
    });
    expect(
      screen.getByRole("columnheader", { name: /^nama$/i }).getAttribute("aria-sort"),
    ).toBe("ascending");
  });

  it("klik header Nama aktif men-toggle arah ke desc", async () => {
    const u = userEvent.setup();
    renderPageAs(["user.manage"]);
    await waitFor(() => expect(screen.getByText("Dewi Lestari")).toBeTruthy());

    await u.click(nameHeader());
    await waitFor(() =>
      expect(mockedListUsers).toHaveBeenLastCalledWith({
        sort: "name",
        direction: "asc",
        page: 1,
      }),
    );

    await u.click(nameHeader());
    await waitFor(() =>
      expect(mockedListUsers).toHaveBeenLastCalledWith({
        sort: "name",
        direction: "desc",
        page: 1,
      }),
    );
    expect(
      screen.getByRole("columnheader", { name: /^nama$/i }).getAttribute("aria-sort"),
    ).toBe("descending");
  });

  it("pagination membawa sort aktif dan kembali ke halaman tujuan", async () => {
    const u = userEvent.setup();
    renderPageAs(["user.manage"]);
    await waitFor(() => expect(screen.getByText("Dewi Lestari")).toBeTruthy());

    await u.click(nameHeader());
    await waitFor(() =>
      expect(mockedListUsers).toHaveBeenLastCalledWith({
        sort: "name",
        direction: "asc",
        page: 1,
      }),
    );

    await u.click(screen.getByRole("button", { name: "Berikutnya" }));
    await waitFor(() =>
      expect(mockedListUsers).toHaveBeenLastCalledWith({
        sort: "name",
        direction: "asc",
        page: 2,
        per_page: 15,
      }),
    );
  });

  it("import sukses me-refresh list dengan sort aktif", async () => {
    const u = userEvent.setup();
    renderPageAs(["user.manage", "user.import"]);
    await waitFor(() => expect(screen.getByText("Dewi Lestari")).toBeTruthy());

    await u.click(nameHeader());
    await waitFor(() =>
      expect(mockedListUsers).toHaveBeenLastCalledWith({
        sort: "name",
        direction: "asc",
        page: 1,
      }),
    );

    mockedImport.mockResolvedValueOnce({ imported: 1, skipped: 0, errors: [] });
    const file = new File(["x"], "users.xlsx", {
      type: "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
    });
    fireEvent.change(importInput(), { target: { files: [file] } });

    await waitFor(() =>
      expect(mockedListUsers).toHaveBeenLastCalledWith({
        sort: "name",
        direction: "asc",
        page: 1,
        per_page: 15,
      }),
    );
  });
});
