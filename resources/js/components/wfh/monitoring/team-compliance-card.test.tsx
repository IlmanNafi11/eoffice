/**
 * Unit test kartu kepatuhan tim papan monitoring WFH (Task 8, plan
 * wfh-monitoring-dashboard; footer link: Task 5, plan wfh-monitoring-ux).
 * Kontrak yang dijaga:
 * - header: nama tim + "N anggota";
 * - progress bar 2 segmen (Sudah lapor / Belum lapor), lebar proporsional
 *   terhadap `member_count`, tanpa segmen "Tidak absen" di mana pun;
 * - footer: grup "N Sudah lapor" + "N Belum lapor" (angka berwarna bar) dan
 *   link "Lihat detail" ke `/monitoring/teams/{id}?date={date}`;
 * - tombol "Unduh PDF" hanya saat `canExportPdf`, memanggil
 *   `exportTeamWfhPdf(team.id, { date })` dan menyimpan blob ke
 *   `rekap-wfh-tim-{id}-{date}.pdf`.
 */
import { afterEach, describe, expect, it, vi } from "vitest";
import { cleanup, render, screen, waitFor } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { userEvent } from "@/test/portal";

import type { MonitoringTeam } from "@/api/types";
import { TeamComplianceCard } from "@/components/wfh/monitoring/team-compliance-card";
import { exportTeamWfhPdf } from "@/api/wfh-monitoring";

vi.mock("@/api/wfh-monitoring", () => ({
  exportTeamWfhPdf: vi.fn(),
}));

const originalCreateObjectURL = URL.createObjectURL;
const originalRevokeObjectURL = URL.revokeObjectURL;

afterEach(() => {
  cleanup();
  URL.createObjectURL = originalCreateObjectURL;
  URL.revokeObjectURL = originalRevokeObjectURL;
  vi.clearAllMocks();
});

function team(overrides: Partial<MonitoringTeam> = {}): MonitoringTeam {
  return { id: 3, name: "Tim Aplikasi", member_count: 9, submitted: 7, not_submitted: 2, ...overrides };
}

function renderCard(
  teamValue: MonitoringTeam,
  date = "2026-11-30",
  canExportPdf = false,
  canViewDetail = false,
) {
  render(
    <MemoryRouter>
      <TeamComplianceCard
        team={teamValue}
        date={date}
        canExportPdf={canExportPdf}
        canViewDetail={canViewDetail}
      />
    </MemoryRouter>,
  );
}

describe("TeamComplianceCard", () => {
  it("renders member count and the two stats only", () => {
    renderCard(team());

    expect(screen.getByText("Tim Aplikasi")).toBeTruthy();
    expect(screen.getByText("9 anggota")).toBeTruthy();
    expect(screen.getByTestId("team-stat-submitted").textContent).toBe("7 Sudah lapor");
    expect(screen.getByTestId("team-stat-not-submitted").textContent).toBe("2 Belum lapor");
    // Kepatuhan = laporan tersubmit; absensi informasional, tidak ada labelnya.
    expect(screen.queryByText("Tidak absen")).toBeNull();
  });

  it("colors the stat numbers like their bar segments", () => {
    renderCard(team());

    expect(screen.getByTestId("team-stat-submitted-count").style.color).toBe("var(--chart-1)");
    expect(screen.getByTestId("team-stat-not-submitted-count").style.color).toBe("var(--chart-2)");
  });

  it("links the footer detail affordance to the team page for the board date", () => {
    renderCard(team(), "2026-12-01", false, true);

    const link = screen.getByTestId("team-detail-3");
    expect(link.getAttribute("href")).toBe("/monitoring/teams/3?date=2026-12-01");
    expect(link.textContent).toBe("Lihat detail");
    expect(link.tagName).toBe("A");
  });

  it("hides the detail link for users outside admin/kepala bidang/tim", () => {
    // Ship review #49 B5: hanya admin/kepala bidang/kepala tim yang punya
    // cakupan detail tim (backend menegakkan 403 untuk staf); staf tidak
    // boleh melihat link yang selalu berujung 403.
    renderCard(team());

    expect(screen.queryByTestId("team-detail-3")).toBeNull();
    expect(screen.queryByText("Lihat detail")).toBeNull();
  });

  it("progress bar segment widths follow proportions", () => {
    renderCard(team());

    // 7 dari 9 anggota = 77.77…%.
    expect(parseFloat(screen.getByTestId("team-submitted-segment").style.width)).toBeCloseTo(77.78, 1);
    expect(parseFloat(screen.getByTestId("team-not-submitted-segment").style.width)).toBeCloseTo(22.22, 1);
  });

  it("hides the PDF button without permission", () => {
    renderCard(team());

    expect(screen.queryByText("Unduh PDF")).toBeNull();
  });

  it("downloads the team PDF with the team id and date", async () => {
    vi.mocked(exportTeamWfhPdf).mockResolvedValue(new Blob(["pdf"]));
    URL.createObjectURL = vi.fn(() => "blob:rekap");
    URL.revokeObjectURL = vi.fn();

    renderCard(team(), "2026-11-30", true);

    await userEvent.click(screen.getByText("Unduh PDF"));

    await waitFor(() => {
      expect(exportTeamWfhPdf).toHaveBeenCalledWith(3, { date: "2026-11-30" });
    });
    expect(URL.createObjectURL).toHaveBeenCalledWith(new Blob(["pdf"]));
    expect(URL.revokeObjectURL).toHaveBeenCalledWith("blob:rekap");
  });

  it("renders 0% segments and full-width bar when the team has no members", () => {
    // Ship review #39 (test-engineer Low): `member_count === 0` is the
    // divide-by-zero guard with no test; also pin the contract that the two
    // segments always add up to the member count.
    renderCard(team({ member_count: 0, submitted: 0, not_submitted: 0 }));

    expect(screen.getByText("0 anggota")).toBeTruthy();
    expect(screen.getByTestId("team-submitted-segment").style.width).toBe("0%");
    expect(screen.getByTestId("team-not-submitted-segment").style.width).toBe("0%");
  });

  it("keeps the segments proportional when submitted + not_submitted equals member_count", () => {
    // Ship review #39 (test-engineer Low): the api/types.ts contract
    // `submitted + not_submitted === member_count` had no rendered proof —
    // a mismatch would break the two-segment bar silently.
    renderCard(team({ member_count: 12, submitted: 5, not_submitted: 7 }));

    expect(screen.getByText("12 anggota")).toBeTruthy();
    expect(screen.getByTestId("team-stat-submitted").textContent).toBe("5 Sudah lapor");
    expect(screen.getByTestId("team-stat-not-submitted").textContent).toBe("7 Belum lapor");
    // 5 + 7 = 12 → the two segments fill the bar exactly.
    expect(
      parseFloat(screen.getByTestId("team-submitted-segment").style.width) +
        parseFloat(screen.getByTestId("team-not-submitted-segment").style.width),
    ).toBeCloseTo(100, 5);
  });
});
