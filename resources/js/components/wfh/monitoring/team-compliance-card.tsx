/**
 * Kartu kepatuhan per tim papan monitoring WFH (Task 8, plan
 * wfh-monitoring-dashboard): header nama tim + "N anggota" + tombol
 * "Unduh PDF" (gated `wfh.report.export_pdf`), progress bar 2 segmen
 * (Sudah lapor / Belum lapor, warna `--chart-*`), lalu footer satu baris:
 * grup dua stat di kiri dan link "Lihat detail" ke halaman detail tim
 * untuk tanggal board (Task 5, plan wfh-monitoring-ux). Link detail hanya
 * untuk admin/kepala bidang/kepala tim (ship review #49 B5): backend
 * menegakkan 403 untuk aktor lain, jadi staf tidak boleh melihat link yang
 * selalu berujung 403.
 * Kepatuhan = laporan tersubmit; absensi informasional sehingga segmen atau
 * label "Tidak absen" tidak pernah muncul di sini.
 */
import { Link } from "react-router-dom";
import { ChevronRight } from "lucide-react";

import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import { PdfDownloadButton } from "@/components/wfh/pdf-download";
import { pdfErrorMessage } from "@/lib/pdf-error-message";
import { exportTeamWfhPdf } from "@/api/wfh-monitoring";
import type { MonitoringTeam } from "@/api/types";

/** Lebar segmen dalam persen; tim tanpa anggota jatuh ke 0%. */
function segmentWidth(count: number, memberCount: number): string {
  return memberCount === 0 ? "0%" : `${(count / memberCount) * 100}%`;
}

interface TeamComplianceCardProps {
  team: MonitoringTeam;
  date: string;
  canExportPdf: boolean;
  /** Hanya admin/kepala bidang/kepala tim punya cakupan detail tim di backend. */
  canViewDetail: boolean;
}

function TeamComplianceCard({ team, date, canExportPdf, canViewDetail }: TeamComplianceCardProps) {
  return (
    <Card data-testid={`team-compliance-${team.id}`}>
      <CardHeader className="flex flex-row items-start justify-between gap-2">
        <div className="min-w-0">
          <CardTitle className="truncate">{team.name}</CardTitle>
          <p className="text-xs text-muted-foreground">{team.member_count} anggota</p>
        </div>
        {canExportPdf ? (
          <PdfDownloadButton
            getBlob={() => exportTeamWfhPdf(team.id, { date })}
            filename={`rekap-wfh-tim-${team.id}-${date}.pdf`}
            getError={pdfErrorMessage}
          >
            Unduh PDF
          </PdfDownloadButton>
        ) : null}
      </CardHeader>
      <CardContent className="flex flex-col gap-3">
        <div className="flex h-2 w-full overflow-hidden rounded-full bg-muted">
          <div
            data-testid="team-submitted-segment"
            className="h-full"
            style={{
              width: segmentWidth(team.submitted, team.member_count),
              backgroundColor: "var(--chart-1)",
            }}
          />
          <div
            data-testid="team-not-submitted-segment"
            className="h-full"
            style={{
              width: segmentWidth(team.not_submitted, team.member_count),
              backgroundColor: "var(--chart-2)",
            }}
          />
        </div>
        <div className="flex items-center justify-between gap-2 text-sm">
          <div className="flex items-center gap-4">
            <span data-testid="team-stat-submitted" className="text-muted-foreground">
              <span
                data-testid="team-stat-submitted-count"
                className="font-semibold"
                style={{ color: "var(--chart-1)" }}
              >
                {team.submitted}
              </span>{" "}
              Sudah lapor
            </span>
            <span data-testid="team-stat-not-submitted" className="text-muted-foreground">
              <span
                data-testid="team-stat-not-submitted-count"
                className="font-semibold"
                style={{ color: "var(--chart-2)" }}
              >
                {team.not_submitted}
              </span>{" "}
              Belum lapor
            </span>
          </div>
          {canViewDetail ? (
            <Link
              data-testid={`team-detail-${team.id}`}
              to={`/monitoring/teams/${team.id}?date=${date}`}
              className="flex shrink-0 items-center gap-0.5 text-sm font-medium text-primary hover:underline"
            >
              Lihat detail
              <ChevronRight aria-hidden="true" className="size-4" />
            </Link>
          ) : null}
        </div>
      </CardContent>
    </Card>
  );
}

export { TeamComplianceCard };
