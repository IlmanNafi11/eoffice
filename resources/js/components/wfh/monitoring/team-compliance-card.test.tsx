/**
 * Unit test kartu kepatuhan tim papan monitoring WFH (Task 8, plan
 * wfh-monitoring-dashboard). Kontrak yang dijaga:
 * - header: nama tim + "N anggota";
 * - progress bar 2 segmen (Sudah lapor / Belum lapor), lebar proporsional
 *   terhadap `member_count`, tanpa segmen "Tidak absen" di mana pun;
 * - footer hanya dua stat: "N Sudah lapor" dan "N Belum lapor";
 * - tombol "Unduh PDF" hanya saat `canExportPdf`, memanggil
 *   `exportTeamWfhPdf(team.id, { date })` dan menyimpan blob ke
 *   `rekap-wfh-tim-{id}-{date}.pdf`.
 */
import { afterEach, describe, expect, it, vi } from "vitest";
import { cleanup, render, screen, waitFor } from "@testing-library/react";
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

describe("TeamComplianceCard", () => {
  it("renders member count and the two stats only", () => {
    render(<TeamComplianceCard team={team()} date="2026-11-30" canExportPdf={false} />);

    expect(screen.getByText("Tim Aplikasi")).toBeTruthy();
    expect(screen.getByText("9 anggota")).toBeTruthy();
    expect(screen.getByText("7 Sudah lapor")).toBeTruthy();
    expect(screen.getByText("2 Belum lapor")).toBeTruthy();
    // Kepatuhan = laporan tersubmit; absensi informasional, tidak ada labelnya.
    expect(screen.queryByText("Tidak absen")).toBeNull();
  });

  it("progress bar segment widths follow proportions", () => {
    render(<TeamComplianceCard team={team()} date="2026-11-30" canExportPdf={false} />);

    // 7 dari 9 anggota = 77.77…%.
    expect(parseFloat(screen.getByTestId("team-submitted-segment").style.width)).toBeCloseTo(77.78, 1);
    expect(parseFloat(screen.getByTestId("team-not-submitted-segment").style.width)).toBeCloseTo(22.22, 1);
  });

  it("hides the PDF button without permission", () => {
    render(<TeamComplianceCard team={team()} date="2026-11-30" canExportPdf={false} />);

    expect(screen.queryByText("Unduh PDF")).toBeNull();
  });

  it("downloads the team PDF with the team id and date", async () => {
    vi.mocked(exportTeamWfhPdf).mockResolvedValue(new Blob(["pdf"]));
    URL.createObjectURL = vi.fn(() => "blob:rekap");
    URL.revokeObjectURL = vi.fn();

    render(<TeamComplianceCard team={team()} date="2026-11-30" canExportPdf={true} />);

    await userEvent.click(screen.getByText("Unduh PDF"));

    await waitFor(() => {
      expect(exportTeamWfhPdf).toHaveBeenCalledWith(3, { date: "2026-11-30" });
    });
    expect(URL.createObjectURL).toHaveBeenCalledWith(new Blob(["pdf"]));
    expect(URL.revokeObjectURL).toHaveBeenCalledWith("blob:rekap");
  });
});
