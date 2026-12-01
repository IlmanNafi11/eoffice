/**
 * Unit test kartu donut kepatuhan papan monitoring (Task 6, plan
 * wfh-monitoring-dashboard). Kontrak: persen kepatuhan ter-render di
 * tengah, legend "Patuh" dan "Tidak Patuh" hadir, dua segmen donut dari
 * `compliant` + `nonCompliant`.
 */
import { describe, expect, it, vi, afterEach } from "vitest";
import { render, screen, cleanup } from "@testing-library/react";

import { ComplianceDonut } from "@/components/wfh/monitoring/compliance-donut";

/** jsdom: 0×0 membuat recharts tidak merender (pola dari test seksi
 * chart dashboard). */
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

describe("ComplianceDonut", () => {
  it("renders the compliant percentage and both legend entries", () => {
    render(<ComplianceDonut compliant={27} nonCompliant={8} />);

    expect(screen.getByText("77%")).toBeTruthy();
    expect(screen.getByText("Patuh")).toBeTruthy();
    expect(screen.getByText("Tidak Patuh")).toBeTruthy();
  });

  it("renders two donut sectors from the two values", () => {
    render(<ComplianceDonut compliant={27} nonCompliant={8} />);

    expect(document.querySelectorAll(".recharts-pie-sector").length).toBe(2);
  });

  it("renders 0% when nobody is compliant", () => {
    render(<ComplianceDonut compliant={0} nonCompliant={5} />);

    expect(screen.getByText("0%")).toBeTruthy();
  });

  it("renders 0% when the team has no members (0 + 0)", () => {
    // Ship review #39 (test-engineer Low): the `total === 0 ? 0` guard had
    // no test, so a divide-by-zero NaN could ship unnoticed.
    render(<ComplianceDonut compliant={0} nonCompliant={0} />);

    expect(screen.getByText("0%")).toBeTruthy();
    expect(screen.queryByText("NaN%")).toBeNull();
  });
});
