/**
 * Render test AppShell (Sidebar + Header + Outlet) — frontend-phase1 Phase 2.
 *
 * Kontrak yang dijaga (spec §Success Criteria 3, §Boundaries):
 * - Sidebar HANYA membaca `NAV_REGISTRY` + `visibleNav(user)` — tidak ada
 *   hardcode role name di komponen.
 * - Menu berbeda antar role murni dari payload permission.
 * - Header menampilkan nama user; tombol keluar men-dispatch `logout`
 *   (POST /auth/logout) dan membersihkan state sesi.
 * - Logout di dalam ProtectedRoute yang sesungguhnya → token null → guard
 *   memindahkan route ke /login (komposit guard+header, ship review gap).
 * - Saat `user` belum termuat, header menampilkan tombol "Keluar" polos
 *   (bukan dropdown) tanpa crash.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import type { Mock } from "vitest";
import { render, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { Provider } from "react-redux";
import { MemoryRouter, Route, Routes } from "react-router-dom";
import type { AuthUser } from "@/api/types";
import type { AxiosResponse, InternalAxiosRequestConfig } from "axios";

vi.mock("@/api/auth", () => ({
  login: vi.fn(),
  logout: vi.fn(),
  me: vi.fn(),
  changePassword: vi.fn(),
  forgotPassword: vi.fn(),
  verifyOtp: vi.fn(),
  resetPassword: vi.fn(),
}));

import * as authApi from "@/api/auth";
import { AppShell } from "@/components/layout/AppShell";
import { ProtectedRoute } from "@/components/layout/ProtectedRoute";
import { makeStore } from "@/store";
import { selectToken, selectUser, setToken, setUser } from "@/store/authSlice";
import { AUTH_TOKEN_KEY, httpClient } from "@/api/client";


/** Foto avatar memakai hook object URL ber-otorisasi nyata — adapter axios
 * diganti supaya test membuktikan request bearer + blob, bukan mock hook. */
const originalAdapter = httpClient.defaults.adapter;
const createObjectUrl = vi.spyOn(URL, "createObjectURL");
const revokeObjectUrl = vi.spyOn(URL, "revokeObjectURL");
const photoRequests: Array<{ url?: string; authorization?: string }> = [];
let photoResponse: "ok" | "fail" = "ok";
let photoUrlSequence = 0;

/** jsdom tidak memuat blob: nyata — Radix AvatarImage butuh event load/error. */
const nativeImage = window.Image;
function stubImageLoad(fails: boolean) {
  window.Image = class extends nativeImage {
    constructor() {
      super();
      queueMicrotask(() => {
        if (fails) {
          this.dispatchEvent(new Event("error"));
        } else {
          Object.defineProperty(this, "complete", { value: true, configurable: true });
          Object.defineProperty(this, "naturalWidth", { value: 32, configurable: true });
          this.dispatchEvent(new Event("load"));
        }
      });
    }
  };
}

function photoAdapter(config: InternalAxiosRequestConfig) {
  photoRequests.push({
    url: config.url,
    authorization: String(config.headers.Authorization ?? ""),
  });
  const url = `blob:header-photo-${++photoUrlSequence}`;
  createObjectUrl.mockImplementation(() => url);
  const response = {
    status: photoResponse === "ok" ? 200 : 404,
    statusText: photoResponse === "ok" ? "OK" : "Not Found",
    data: photoResponse === "ok" ? new Blob(["png"], { type: "image/png" }) : undefined,
    headers: {},
    config,
  } as AxiosResponse;
  if (photoResponse === "ok") return Promise.resolve(response);
  return Promise.reject(new Error("photo fetch failed"));
}

beforeEach(() => {
  photoRequests.length = 0;
  photoResponse = "ok";
  photoUrlSequence = 0;
  stubImageLoad(false);
  createObjectUrl.mockReset();
  revokeObjectUrl.mockReset();
  httpClient.defaults.adapter = photoAdapter;
});

afterEach(() => {
  httpClient.defaults.adapter = originalAdapter;
  window.Image = nativeImage;
});
const mockedLogout = authApi.logout as unknown as Mock;

/**
 * Permission di bawah disalin dari `database/seeders/RolePermissionSeeder.php`
 * (sumber kebenaran RBAC); subset yang menentukan isi sidebar saja. Kelengkapan
 * daftar per role dijaga `lib/permissions.test.ts`.
 */
const STAF_PERMISSIONS = [
  "wfh.report.create",
  "wfh.report.update",
  "wfh.report.submit",
  "change.initiation.view",
  "change.implementation.view",
];

const KEPALA_BIDANG_PERMISSIONS = [
  "wfh.report.create",
  "wfh.report.approve",
  "wfh.monitoring.view",
  "wfh.team_report.view",
  "wfh.team_report.approve",
  "change.initiation.view",
];

