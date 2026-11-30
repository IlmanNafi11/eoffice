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
import { useState } from "react";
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

  it("successful send dispatches remindWfhUsers and keeps the confirmation visible", async () => {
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
    // Regression (ship closeout B4): the confirmation used to be set and the
    // dialog closed in the same tick, so a real user never saw it. It now
    // stays visible in a status region until the dialog is closed.
    expect((await screen.findByRole("status")).textContent).toBe("2 pengingat terkirim");
    expect(screen.getByRole("dialog")).toBeTruthy();
    expect(onOpenChange).not.toHaveBeenCalledWith(false);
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
    expect(screen.queryByRole("status")).toBeNull();
  });

  function renderControlled() {
    const store = makeStore();
    function Harness() {
      const [open, setOpen] = useState(false);
      return (
        <Provider store={store}>
          <button type="button" onClick={() => setOpen(true)}>
            Buka detail
          </button>
          <AttentionDialog open={open} onOpenChange={setOpen} users={users} date="2026-11-28" />
        </Provider>
      );
    }
    render(<Harness />);
  }

  it("double send does not dispatch twice in flight", async () => {
    renderControlled();
    const { promise, resolve } = Promise.withResolvers<{ sent: number }>();
    mockedRemind.mockImplementation(() => promise);

    await userEvent.click(screen.getByText("Buka detail"));
    await userEvent.click(screen.getByLabelText(/pilih andi prasetyo/i));
    await userEvent.click(screen.getByRole("button", { name: "Kirim Pengingat (1)" }));

    expect(mockedRemind).toHaveBeenCalledTimes(1);
    resolve({ sent: 1 });
    expect((await screen.findByRole("status")).textContent).toBe("1 pengingat terkirim");
  });

  it("closing via Escape resets selection and confirmation for the next open", async () => {
    // Regression (ship closeout B3): only the "Tutup" button reset state, so
    // Esc/overlay/X re-opened the dialog with a stale count and selection.
    renderControlled();
    mockedRemind.mockResolvedValue({ sent: 1 });

    await userEvent.click(screen.getByText("Buka detail"));
    await userEvent.click(screen.getByLabelText(/pilih andi prasetyo/i));
    await userEvent.click(screen.getByRole("button", { name: "Kirim Pengingat (1)" }));
    expect((await screen.findByRole("status")).textContent).toBe("1 pengingat terkirim");

    await userEvent.keyboard("{Escape}");
    await waitFor(() => {
      expect(screen.queryByRole("dialog")).toBeNull();
    });

    await userEvent.click(screen.getByText("Buka detail"));
    expect(
      (screen.getByRole("button", { name: "Kirim Pengingat (0)" }) as HTMLButtonElement).disabled,
    ).toBe(true);
    expect(screen.queryByRole("status")).toBeNull();
  });

  it("closing with the Tutup button resets confirmation for the next open", async () => {
    renderControlled();
    mockedRemind.mockResolvedValue({ sent: 1 });

    await userEvent.click(screen.getByText("Buka detail"));
    await userEvent.click(screen.getByLabelText(/pilih budi santoso/i));
    await userEvent.click(screen.getByRole("button", { name: "Kirim Pengingat (1)" }));
    expect((await screen.findByRole("status")).textContent).toBe("1 pengingat terkirim");

    await userEvent.click(screen.getByRole("button", { name: "Tutup" }));
    await userEvent.click(screen.getByText("Buka detail"));

    expect(
      (screen.getByRole("button", { name: "Kirim Pengingat (0)" }) as HTMLButtonElement).disabled,
    ).toBe(true);
    expect(screen.queryByRole("status")).toBeNull();
  });
});
