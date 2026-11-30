/**
 * Kartu navigasi tanggal papan monitoring (Task 5, plan
 * wfh-monitoring-dashboard): ringkasan "N belum absen · M belum lapor",
 * tombol prev/next ±1 hari, `DateInput` kalender, dan tombol "Hari ini".
 */
import { addDays, format, parseISO } from "date-fns";
import { ChevronLeft, ChevronRight } from "lucide-react";

import { Button } from "@/components/ui/button";
import { Card, CardContent } from "@/components/ui/card";
import { DateInput } from "@/components/ui/date-input";

function todayLocal(): string {
  const d = new Date();
  const m = String(d.getMonth() + 1).padStart(2, "0");
  const day = String(d.getDate()).padStart(2, "0");
  return `${d.getFullYear()}-${m}-${day}`;
}

/** "Hari ini" bila `date` = hari ini (lokal), selain itu format panjang id-ID. */
function dateLabel(date: string): string {
  if (date === todayLocal()) return "Hari ini";
  return new Intl.DateTimeFormat("id-ID", { dateStyle: "long" }).format(
    parseISO(date),
  );
}

interface DateNavigationProps {
  date: string;
  notCheckedIn: number;
  notSubmitted: number;
  onChange: (date: string) => void;
}

function DateNavigation({
  date,
  notCheckedIn,
  notSubmitted,
  onChange,
}: DateNavigationProps) {
  function step(days: number) {
    onChange(format(addDays(parseISO(date), days), "yyyy-MM-dd"));
  }

  return (
    <Card>
      <CardContent className="flex flex-wrap items-center justify-between gap-3">
        <p className="text-sm text-muted-foreground">
          {notCheckedIn} belum absen · {notSubmitted} belum lapor
        </p>
        <div className="flex items-center gap-2">
          <Button
            variant="outline"
            size="icon"
            aria-label="Hari sebelumnya"
            onClick={() => step(-1)}
          >
            <ChevronLeft />
          </Button>
          <DateInput value={date} onChange={onChange} aria-label="Tanggal papan" />
          <Button
            variant="outline"
            size="icon"
            aria-label="Hari berikutnya"
            onClick={() => step(1)}
          >
            <ChevronRight />
          </Button>
          <Button variant="outline" onClick={() => onChange(todayLocal())}>
            Hari ini
          </Button>
        </div>
      </CardContent>
    </Card>
  );
}

export { DateNavigation, dateLabel };
