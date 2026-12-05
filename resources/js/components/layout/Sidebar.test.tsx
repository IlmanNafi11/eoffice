/**
 * Test kartu CTA laporan WFH di footer sidebar (Task 7, plan
 * wfh-monitoring-ux). Kontrak yang dijaga:
 * - pemegang `wfh.report.create` melihat kartu `sidebar-wfh-cta` dengan
 *   judul "Laporkan WFH sebelum terlewat", deskripsi "Laporan hari ini belum
 *   terkirim.", dan tombol `sidebar-wfh-cta-button` berisi "Laporkan sekarang"
 *   yang menuju `/wfh`;
 * - tanpa permission itu (atau tanpa sesi) kartu sama sekali tidak dirender;
 * - kartu hilang saat sidebar diciutkan ke mode ikon — kelas
 *   `group-data-[collapsible=icon]:hidden` ada di container — pin LEVEL
 *   CLASS, bukan render state collapsed sungguhan (bila mekanisme
 *   collapsible berubah, sesuaikan assertion di sini).
 */
import { afterEach, describe, expect, it } from "vitest";
import { cleanup, render, screen } from "@testing-library/react";
import { Provider } from "react-redux";
import { MemoryRouter } from "react-router-dom";

import type { AuthUser } from "@/api/types";
import { Sidebar } from "@/components/layout/Sidebar";
import { SidebarProvider } from "@/components/ui/sidebar";
import { makeStore } from "@/store";
import { setUser } from "@/store/authSlice";

afterEach(() => {
  cleanup();
});

function userWith(permissions: string[]): AuthUser {
  return {
    id: 1,
    name: "Budi Santoso",
    nip: "199001012023011001",
    email: "budi@kominfo.go.id",
    position: "Staf Bidang Infrastruktur",
    must_change_password: false,
    is_active: true,
    roles: ["staf"],
    permissions,
  };
}

/** Render sidebar telanjang (tanpa Header/Outlet) dengan sesi opsional. */
function renderSidebar(user: AuthUser | null) {
  const store = makeStore();
  if (user) store.dispatch(setUser(user));

  render(
    <Provider store={store}>
      <MemoryRouter initialEntries={["/"]}>
        <SidebarProvider>
          <Sidebar />
        </SidebarProvider>
      </MemoryRouter>
    </Provider>,
  );
}

describe("Sidebar — kartu CTA laporan WFH", () => {
  it("renders the CTA card for wfh.report.create holders, linking to /wfh", () => {
    renderSidebar(userWith(["wfh.report.create"]));

    const cta = screen.getByTestId("sidebar-wfh-cta");
    expect(cta.textContent).toContain("Laporkan WFH sebelum terlewat");
    expect(cta.textContent).toContain("Laporan hari ini belum terkirim.");

    const button = screen.getByTestId("sidebar-wfh-cta-button");
    expect(button.getAttribute("href")).toBe("/wfh");
    expect(button.textContent).toContain("Laporkan sekarang");
  });

  it("carries the hidden-when-collapsed class on the CTA container", () => {
    // Pin level CLASS (see file docstring): this asserts the Tailwind
    // data-attribute hook exists — the actual hiding is the Sidebar util's
    // runtime `group-data-[collapsible=icon]` state, not rendered here.
    renderSidebar(userWith(["wfh.report.create"]));

    expect(
      screen.getByTestId("sidebar-wfh-cta").className.split(/\s+/),
    ).toContain("group-data-[collapsible=icon]:hidden");
  });

  it("does not render the CTA card without wfh.report.create", () => {
    renderSidebar(userWith(["wfh.monitoring.view"]));

    expect(screen.queryByTestId("sidebar-wfh-cta")).toBeNull();
  });

  it("does not render the CTA card before the session user is loaded", () => {
    renderSidebar(null);

    expect(screen.queryByTestId("sidebar-wfh-cta")).toBeNull();
  });
});
