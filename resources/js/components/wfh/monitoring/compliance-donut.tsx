/**
 * Kartu donut kepatuhan papan monitoring (Task 6, plan
 * wfh-monitoring-dashboard): donut dua segmen (Patuh vs Tidak Patuh)
 * dengan persen kepatuhan di tengah (label absolut di atas container)
 * dan legend dua entri. Warna via token tema `--chart-*`.
 */
import { Cell, Pie, PieChart } from "recharts";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import { ChartContainer, type ChartConfig } from "@/components/ui/chart";

const chartConfig = {
  compliant: { label: "Patuh", color: "var(--chart-1)" },
  non_compliant: { label: "Tidak Patuh", color: "var(--chart-2)" },
} satisfies ChartConfig;

interface ComplianceDonutProps {
  compliant: number;
  nonCompliant: number;
}

export function ComplianceDonut({ compliant, nonCompliant }: ComplianceDonutProps) {
  const total = compliant + nonCompliant;
  const percent = total === 0 ? 0 : Math.round((compliant / total) * 100);
  const data = [
    { name: "Patuh", value: compliant, key: "compliant" },
    { name: "Tidak Patuh", value: nonCompliant, key: "non_compliant" },
  ];

  return (
    <Card data-testid="compliance-donut">
      <CardHeader>
        <CardTitle>Patuh vs Tidak Patuh</CardTitle>
      </CardHeader>
      <CardContent>
        <div className="relative">
          <ChartContainer config={chartConfig} className="mx-auto aspect-square max-w-48">
            <PieChart>
              <Pie
                data={data}
                dataKey="value"
                nameKey="key"
                innerRadius="60%"
                outerRadius="100%"
                strokeWidth={0}
                isAnimationActive={false}
              >
                {data.map((entry) => (
                  <Cell key={entry.key} fill={`var(--color-${entry.key})`} />
                ))}
              </Pie>
            </PieChart>
          </ChartContainer>
          <div className="pointer-events-none absolute inset-0 flex items-center justify-center">
            <span className="text-2xl font-semibold" data-testid="donut-percent">
              {percent}%
            </span>
          </div>
        </div>
        <div className="mt-2 flex items-center justify-center gap-4 text-sm text-muted-foreground">
          {data.map((entry) => (
            <span key={entry.key} className="flex items-center gap-1.5">
              <span
                aria-hidden
                className="size-2.5 rounded-full"
                style={{ backgroundColor: `var(--color-${entry.key})` }}
              />
              {entry.name}
            </span>
          ))}
        </div>
      </CardContent>
    </Card>
  );
}
