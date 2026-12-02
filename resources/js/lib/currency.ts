const IndonesianRupiah = new Intl.NumberFormat("id-ID", {
  style: "currency",
  currency: "IDR",
  minimumFractionDigits: 2,
  maximumFractionDigits: 2,
});

/**
 * Format a stored financial amount for display.
 *
 * `cost_amount` is a decimal string from the API; inputs accept numbers too so
 * callers can share one presentation rule. Empty and invalid values render as
 * an em dash instead of `NaN`/`Rp 0,00`, which would misrepresent the data.
 */
export function formatRupiah(value: string | number | null | undefined): string {
  if (value === null || value === undefined || value === "") {
    return "—";
  }

  const amount = typeof value === "number" ? value : Number(value);
  if (!Number.isFinite(amount)) {
    return "—";
  }

  return IndonesianRupiah.format(amount).replace(/\u00a0/g, " ");
}
