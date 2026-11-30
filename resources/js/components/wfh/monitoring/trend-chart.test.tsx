/**
 * Unit test kartu tren papan monitoring (Task 6, plan
 * wfh-monitoring-dashboard). Kontrak: header "Tren 7 Hari", 7 bar dari
 * 7 hari (label sumbu singkatan hari id-ID), delta "+25% vs 7 hari
 * sebelumnya" tampil, dan tidak ada teks delta saat `delta === null`.
 */
import { describe, expect, it, vi, afterEach } from "vitest";
import { render, screen, cleanup } from "@testing-library/react";

import { TrendChart } from "@/components/wfh/monitoring/trend-chart";

/** jsdom: 0×0 membuat recharts tidak merender; stub geometri agar bar
 * benar-benar muncul (pola dari test seksi chart dashboard). */
vi.spyOn(Element.prototype, "getBoundingClientRect").mockReturnValue({
  width: 800,
  height: 300,
  top: 0,
  left: 0,
  bottom: 300,
  right: 800,
  x: 0,
  y: 0,
  toJSON: () => ({}),
} as DOMRect);

afterEach(cleanup);

const days = ["2026-11-23", "2026-11-24", "2026-11-25", "2026-11-26", "2026-11-27", "2026-11-28", "2026-11-29"].map(
  (date) => ({ date, count: 10 }),
);

describe("TrendChart", () => {
  it("renders header and 7 bars from 7 days", () => {
    render(<TrendChart days={days} delta={25} />);

    expect(screen.getByText("Tren 7 Hari")).toBeTruthy();
    expect(document.querySelectorAll(".recharts-bar-rectangle").length).toBe(7);
  });

  it("labels the x axis with id-ID weekday abbreviations", () => {
    render(<TrendChart days={days} delta={25} />);

    // 2026-11-23 = Senin … 2026-11-29 = Minggu; recharts v3 juga menaruh
    // label di span pengukur tersembunyi, jadi batasi ke tspan sumbu-x.
    const ticks = [
      ...document.querySelectorAll(
        ".recharts-cartesian-axis-tick-value tspan",
      ),
    ].map((node) => node.textContent);
    expect(ticks).toEqual(["Sen", "Sel", "Rab", "Kam", "Jum", "Sab", "Min"]);
  });

  it("renders positive delta line", () => {
    render(<TrendChart days={days} delta={25} />);

    expect(screen.getByText("+25% vs 7 hari sebelumnya")).toBeTruthy();
  });

  it("renders negative delta line", () => {
    render(<TrendChart days={days} delta={-12} />);

    expect(screen.getByText("-12% vs 7 hari sebelumnya")).toBeTruthy();
  });

  it("omits the delta line when delta is null", () => {
    render(<TrendChart days={days} delta={null} />);

    expect(screen.queryByText(/vs 7 hari sebelumnya/)).toBeNull();
  });

  it("rounds a long float delta before display", () => {
    // Regression (ship review minor): the server now rounds, but a legacy or
    // unrounded value must not print 16.666666666666668 in the UI.
    render(<TrendChart days={days} delta={16.666666666666668} />);

    expect(screen.getByText("+16.7% vs 7 hari sebelumnya")).toBeTruthy();
  });

  it("renders an empty-state note when the workday window is empty", () => {
    // Fail-closed `wfh_allowed_days` yields trend=[]; the chart used to render
    // a blank card.
    render(<TrendChart days={[]} delta={null} />);

    expect(screen.getByText("Tidak ada hari kerja pada rentang ini.")).toBeTruthy();
    expect(document.querySelectorAll(".recharts-bar-rectangle").length).toBe(0);
  });
});