function userWith(roles: string[], permissions: string[]): AuthUser {
  return {
    id: 1,
    name: "Budi Santoso",
    nip: "199001012023011001",
    email: "budi@kominfo.go.id",
    position: "Staf Bidang Infrastruktur",
    must_change_password: false,
    is_active: true,
    roles,
    permissions,
  };
}

/** Render AppShell dengan satu route anak nyata sebagai outlet. */
function renderShell(user: AuthUser) {
  const store = makeStore();
  store.dispatch(setToken("tok-shell"));
  store.dispatch(setUser(user));

  render(
    <Provider store={store}>
      <MemoryRouter initialEntries={["/"]}>
        <Routes>
          <Route element={<AppShell />}>
            <Route index element={<div>halaman outlet</div>} />
          </Route>
        </Routes>
      </MemoryRouter>
    </Provider>,
  );

  return store;
}

describe("AppShell — Sidebar dinamis dari NAV_REGISTRY", () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  it("me-render outlet di dalam shell", () => {
    renderShell(userWith(["staf"], STAF_PERMISSIONS));

    expect(screen.getByText("halaman outlet")).toBeTruthy();
  });

  it("menampilkan menu umum (Beranda, WFH) untuk staf — Profil Saya kini di dropdown avatar", () => {
    renderShell(userWith(["staf"], STAF_PERMISSIONS));

    expect(screen.getByRole("link", { name: /beranda/i })).toBeTruthy();
    expect(screen.getByRole("link", { name: /^wfh$/i })).toBeTruthy();
    // Profil Saya TIDAK lagi di sidebar (pindah ke dropdown avatar Header).
    expect(screen.queryByRole("link", { name: /profil saya/i })).toBeNull();
  });

  it("tidak menampilkan menu monitoring/manajemen user untuk staf", () => {
    renderShell(userWith(["staf"], STAF_PERMISSIONS));

    expect(screen.queryByRole("link", { name: /monitoring/i })).toBeNull();
    expect(screen.queryByRole("link", { name: /manajemen user/i })).toBeNull();
  });

  it("menampilkan menu monitoring untuk kepala bidang sesuai permission", () => {
    renderShell(userWith(["kepala_bidang"], KEPALA_BIDANG_PERMISSIONS));

    expect(screen.getByRole("link", { name: /monitoring wfh/i })).toBeTruthy();
    // Role tanpa permission tetap tidak melihat menu admin.
    expect(screen.queryByRole("link", { name: /manajemen user/i })).toBeNull();
  });

  it("memfilter per item, bukan menyembunyikan seluruh sidebar", () => {
    renderShell(userWith(["staf"], ["profile.view"]));

    expect(screen.queryByRole("link", { name: /^wfh$/i })).toBeNull();
  });

  it("menampilkan logo aplikasi di header sidebar", () => {
    renderShell(userWith(["staf"], STAF_PERMISSIONS));

    const logo = screen.getByRole("img", { name: /eoffice/i });
    expect(logo.getAttribute("src")).toBe("/images/logo-app.webp");
  });

  it("menampilkan super menu Organisasi + submenu Bidang dan Tim untuk admin", async () => {
    renderShell(userWith(["admin"], [...KEPALA_BIDANG_PERMISSIONS, "user.manage", "role.manage", "setting.manage", "organization.manage"]));
    const user = userEvent.setup();

    // Super menu render sebagai tombol expand (bukan link), submenu baru
    // muncul setelah diklik.
    const organization = screen.getByRole("button", { name: /organisasi/i });
    expect(screen.queryByRole("link", { name: /^bidang$/i })).toBeNull();
    await user.click(organization);
    expect(screen.getByRole("link", { name: /^bidang$/i })).toBeTruthy();
    expect(screen.getByRole("link", { name: /^tim$/i })).toBeTruthy();
    expect(screen.getByRole("link", { name: /^bidang$/i }).getAttribute("href")).toBe("/organization/field");
    expect(screen.getByRole("link", { name: /^tim$/i }).getAttribute("href")).toBe("/organization/teams");
  });

  it("tidak menampilkan menu Organisasi untuk staf", () => {
    renderShell(userWith(["staf"], STAF_PERMISSIONS));

    expect(screen.queryByRole("button", { name: /organisasi/i })).toBeNull();
    expect(screen.queryByRole("link", { name: /^bidang$/i })).toBeNull();
  });

  it("tidak menampilkan menu Organisasi untuk kepala bidang (admin-only seed)", () => {
    renderShell(userWith(["kepala_bidang"], KEPALA_BIDANG_PERMISSIONS));

    expect(screen.queryByRole("button", { name: /organisasi/i })).toBeNull();
    expect(screen.queryByRole("link", { name: /^bidang$/i })).toBeNull();
  });
});

