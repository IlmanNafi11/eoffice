/**
 * Unit test dialog pengingat laporan WFH (Task 7,
 * plan wfh-monitoring-dashboard). Kontrak yang dijaga:
 * - semua user dirender sebagai baris tabel dengan checkbox per baris;
 * - select-all mencentang semua baris;
 * - tombol "Kirim Pengingat (N)" — disabled saat 0 terpilih;
 * - kirim sukses → dispatch `remindWfhUsers({user_ids, date})`,
 *   konfirmasi "N pengingat terkirim" TETAP tampil sampai dialog ditutup
 *   (B4: menutup otomatis membuang tanda terima), dialog tidak ditutup
 *   oleh pengiriman itu sendiri;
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
    team_id: 3,
    team: { id: 3, name: "Tim Aplikasi" },
  },
  {
    id: 2,
    name: "Citra Dewi",
    team_id: 3,
    team: { id: 3, name: "Tim Aplikasi" },
  },
  {
    id: 3,
    name: "Budi Santoso",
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

  it("a sent=0 answer (everyone already reminded) reads as a skip, not a count", async () => {
    // Ship review #39 (test-engineer Low): the server returns sent=0 when
    // the whole selection was already reminded for the date; "0 pengingat
    // terkirim" reads like a failure. Pin the dedicated message.
    renderDialog();
    mockedRemind.mockResolvedValue({ sent: 0 });

    await userEvent.click(screen.getByLabelText(/pilih andi prasetyo/i));
    await userEvent.click(screen.getByRole("button", { name: "Kirim Pengingat (1)" }));

    expect((await screen.findByRole("status")).textContent).toBe(
      "Tidak ada pengingat baru — semua penerima sudah diingatkan untuk tanggal ini.",
    );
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
    // Ship closeout R2: the previous version of this test clicked send once,
    // asserted the call count, and never exercised the in-flight guard.
    // Two rapid clicks while the first request is still pending must leave
    // exactly one dispatch.
    renderControlled();
    const { promise, resolve } = Promise.withResolvers<{ sent: number }>();
    mockedRemind.mockImplementation(() => promise);

    await userEvent.click(screen.getByText("Buka detail"));
    await userEvent.click(screen.getByLabelText(/pilih andi prasetyo/i));
    await userEvent.click(screen.getByRole("button", { name: "Kirim Pengingat (1)" }));
    expect(mockedRemind).toHaveBeenCalledTimes(1);

    // Second click while in flight: the disabled button makes this a no-op.
    await userEvent.click(screen.getByRole("button", { name: "Kirim Pengingat (1)" }));
    expect(mockedRemind).toHaveBeenCalledTimes(1);

    resolve({ sent: 1 });
    expect((await screen.findByRole("status")).textContent).toBe("1 pengingat terkirim");
    expect(mockedRemind).toHaveBeenCalledTimes(1);
  });

  it("reopening after close never shows a stale confirmation from an in-flight send", async () => {
    // Ship closeout R1: closing mid-flight used to reset `sending`, and the
    // pending promise then wrote `sentCount` onto the closed dialog — the
    // next open showed a stale "N pengingat terkirim" and a re-enabled send
    // button, bypassing the anti-double-submit guard entirely.
    renderControlled();
    const { promise, resolve } = Promise.withResolvers<{ sent: number }>();
    mockedRemind.mockImplementation(() => promise);

    await userEvent.click(screen.getByText("Buka detail"));
    await userEvent.click(screen.getByLabelText(/pilih andi prasetyo/i));
    await userEvent.click(screen.getByRole("button", { name: "Kirim Pengingat (1)" }));
    expect(mockedRemind).toHaveBeenCalledTimes(1);

    // Close while the request is still in flight, then reopen.
    await userEvent.click(screen.getByRole("button", { name: "Tutup" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    resolve({ sent: 1 });

    // Give the stale promise a chance to (wrongly) write state.
    await Promise.resolve();
    await userEvent.click(screen.getByText("Buka detail"));

    expect(screen.queryByRole("status")).toBeNull();
    const send = screen.getByRole("button", { name: "Kirim Pengingat (0)" }) as HTMLButtonElement;
    expect(send.disabled).toBe(true);
  });

  it("a successful send is terminal until the dialog closes", async () => {
    // Ship closeout R2: after success `selected` is cleared but row checkboxes
    // stay interactive; re-selecting rows used to re-enable the button whose
    // label still claimed "Terkirim", allowing a second batch without closing.
    renderControlled();
    mockedRemind.mockResolvedValue({ sent: 1 });

    await userEvent.click(screen.getByText("Buka detail"));
    await userEvent.click(screen.getByLabelText(/pilih andi prasetyo/i));
    await userEvent.click(screen.getByRole("button", { name: "Kirim Pengingat (1)" }));
    expect((await screen.findByRole("status")).textContent).toBe("1 pengingat terkirim");

    // Re-select rows: the button must stay disabled and never dispatch again.
    await userEvent.click(screen.getByLabelText(/pilih citra dewi/i));
    const send = screen.getByRole("button", { name: "Terkirim — tutup untuk melanjutkan" }) as HTMLButtonElement;
    expect(send.disabled).toBe(true);
    expect(mockedRemind).toHaveBeenCalledTimes(1);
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

  it("closing via overlay click resets confirmation for the next open", async () => {
    renderControlled();
    mockedRemind.mockResolvedValue({ sent: 1 });

    await userEvent.click(screen.getByText("Buka detail"));
    await userEvent.click(screen.getByLabelText(/pilih budi santoso/i));
    await userEvent.click(screen.getByRole("button", { name: "Kirim Pengingat (1)" }));
    expect((await screen.findByRole("status")).textContent).toBe("1 pengingat terkirim");

    // Overlay click is the remaining Radix close path (after Esc and the
    // Tutup button): it routes through the same onOpenChange handler.
    const overlay = document.querySelector("[data-slot='dialog-overlay']");
    expect(overlay).not.toBeNull();
    await userEvent.click(overlay as Element);
    await userEvent.click(screen.getByText("Buka detail"));

    expect(
      (screen.getByRole("button", { name: "Kirim Pengingat (0)" }) as HTMLButtonElement).disabled,
    ).toBe(true);
    expect(screen.queryByRole("status")).toBeNull();
  });

  it("renders an empty selection table without crashing", async () => {
    // Ship review #33 T5: the dialog was never opened with users=[].
    const store = makeStore();
    render(
      <Provider store={store}>
        <AttentionDialog open onOpenChange={vi.fn()} users={[]} date="2026-11-28" />
      </Provider>,
    );

    expect(screen.getByRole("dialog")).toBeTruthy();
    // Only the header select-all survives; no user rows are rendered.
    expect(screen.queryAllByText("Belum lapor")).toHaveLength(0);
    expect(screen.getAllByRole("checkbox")).toHaveLength(1);
    expect(
      (screen.getByRole("button", { name: "Kirim Pengingat (0)" }) as HTMLButtonElement).disabled,
    ).toBe(true);
  });

  it("select-all dan toggle per baris berhenti di batas 100 penerima", async () => {
    // Ship review #39 (code Medium): the server rejects user_ids > 100 with
    // 422, so an uncapped "select all" on a large team could only ever fail
    // with an unfixable "reload" message. Pin both the bulk and the
    // per-row path against the cap, and the over-cap hint.
    const many: MonitoringUser[] = Array.from({ length: 105 }, (_, index) => ({
      id: 1000 + index,
      name: `Pengguna ${index + 1}`,
      team_id: 3,
      team: { id: 3, name: "Tim Besar" },
    }));
    const store = makeStore();
    render(
      <Provider store={store}>
        <AttentionDialog open onOpenChange={vi.fn()} users={many} date="2026-11-28" />
      </Provider>,
    );

    expect(screen.getByText(/Maksimal 100 penerima per pengiriman/)).toBeTruthy();

    await userEvent.click(screen.getByLabelText(/pilih semua/i));
    expect(screen.getByRole("button", { name: "Kirim Pengingat (100)" })).toBeTruthy();

    // A further per-row check cannot push past the cap.
    await userEvent.click(screen.getByLabelText("Pilih Pengguna 105"));
    expect(screen.getByRole("button", { name: "Kirim Pengingat (100)" })).toBeTruthy();
    expect(screen.getByLabelText("Pilih Pengguna 105").getAttribute("data-state")).toBe("unchecked");
  });

  it("an error resolving after close never leaks into the next session", async () => {
    // Ship review #33 T6: the session token discards stale successes, but
    // only the success path was covered — a rejected promise resolving after
    // close must not paint the next session's error region either.
    renderControlled();
    const { promise, reject } = Promise.withResolvers<never>();
    mockedRemind.mockImplementation(() => promise);

    await userEvent.click(screen.getByText("Buka detail"));
    await userEvent.click(screen.getByLabelText(/pilih andi prasetyo/i));
    await userEvent.click(screen.getByRole("button", { name: "Kirim Pengingat (1)" }));
    expect(mockedRemind).toHaveBeenCalledTimes(1);

    await userEvent.click(screen.getByRole("button", { name: "Tutup" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    reject(new ApiError("http", "kirim gagal", { status: 500 }));

    await Promise.resolve();
    await userEvent.click(screen.getByText("Buka detail"));

    expect(screen.queryByRole("alert")).toBeNull();
    const send = screen.getByRole("button", { name: "Kirim Pengingat (0)" }) as HTMLButtonElement;
    expect(send.disabled).toBe(true);
  });
});
