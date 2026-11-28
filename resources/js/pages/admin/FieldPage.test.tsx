/**
 * Unit test FieldPage (modul organization-management — plan Task 6).
 * Kontrak yang dijaga:
 * - mount → `getField` + `listAssignableUsers` (picker memuat user tanpa tim,
 *   termasuk yang `team: null` — hasil Task 4 backend);
 * - nama bidang ter-render; kepala bidang saat ini terpilih di picker;
 * - simpan → `updateField({ name, head_id })` dengan nilai draft terkini
 *   (nama yang diedit + kepala yang dipilih), lalu refetch resource;
 * - gagal simpan → toast error dengan pesan server (tanpa crash).
 */
import { beforeEach, describe, expect, it, vi } from "vitest";
import type { Mock } from "vitest";
import { userEvent } from "@/test/portal";
import { render, screen, waitFor } from "@testing-library/react";
import { Provider } from "react-redux";
import type { PickerUser } from "@/api/types";

vi.mock("@/api/organization", () => ({
  getField: vi.fn(),
  updateField: vi.fn(),
  listAssignableUsers: vi.fn(),
}));

import * as organizationApi from "@/api/organization";
import { FieldPage } from "@/pages/admin/FieldPage";
import { makeStore } from "@/store";
import { setUser } from "@/store/authSlice";
import { ApiError } from "@/api/client";
import { Toaster } from "@/components/ui/sonner";

const mockedGetField = organizationApi.getField as unknown as Mock;
const mockedUpdateField = organizationApi.updateField as unknown as Mock;
const mockedListAssignableUsers = organizationApi.listAssignableUsers as unknown as Mock;

const field = {
  id: 1,
  name: "Bidang Aplikasi Dan Informatika",
  head_id: 12,
  head: { id: 12, name: "Kepala Bidang" },
  teams_count: 3,
};

const pickerUsers: PickerUser[] = [
  { id: 12, name: "Kepala Bidang", nip: "198001012023011001", team: null },
  { id: 20, name: "Budi Santoso", nip: "199001012024011001", team: null },
  {
    id: 30,
    name: "Sari Dewi",
    nip: "199101012024011002",
    team: { id: 3, name: "Tim Aplikasi" },
  },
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
      <Toaster position="top-right" richColors />
      <FieldPage />
    </Provider>,
  );
}

beforeEach(() => {
  vi.clearAllMocks();
  mockedGetField.mockResolvedValue(field);
  mockedListAssignableUsers.mockResolvedValue(pickerUsers);
  mockedUpdateField.mockImplementation(async (input: { name: string; head_id: number | null }) => ({
    ...field,
    name: input.name,
    head_id: input.head_id,
    head: input.head_id === null ? null : { id: input.head_id, name: "Baru" },
  }));
});

describe("FieldPage — render awal", () => {
  it("mount memuat field + picker; nama bidang ter-render", async () => {
    renderPage();

    await waitFor(() => expect(mockedGetField).toHaveBeenCalledTimes(1));
    await waitFor(() => expect(mockedListAssignableUsers).toHaveBeenCalledTimes(1));
    expect(await screen.findByDisplayValue("Bidang Aplikasi Dan Informatika")).toBeTruthy();
  });

  it("kepala bidang saat ini terpilih di picker (label nama head)", async () => {
    renderPage();

    await waitFor(() =>
      expect(screen.getByRole("combobox", { name: /kepala bidang/i }).textContent).toContain(
        "Kepala Bidang",
      ),
    );
  });
});

describe("FieldPage — simpan", () => {
  it("edit nama + ganti kepala → updateField mengirim draft terkini", async () => {
    renderPage();
    await screen.findByDisplayValue("Bidang Aplikasi Dan Informatika");

    const nameInput = screen.getByDisplayValue("Bidang Aplikasi Dan Informatika");
    await userEvent.clear(nameInput);
    await userEvent.type(nameInput, "Bidang Baru");

    // Ganti kepala: buka picker, pilih "Budi Santoso" (user tanpa tim).
    await userEvent.click(screen.getByRole("combobox", { name: /kepala bidang/i }));
    await userEvent.click(await screen.findByText("Budi Santoso"));

    await userEvent.click(screen.getByRole("button", { name: /simpan/i }));

    await waitFor(() =>
      expect(mockedUpdateField).toHaveBeenCalledWith({ name: "Bidang Baru", head_id: 20 }),
    );
  });

  it("setelah simpan sukses, refetch getField memuat resource terbaru", async () => {
    renderPage();
    await screen.findByDisplayValue("Bidang Aplikasi Dan Informatika");

    await userEvent.click(screen.getByRole("button", { name: /simpan/i }));

    await waitFor(() => expect(mockedGetField).toHaveBeenCalledTimes(2));
  });

  it("gagal simpan 422 → toast memuat pesan server, tanpa refetch", async () => {
    mockedUpdateField.mockRejectedValue(
      new ApiError("validation", "The name has already been taken.", { status: 422 }),
    );
    renderPage();
    await screen.findByDisplayValue("Bidang Aplikasi Dan Informatika");

    await userEvent.click(screen.getByRole("button", { name: /simpan/i }));

    await waitFor(() => expect(mockedUpdateField).toHaveBeenCalledTimes(1));
    expect(await screen.findByText(/name has already been taken/i)).toBeTruthy();
    expect(mockedGetField).toHaveBeenCalledTimes(1);
  });
});

describe("FieldPage — read-only", () => {
  it("user tanpa organization.manage melihat bidang tanpa kontrol pengelolaan", async () => {
    const store = makeStore();
    store.dispatch(setUser({ ...adminUser, permissions: [] }));
    render(
      <Provider store={store}>
        <Toaster position="top-right" richColors />
        <FieldPage />
      </Provider>,
    );

    await waitFor(() => expect(screen.getByDisplayValue("Bidang Aplikasi Dan Informatika")).toBeTruthy());

    expect((screen.getByDisplayValue("Bidang Aplikasi Dan Informatika") as HTMLInputElement).disabled).toBe(true);
    expect(screen.queryByRole("button", { name: /simpan/i })).toBeNull();
    expect(screen.getByRole("combobox", { name: /kepala bidang/i })).toBeTruthy();
  });
});
