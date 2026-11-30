/**
 * Kartu "Perlu Perhatian" papan monitoring WFH (Task 7, plan
 * wfh-monitoring-dashboard): maksimal 5 baris dari daftar belum lapor
 * (avatar inisial, nama, tim atau "Tanpa Tim", tag "Belum lapor"), badge
 * header "{total} orang", dan tombol "Lihat detail" yang membuka dialog
 * pengingat (`attention-dialog`).
 */
import { Button } from "@/components/ui/button";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import type { MonitoringUser } from "@/api/types";

/** Inisial nama untuk avatar: huruf pertama tiap kata, maks 2 karakter. */
function initials(name: string): string {
  return name
    .split(" ")
    .slice(0, 2)
    .map((part) => part.charAt(0).toUpperCase())
    .join("");
}

interface AttentionCardProps {
  users: MonitoringUser[];
  total: number;
  onOpenDetail: () => void;
}

function AttentionCard({ users, total, onOpenDetail }: AttentionCardProps) {
  return (
    <Card>
      <CardHeader className="flex flex-row items-center justify-between">
        <CardTitle>Perlu Perhatian</CardTitle>
        <span
          data-testid="attention-badge"
          className="inline-flex items-center rounded-full bg-red-100 px-2.5 py-0.5 text-xs font-medium text-red-800 dark:bg-red-950 dark:text-red-300"
        >
          {total} orang
        </span>
      </CardHeader>
      <CardContent className="flex flex-col gap-2">
        <ul className="flex flex-col divide-y">
          {users.slice(0, 5).map((user) => (
            <li key={user.id} className="flex items-center gap-3 py-2">
              <span
                aria-hidden="true"
                className="flex size-8 shrink-0 items-center justify-center rounded-full bg-muted text-xs font-medium text-muted-foreground"
              >
                {initials(user.name)}
              </span>
              <span className="min-w-0 flex-1 truncate text-sm font-medium">
                {user.name}
              </span>
              <span className="truncate text-sm text-muted-foreground">
                {user.team?.name ?? "Tanpa Tim"}
              </span>
              <span className="inline-flex items-center rounded-full bg-red-100 px-2.5 py-0.5 text-xs font-medium text-red-800 dark:bg-red-950 dark:text-red-300">
                Belum lapor
              </span>
            </li>
          ))}
        </ul>
        <Button variant="outline" onClick={onOpenDetail}>
          Lihat detail
        </Button>
      </CardContent>
    </Card>
  );
}

export { AttentionCard };