describe("AppShell — Header", () => {
  beforeEach(() => {
    vi.clearAllMocks();
    window.localStorage.clear();
  });

  it("menampilkan nama dan jabatan user", () => {
    renderShell(userWith(["staf"], STAF_PERMISSIONS));

    expect(screen.getByText(/budi santoso/i)).toBeTruthy();
    expect(screen.getByText(/staf bidang infrastruktur/i)).toBeTruthy();
  });

  it("Header merender toggle tema (modul theme-modes terpasang di shell)", () => {
    renderShell(userWith(["staf"], STAF_PERMISSIONS));

    expect(screen.getByRole("button", { name: "Tema" })).toBeTruthy();
  });

  it("dropdown avatar memuat item Profil Saya di atas Keluar", async () => {
    renderShell(userWith(["staf"], STAF_PERMISSIONS));

    await userEvent.click(screen.getByTestId("user-menu"));

    const items = screen.getAllByRole("menuitem");
    const labels = items.map((item) => item.textContent ?? "");
    const profilIdx = labels.findIndex((l) => /profil saya/i.test(l));
    const keluarIdx = labels.findIndex((l) => /^keluar$/i.test(l.trim()));
    expect(profilIdx).toBeGreaterThanOrEqual(0);
    expect(keluarIdx).toBeGreaterThan(profilIdx);
  });

  it("tombol keluar me-revoke sesi dan membersihkan token", async () => {
    mockedLogout.mockResolvedValueOnce(undefined);
    const store = renderShell(userWith(["staf"], STAF_PERMISSIONS));
    expect(selectToken(store.getState())).toBe("tok-shell");

    await userEvent.click(screen.getByTestId("user-menu"));
    await userEvent.click(screen.getByRole("menuitem", { name: /keluar/i }));

    expect(mockedLogout).toHaveBeenCalledTimes(1);
    expect(selectToken(store.getState())).toBeNull();
    expect(selectUser(store.getState())).toBeNull();
    expect(window.localStorage.getItem(AUTH_TOKEN_KEY)).toBeNull();
  });

  it("logout di dalam guard memindahkan route ke /login (composite)", async () => {
    mockedLogout.mockResolvedValueOnce(undefined);
    const store = makeStore();
    store.dispatch(setToken("tok-shell"));
    store.dispatch(setUser(userWith(["staf"], STAF_PERMISSIONS)));

    render(
      <Provider store={store}>
        <MemoryRouter initialEntries={["/"]}>
          <Routes>
            <Route path="/login" element={<div data-testid="route-login">halaman login</div>} />
            <Route element={<ProtectedRoute />}>
              <Route element={<AppShell />}>
                <Route index element={<div>halaman outlet</div>} />
              </Route>
            </Route>
          </Routes>
        </MemoryRouter>
      </Provider>,
    );

    await userEvent.click(screen.getByTestId("user-menu"));
    await userEvent.click(screen.getByRole("menuitem", { name: /keluar/i }));

    // Guard membaca token null → redirect ke /login.
    expect(await screen.findByTestId("route-login")).toBeTruthy();
  });

  it("header menampilkan tombol keluar placeholder saat user belum termuat (tanpa crash)", async () => {
    const store = makeStore();
    store.dispatch(setToken("tok-shell"));

    render(
      <Provider store={store}>
        <MemoryRouter initialEntries={["/"]}>
          <Routes>
            <Route element={<AppShell />}>
              <Route index element={<div>halaman outlet</div>} />
            </Route>
          </Routes>
        </MemoryRouter>
      </Provider>,
    );

    // Header user-null menampilkan tombol "Keluar" polos (bukan dropdown).
    const keluar = screen.getByRole("button", { name: /keluar/i });
    expect(keluar).toBeTruthy();
    mockedLogout.mockResolvedValueOnce(undefined);
    await userEvent.click(keluar);
    expect(mockedLogout).toHaveBeenCalledTimes(1);
  });
});


