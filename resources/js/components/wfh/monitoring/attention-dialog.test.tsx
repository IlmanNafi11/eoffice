/**
 * Unit test dialog pengingat laporan WFH (Task 7,
 * plan wfh-monitoring-dashboard). Kontrak yang dijaga:
 * - semua user dirender sebagai baris tabel dengan checkbox per baris;
 * - select-all mencentang semua baris;
 * - tombol "Kirim Pengingat (N)" — disabled saat 0 terpilih;
 * - kirim sukses → dispatch `remindWfhUsers({user_ids, date})`,
 *   konfirmasi "N pengingat terkirim", dialog ditutup;
 * - kirim gagal → pesan server tampil, dialog tetap terbuka;
 * - label dialog menyebut tanggal terpilih.
 */
import { describe, expect, it, vi, beforeEach } from "vitest";
import type { Mock } from "vitest";
import { render, screen, waitFor } from "@testing-library/react";
import { Provider } from "react-redux";

import type { MonitoringUser } from "@/api/types";
import { AttentionDialog } from "@/components/wfh/monitoring/attention-dialog";
import { makeStore } from "@/store";
import { userEvent } from "@/test/portal";

vi.mock("@/api/wfh-monitoring", () => ({
  getWfhMonitoring: vi.fn(),
  adminListWfhReports: vi.fn(),
  exportTeamWfhPdf: vi.fn(),
  remindWfhUsers: vi.fn(),
}));
import * as wfhMonitoringApi from "@/api/wfh-monitoring";
import { ApiError } from "@/api/client";

const mockedRemind = wfhMonitoringApi.remindWfhUsers as unknown as Mock;

const users: MonitoringUser[] = [
  {
    id: 1,
    name: "Andi Prasetyo",
    nip: "199001012023011001",
    email: "andi@kominfo.go.id",
    is_active: true,
    team_id: 3,
    team: { id: 3, name: "Tim Aplikasi" },
  },
  {
    id: 2,
    name: "Citra Dewi",
    nip: "199203012023011002",
    email: "citra@kominfo.go.id",
    is_active: true,
    team_id: 3,
    team: { id: 3, name: "Tim Aplikasi" },
  },
  {
    id: 3,
    name: "Budi Santoso",
    nip: "198805012020011003",
    email: "budi@kominfo.go.id",
    is_active: true,
    team_id: null,
    team: null,
  },
];

function renderDialog() {
  const onOpenChange = vi.fn();
  const store = makeStore();
  render(
    <Provider store={store}>
      <AttentionDialog open onOpenChange={onOpenChange} users={users} date="2026-11-28" />
    </Provider>,
  );
  return { onOpenChange };
}

beforeEach(() => {
  vi.clearAllMocks();
});

describe("AttentionDialog", () => {
  it("renders all users with checkbox, team name, and the selected date", () => {
    renderDialog();

    expect(screen.getByRole("dialog")).toBeTruthy();
    expect(screen.getByText(/28 November 2026/)).toBeTruthy();
    expect(screen.getByText("Andi Prasetyo")).toBeTruthy();
    expect(screen.getByText("Citra Dewi")).toBeTruthy();
    expect(screen.getByText("Budi Santoso")).toBeTruthy();
    expect(screen.getAllByText("Tim Aplikasi")).toHaveLength(2);

    expect(screen.getAllByRole("checkbox")).toHaveLength(4); // select-all + 3 baris
  });

  it("select-all checks every row checkbox", async () => {
    renderDialog();

    await userEvent.click(screen.getByLabelText(/pilih semua/i));
    const boxes = screen.getAllByRole("checkbox");
    // Semua checkbox (select-all + 3 baris) tercentang; Radix menyimpan
    // state checked di data attribute, bukan property `.checked`.
    for (const box of boxes) {
      expect(box.getAttribute("data-state")).toBe("checked");
    }
    expect(screen.getByRole("button", { name: "Kirim Pengingat (3)" })).toBeTruthy();
  });

  it("send button is disabled at 0 selected", () => {
    renderDialog();

    const send = screen.getByRole("button", { name: /kirim pengingat/i }) as HTMLButtonElement;
    expect(send.textContent).toContain("Kirim Pengingat (0)");
    expect(send.disabled).toBe(true);
  });

  it("successful send dispatches remindWfhUsers, confirms, and closes", async () => {
    const { onOpenChange } = renderDialog();
    mockedRemind.mockResolvedValue({ sent: 2 });

    // Pilih 2 baris (Andi + Citra) lewat checkbox masing-masing.
    await userEvent.click(screen.getByLabelText(/pilih andi prasetyo/i));
    await userEvent.click(screen.getByLabelText(/pilih citra dewi/i));

    await userEvent.click(screen.getByRole("button", { name: "Kirim Pengingat (2)" }));

    await waitFor(() => {
      expect(mockedRemind).toHaveBeenCalledTimes(1);
    });
    // Thunk dipanggil dengan body yang benar.
    await waitFor(() => {
      expect(mockedRemind.mock.calls[0]![0]).toEqual({
        user_ids: [1, 2],
        date: "2026-11-28",
      });
    });
    // Konfirmasi memakai hitungan `sent` dari respons.
    expect(await screen.findByText("2 pengingat terkirim")).toBeTruthy();
    // Dialog ditutup lewat onOpenChange(false).
    await waitFor(() => {
      expect(onOpenChange).toHaveBeenCalledWith(false);
    });
  });

  it("failed send shows the server message and keeps the dialog open", async () => {
    const { onOpenChange } = renderDialog();
    mockedRemind.mockRejectedValue(
      new ApiError("validation", "User sudah mengirim laporan.", { status: 422 }),
    );

    await userEvent.click(screen.getByLabelText(/pilih andi prasetyo/i));
    await userEvent.click(screen.getByRole("button", { name: "Kirim Pengingat (1)" }));

    expect(await screen.findByText("User sudah mengirim laporan.")).toBeTruthy();
    expect(onOpenChange).not.toHaveBeenCalledWith(false);
    expect(screen.queryByText(/terkirim/)).toBeNull();
  });
});
