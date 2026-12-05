/**
 * TrendChart — grafik kepatuhan 14 hari kerja terakhir (modul dashboard, T7).
 *
 * Kontrak:
 * - Menerima `days: DashboardTrendDay[]` + `summary`; garis `compliant` per
 *   tanggal (label sumbu `dd/MM`); ringkasan pembilang + penyebut agregat
 *   ("118 dari 140"), bukan persen telanjang.
 * - Line chart (permintaan pemilik: garis, bukan bar) memakai `ChartContainer`
   shadcn; warna via token tema (`--chart-*`), bukan hardcode.
 */
import { CartesianGrid, Line, LineChart, XAxis, YAxis } from "recharts";
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/components/ui/card";
import {
  ChartContainer,
  ChartTooltip,
  ChartTooltipContent,
  type ChartConfig,
} from "@/components/ui/chart";
import type { DashboardTrend } from "@/api/types";

const chartConfig = {
  compliant: { label: "Patuh", color: "var(--primary)" },
} satisfies ChartConfig;

/** `2026-11-03` → `03/11` (label sumbu-x ringkas). */
function labelOf(date: string): string {
  const [, month, day] = date.split("-");
  return `${day}/${month}`;
}

export function TrendChart({ trend }: { trend: DashboardTrend | undefined }) {
  if (!trend) return null;

  const data = trend.days.map((day) => ({ ...day, label: labelOf(day.date) }));

  return (
    <Card data-testid="trend-chart">
      <CardHeader>
        <CardTitle>Tren Kepatuhan</CardTitle>
        <CardDescription data-testid="trend-summary">
          {trend.summary.compliant} dari {trend.summary.total} hari kerja terpenuhi
        </CardDescription>
      </CardHeader>
      <CardContent>
        <ChartContainer config={chartConfig} className="h-48 w-full">
          <LineChart data={data} margin={{ left: -20, right: 8 }}>
            <CartesianGrid vertical={false} />
            <XAxis dataKey="label" tickLine={false} axisLine={false} tickMargin={8} />
            <YAxis tickLine={false} axisLine={false} domain={[0, "dataMax"]} allowDecimals={false} />
            <ChartTooltip content={<ChartTooltipContent hideLabel />} />
            <Line
              dataKey="compliant"
              type="monotone"
              stroke="var(--color-compliant)"
              strokeWidth={2}
              dot={false}
            />
          </LineChart>
        </ChartContainer>
      </CardContent>
    </Card>
  );
}
