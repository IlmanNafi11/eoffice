/**
 * TrendChart — grafik kepatuhan 14 hari kerja terakhir (modul dashboard, T7).
 *
 * Kontrak:
 * - Menerima `days: DashboardTrendDay[]` + `summary`; area `compliant` per
 *   tanggal (label sumbu `dd/MM`); ringkasan pembilang + penyebut agregat
 *   ("118 dari 140"), bukan persen telanjang.
 * - Area chart interaktif (permintaan pemilik): gradient fill dari token
 *   tema, `activeDot` + tooltip shadcn saat hover. Warna via `--chart-*`,
 *   bukan hardcode; gradient pakai `stopColor="currentColor"` agar ikut
 *   `color: var(--color-compliant)` dari ChartContainer.
 */
import { useId } from "react";
import { Area, AreaChart, CartesianGrid, XAxis, YAxis } from "recharts";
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
  const gradientId = useId();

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
          <AreaChart data={data} margin={{ left: -20, right: 8 }}>
            <defs>
              <linearGradient id={gradientId} x1="0" y1="0" x2="0" y2="1">
                <stop offset="5%" stopColor="currentColor" stopOpacity={0.35} />
                <stop offset="95%" stopColor="currentColor" stopOpacity={0.02} />
              </linearGradient>
            </defs>
            <CartesianGrid vertical={false} />
            <XAxis dataKey="label" tickLine={false} axisLine={false} tickMargin={8} />
            <YAxis tickLine={false} axisLine={false} domain={[0, "dataMax"]} allowDecimals={false} />
            <ChartTooltip
              cursor={{ stroke: "var(--border)" }}
              content={<ChartTooltipContent hideLabel indicator="line" />}
            />
            <Area
              dataKey="compliant"
              type="monotone"
              stroke="var(--color-compliant)"
              fill={`url(#${gradientId})`}
              strokeWidth={2}
              dot={false}
              activeDot={{ r: 4, strokeWidth: 2, stroke: "var(--background)" }}
            />
          </AreaChart>
        </ChartContainer>
      </CardContent>
    </Card>
  );
}
