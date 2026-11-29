/**
 * Header tabel yang bisa diurutkan (Task 9, plan Sort By Lintas Modul).
 *
 * `<th>` dengan `aria-sort` + tombol label ber-chevron `lucide-react`;
 * chevron netral (`ChevronsUpDown`) selalu tampil pada kolom nonaktif supaya
 * affordance sort terlihat tanpa perlu klik dulu.
 * Klik kolom lain → `onSort(column)` (parent memilih `asc`); klik kolom
 * aktif → `onSort(column)` yang sama (parent yang men-toggle arah).
 * Tombol di dalam `th` memberi aktivasi keyboard Enter/Space secara native.
 */
import { ChevronDown, ChevronsUpDown, ChevronUp } from "lucide-react";

interface SortableThProps<Column extends string = string> {
  /** Teks label kolom. */
  label: string;
  /** Nama kolom sort yang dikirim ke API. */
  column: Column;
  /** Kolom sort aktif saat ini (undefined = belum diurutkan). */
  sort?: Column;
  /** Arah sort kolom aktif saat ini. */
  direction?: "asc" | "desc";
  /** Dipanggil dengan `column` saat header diaktifkan. */
  onSort: (column: Column) => void;
  className?: string;
}

const ARIA_SORT: Record<"asc" | "desc", "ascending" | "descending"> = {
  asc: "ascending",
  desc: "descending",
};

export function SortableTh<Column extends string = string>({
  label,
  column,
  sort,
  direction,
  onSort,
  className,
}: SortableThProps<Column>) {
  const active = sort === column;
  const ariaSort = active && direction ? ARIA_SORT[direction] : "none";

  return (
    <th aria-sort={ariaSort} className={className}>
      <button
        type="button"
        onClick={() => onSort(column)}
        className="flex items-center gap-1"
      >
        {label}
        {active ? (
          direction === "asc" ? (
            <ChevronUp className="size-4" aria-hidden="true" />
          ) : (
            <ChevronDown className="size-4" aria-hidden="true" />
          )
        ) : (
          <ChevronsUpDown className="size-4 opacity-50" aria-hidden="true" />
        )}
      </button>
    </th>
  );
}
