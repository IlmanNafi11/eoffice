/**
 * Test Task 9 (plan Sort By Lintas Modul): komponen `SortableTh`.
 *
 * - Header nonaktif: `aria-sort="none"` dan chevron netral tetap terlihat
 *   sebagai penanda kolom ini bisa di-sort (belum pernah diklik pun).
 * - Header aktif: `aria-sort` mencerminkan arah dan chevron arah menggantikan
 *   chevron netral.
 * - Klik kolom lain → `onSort` kolom baru; klik kolom aktif → `onSort` kolom
 *   yang sama (parent yang men-toggle arah).
 * - Keyboard Enter/Space pada header memicu `onSort` (tombol di dalam `th`).
 */
import { describe, expect, it, vi } from "vitest";
import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";

import { SortableTh } from "@/components/ui/sortable-th";

describe("SortableTh", () => {
  it("kolom nonaktif: aria-sort none dan chevron netral tetap tampil", () => {
    render(
      <table>
        <thead>
          <tr>
            <SortableTh
              label="Tanggal"
              column="report_date"
              sort="status"
              direction="desc"
              onSort={() => {}}
            />
          </tr>
        </thead>
      </table>,
    );

    const th = screen.getByText("Tanggal").closest("th")!;
    expect(th.getAttribute("aria-sort")).toBe("none");
    expect(th.querySelector(".lucide-chevrons-up-down")).not.toBeNull();
    expect(th.querySelector(".lucide-chevron-up")).toBeNull();
    expect(th.querySelector(".lucide-chevron-down")).toBeNull();
  });

  it("kolom aktif ascending: aria-sort ascending dan chevron up", () => {
    render(
      <table>
        <thead>
          <tr>
            <SortableTh
              label="Tanggal"
              column="report_date"
              sort="report_date"
              direction="asc"
              onSort={() => {}}
            />
          </tr>
        </thead>
      </table>,
    );

    const th = screen.getByText("Tanggal").closest("th")!;
    expect(th.getAttribute("aria-sort")).toBe("ascending");
    expect(th.querySelector(".lucide-chevron-up")).not.toBeNull();
    expect(th.querySelector(".lucide-chevron-down")).toBeNull();
  });

  it("kolom aktif descending: aria-sort descending dan chevron down", () => {
    render(
      <table>
        <thead>
          <tr>
            <SortableTh
              label="Tanggal"
              column="report_date"
              sort="report_date"
              direction="desc"
              onSort={() => {}}
            />
          </tr>
        </thead>
      </table>,
    );

    const th = screen.getByText("Tanggal").closest("th")!;
    expect(th.getAttribute("aria-sort")).toBe("descending");
    expect(th.querySelector(".lucide-chevron-down")).not.toBeNull();
  });

  it("klik kolom lain memicu onSort dengan kolom baru", async () => {
    const onSort = vi.fn();
    const user = userEvent.setup();
    render(
      <table>
        <thead>
          <tr>
            <SortableTh
              label="Tanggal"
              column="report_date"
              sort="status"
              direction="desc"
              onSort={onSort}
            />
          </tr>
        </thead>
      </table>,
    );

    await user.click(screen.getByRole("button", { name: /tanggal/i }));

    expect(onSort).toHaveBeenCalledWith("report_date");
  });

  it("klik kolom aktif memicu onSort kolom yang sama (parent toggle)", async () => {
    const onSort = vi.fn();
    const user = userEvent.setup();
    render(
      <table>
        <thead>
          <tr>
            <SortableTh
              label="Tanggal"
              column="report_date"
              sort="report_date"
              direction="asc"
              onSort={onSort}
            />
          </tr>
        </thead>
      </table>,
    );

    await user.click(screen.getByRole("button", { name: /tanggal/i }));

    expect(onSort).toHaveBeenCalledWith("report_date");
  });

  it("keyboard Enter dan Space memicu onSort", async () => {
    const onSort = vi.fn();
    const user = userEvent.setup();
    render(
      <table>
        <thead>
          <tr>
            <SortableTh
              label="Tanggal"
              column="report_date"
              sort={undefined}
              direction={undefined}
              onSort={onSort}
            />
          </tr>
        </thead>
      </table>,
    );

    const button = screen.getByRole("button", { name: /tanggal/i });
    button.focus();
    await user.keyboard("{Enter}");
    await user.keyboard(" ");

    expect(onSort).toHaveBeenCalledTimes(2);
    expect(onSort).toHaveBeenCalledWith("report_date");
  });
});
