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
import { formatLocalYmd } from "@/lib/utils";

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
  /**
   * Tanggal papan tidak boleh melewati hari ini: server menolak `date`
   * reminder > hari ini (ship review #39), jadi papan pun tidak boleh
   * menawarkan tanggal yang pengingatnya pasti 422. `maxDate` dihitung per
   * render agar melewati tengah malam tetap benar.
   */
  const today = formatLocalYmd();
  const maxDate = parseISO(today);

  function step(days: number) {
    const next = addDays(parseISO(date), days);
    onChange(format(next > maxDate ? maxDate : next, "yyyy-MM-dd"));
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
          <DateInput
            value={date}
            onChange={onChange}
            maxDate={maxDate}
            aria-label="Tanggal papan"
          />
          <Button
            variant="outline"
            size="icon"
            aria-label="Hari berikutnya"
            disabled={date >= today}
            onClick={() => step(1)}
          >
            <ChevronRight />
          </Button>
          <Button
            variant="outline"
            // Dibaca ulang saat diklik: halaman yang terbuka melewati tengah
            // malam tetap melompat ke hari ini yang benar.
            onClick={() => onChange(formatLocalYmd())}
          >
            Hari ini
          </Button>
        </div>
      </CardContent>
    </Card>
  );
}

export { DateNavigation };
