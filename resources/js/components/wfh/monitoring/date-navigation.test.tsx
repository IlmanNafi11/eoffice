/**
 * Unit test kartu navigasi tanggal papan monitoring (Task 5,
 * plan wfh-monitoring-dashboard). Kontrak: ringkasan "N belum absen · M
 * belum lapor", prev/next ±1 hari, `DateInput` meneruskan perubahan,
 * tombol "Hari ini" kembali ke tanggal hari ini (lokal).
 */
import { describe, expect, it, vi } from "vitest";
import { render, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";

import { DateNavigation } from "@/components/wfh/monitoring/date-navigation";
import { formatLongDate } from "@/lib/utils";


/** Tanggal hari ini dalam zona waktu lokal, format yyyy-MM-dd. */
function todayLocal(): string {
  const d = new Date();
  const m = String(d.getMonth() + 1).padStart(2, "0");
  const day = String(d.getDate()).padStart(2, "0");
  return `${d.getFullYear()}-${m}-${day}`;
}

describe("DateNavigation", () => {
  it("renders summary counts", () => {
    render(
      <DateNavigation
        date="2026-11-29"
        notCheckedIn={5}
        notSubmitted={3}
        onChange={vi.fn()}
      />,
    );
    expect(screen.getByText("5 belum absen · 3 belum lapor")).toBeTruthy();
  });

  it("prev and next buttons step one day", async () => {
    const user = userEvent.setup();
    const onChange = vi.fn();
    render(
      <DateNavigation
        date="2026-11-02"
        notCheckedIn={0}
        notSubmitted={0}
        onChange={onChange}
      />,
    );

    await user.click(screen.getByRole("button", { name: /sebelumnya/i }));
    await waitFor(() => expect(onChange).toHaveBeenCalledWith("2026-11-01"));

    await user.click(screen.getByRole("button", { name: /berikutnya/i }));
    await waitFor(() => expect(onChange).toHaveBeenCalledWith("2026-11-03"));
  });

  it("Hari ini button returns today", async () => {
    const user = userEvent.setup();
    const onChange = vi.fn();
    render(
      <DateNavigation
        date="2026-11-01"
        notCheckedIn={0}
        notSubmitted={0}
        onChange={onChange}
      />,
    );

    await user.click(screen.getByRole("button", { name: "Hari ini" }));
    await waitFor(() => expect(onChange).toHaveBeenCalledWith(todayLocal()));
  });

  it("DateInput change propagates", async () => {
    const user = userEvent.setup();
    const onChange = vi.fn();
    render(
      <DateNavigation
        date="2026-08-12"
        notCheckedIn={0}
        notSubmitted={0}
        onChange={onChange}
      />,
    );

    // Calendar dibuka pada bulan value — defaultMonth ter-pin (pola
    // date-input.test.tsx).
    await user.click(screen.getByText("12 Agustus 2026"));
    const cell = document.body.querySelector<HTMLElement>(
      `[data-day="2026-08-15"]`,
    );
    const dayBtn = cell?.querySelector("button");
    if (!dayBtn) throw new Error("day button not found for 2026-08-15");
    await user.click(dayBtn);

    await waitFor(() => expect(onChange).toHaveBeenCalledWith("2026-08-15"));
  });
});

describe("date label", () => {
  it("renders the picker label as the long id-ID date", () => {
    render(
      <DateNavigation
        date="2026-11-01"
        notCheckedIn={0}
        notSubmitted={0}
        onChange={vi.fn()}
      />,
    );

    expect(screen.getByLabelText("Tanggal papan").textContent).toBe(
      formatLongDate("2026-11-01"),
    );
  });
});