describe("AppShell — Header avatar foto profil (T9)", () => {
  it("menampilkan foto di trigger saat fetch ber-otorisasi berhasil", async () => {
    const user = userWith(["staf"], STAF_PERMISSIONS);
    renderShell({ ...user, photo_url: "/api/profile-photos/1" });

    const photo = await screen.findByRole("img", { name: /foto profil/i });
    expect(photo.getAttribute("src")).toBe("blob:header-photo-1");
    expect(photo.closest('[data-testid="user-menu"]')).toBeTruthy();
    expect(photoRequests[0]?.url).toBe("/api/profile-photos/1");
    expect(photoRequests[0]?.authorization).toContain("Bearer tok-shell");
  });

  it("fallback inisial tetap tampil saat fetch foto gagal", async () => {
    photoResponse = "fail";
    stubImageLoad(true);
    const user = userWith(["staf"], STAF_PERMISSIONS);
    renderShell({ ...user, photo_url: "/api/profile-photos/1" });

    await waitFor(() => expect(photoRequests).toHaveLength(1));
    expect(screen.queryByRole("img", { name: /foto profil/i })).toBeNull();
    expect(screen.getByText("BS")).toBeTruthy();
  });

  it("tanpa photo_url tidak mengambil foto dan tetap memakai inisial", async () => {
    renderShell(userWith(["staf"], STAF_PERMISSIONS));

    expect(photoRequests).toHaveLength(0);
    expect(screen.getByText("BS")).toBeTruthy();
    expect(screen.queryByRole("img", { name: /foto profil/i })).toBeNull();
  });

  it("dropdown dan logout tetap bekerja saat foto tampil", async () => {
    mockedLogout.mockResolvedValueOnce(undefined);
    const store = renderShell({
      ...userWith(["staf"], STAF_PERMISSIONS),
      photo_url: "/api/profile-photos/1",
    });

    await screen.findByRole("img", { name: /foto profil/i });
    await userEvent.click(screen.getByTestId("user-menu"));
    await userEvent.click(screen.getByRole("menuitem", { name: /keluar/i }));

    expect(mockedLogout).toHaveBeenCalledTimes(1);
    expect(selectToken(store.getState())).toBeNull();
  });

  it("mengganti avatar saat Redux user mendapat photo_url baru dan me-revoke URL lama", async () => {
    const store = renderShell({
      ...userWith(["staf"], STAF_PERMISSIONS),
      photo_url: "/api/profile-photos/1",
    });
    const first = await screen.findByRole("img", { name: /foto profil/i });
    expect(first.getAttribute("src")).toBe("blob:header-photo-1");

    store.dispatch(setUser({
      ...userWith(["staf"], STAF_PERMISSIONS),
      photo_url: "/api/profile-photos/2",
    }));

    const second = await screen.findByRole("img", { name: /foto profil/i });
    await waitFor(() => expect(second.getAttribute("src")).toBe("blob:header-photo-2"));
    expect(photoRequests[1]?.url).toBe("/api/profile-photos/2");
    expect(URL.revokeObjectURL).toHaveBeenCalledWith("blob:header-photo-1");
  });
});
describe("AppShell — Header logout spinner (T7b)", () => {
  beforeEach(() => {
    vi.clearAllMocks();
    window.localStorage.clear();
  });

  it("item Keluar menampilkan status pending selama logout in-flight (mock never-resolves)", async () => {
    mockedLogout.mockImplementation(() => new Promise(() => {}));
    renderShell(userWith(["staf"], STAF_PERMISSIONS));

    await userEvent.click(screen.getByTestId("user-menu"));
    const keluar = screen.getByRole("menuitem", { name: /keluar/i });
    await userEvent.click(keluar);

    await waitFor(() => {
      expect(keluar.getAttribute("aria-busy")).toBe("true");
    });
    expect(keluar.querySelector('[data-slot="spinner"]')).toBeTruthy();
  });

  it("tombol Keluar placeholder (user null) pending selama logout", async () => {
    mockedLogout.mockImplementation(() => new Promise(() => {}));
    const store = makeStore();
    store.dispatch(setToken("tok-shell"));

    render(
      <Provider store={store}>
        <MemoryRouter initialEntries={["/"]}>
          <Routes>
            <Route element={<AppShell />}>
              <Route index element={<div>halaman outlet</div>} />
            </Route>
          </Routes>
        </MemoryRouter>
      </Provider>,
    );

    const keluar = screen.getByRole("button", { name: /keluar/i });
    await userEvent.click(keluar);

    await waitFor(() => {
      expect(keluar.getAttribute("aria-busy")).toBe("true");
    });
  });
});

describe("AppShell — header pinned, hanya konten yang scroll", () => {
  it("scroll container tunggal: SidebarInset ber-tinggi viewport, header di luar konten yang scroll", () => {
    renderShell(userWith(["staf"], STAF_PERMISSIONS));

    // SidebarInset sendiri me-render <main>; konten halaman adalah <main> kedua.
    const inset = document.querySelector<HTMLElement>('[data-slot="sidebar-inset"]');
    const header = screen.getByRole("banner");
    const content = screen.getByText("halaman outlet").closest("main");

    expect(inset).toBeTruthy();
    expect(content).toBeTruthy();
    expect(content).not.toBe(inset);
    expect(content!.parentElement).toBe(inset);
    expect(inset!.className).toContain("h-svh");
    expect(inset!.className).toContain("overflow-hidden");
    expect(content!.className).toContain("flex-1");
    expect(content!.className).toContain("overflow-y-auto");
    // Header tidak berada di dalam scroll container — ia sibling konten.
    expect(content!.contains(header)).toBe(false);
    expect(header.parentElement?.className).toContain("shrink-0");
  });
});
