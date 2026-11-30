/**
 * Kartu kepatuhan per tim papan monitoring WFH (Task 8, plan
 * wfh-monitoring-dashboard): header nama tim + "N anggota" + tombol
 * "Unduh PDF" (gated `wfh.report.export_pdf`), progress bar 2 segmen
 * (Sudah lapor / Belum lapor, warna `--chart-*`), footer dua stat saja.
 * Kepatuhan = laporan tersubmit; absensi informasional sehingga segmen atau
 * label "Tidak absen" tidak pernah muncul di sini.
 */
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
}

function TeamComplianceCard({ team, date, canExportPdf }: TeamComplianceCardProps) {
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
        <div className="flex items-center justify-between text-sm">
          <span className="text-muted-foreground">{team.submitted} Sudah lapor</span>
          <span className="text-muted-foreground">{team.not_submitted} Belum lapor</span>
        </div>
      </CardContent>
    </Card>
  );
}

export { TeamComplianceCard };
