/**
 * Shared sort-direction toggle for sortable table headers (SPEC sort-by):
 * clicking a new column starts at `asc`, clicking the active column flips
 * the direction. Single source so the seven pages cannot drift.
 */
export function nextSortDirection(
  currentSort: string | null | undefined,
  currentDirection: "asc" | "desc" | null | undefined,
  column: string,
): "asc" | "desc" {
  return currentSort === column && currentDirection === "asc" ? "desc" : "asc";
}
