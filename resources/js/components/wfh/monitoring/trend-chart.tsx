/**
 * Kartu tren papan monitoring (Task 6, plan wfh-monitoring-dashboard):
 * bar chart 7 hari kerja terakhir (label singkatan hari id-ID) + baris
 * delta "vs 7 hari sebelumnya" yang hilang saat `delta === null`.
 * Pola chart mengikuti `pages/dashboard/sections/TrendChart.tsx` —
 * `ChartContainer` shadcn, warna via token tema `--chart-*`.
 */
import { Bar, BarChart, CartesianGrid, XAxis } from "recharts";
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/components/ui/card";
import {
  ChartContainer,
  ChartTooltip,
  ChartTooltipContent,
  type ChartConfig,
} from "@/components/ui/chart";

const chartConfig = {
  count: { label: "Laporan", color: "var(--chart-1)" },
} satisfies ChartConfig;

interface TrendChartProps {
  days: { date: string; count: number }[];
  delta: number | null;
}

/** `2026-11-23` → `Sen` (singkatan hari id-ID). */
function weekdayLabel(date: string): string {
  return new Intl.DateTimeFormat("id-ID", { weekday: "short" }).format(
    new Date(`${date}T00:00:00`),
  );
}

export function TrendChart({ days, delta }: TrendChartProps) {
  const data = days.map((day) => ({ ...day, label: weekdayLabel(day.date) }));

  return (
    <Card data-testid="trend-chart">
      <CardHeader>
        <CardTitle>Tren 7 Hari</CardTitle>
        {delta !== null && (
          <CardDescription data-testid="trend-delta">
            {delta > 0 ? "+" : ""}
            {/* Server sudah membulatkan 1 desimal; ini jaring pengaman untuk
                nilai legacy/luar kontrak agar tidak mencetak panjang. */}
            {Math.round(delta * 10) / 10}% vs 7 hari sebelumnya
          </CardDescription>
        )}
      </CardHeader>
      <CardContent>
        {data.length === 0 ? (
          // Fail-closed `wfh_allowed_days` kosong → jendela kerja kosong;
          // tanpa placeholder kartu tampak mati (ship review minor).
          <p className="text-sm text-muted-foreground">
            Tidak ada hari kerja pada rentang ini.
          </p>
        ) : (
          <ChartContainer config={chartConfig} className="h-48 w-full">
            <BarChart data={data}>
              <CartesianGrid vertical={false} />
              <XAxis dataKey="label" interval={0} tickLine={false} axisLine={false} />
              <ChartTooltip content={<ChartTooltipContent hideLabel />} />
              <Bar dataKey="count" fill="var(--color-count)" radius={4} />
            </BarChart>
          </ChartContainer>
        )}
      </CardContent>
    </Card>
  );
}
