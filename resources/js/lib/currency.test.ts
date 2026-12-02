import { describe, expect, it } from "vitest";
import { formatRupiah } from "@/lib/currency";

describe("formatRupiah", () => {
  it("formats a decimal string with Indonesian separators", () => {
    expect(formatRupiah("15000000.00")).toBe("Rp 15.000.000,00");
  });

  it("formats a numeric value", () => {
    expect(formatRupiah(1000000)).toBe("Rp 1.000.000,00");
  });

  it("preserves cents from a numeric string", () => {
    expect(formatRupiah("1234567.5")).toBe("Rp 1.234.567,50");
  });

  it("returns an em dash for empty values", () => {
    expect(formatRupiah(null)).toBe("—");
    expect(formatRupiah("")).toBe("—");
  });

  it("returns an em dash for a non-finite value", () => {
    expect(formatRupiah("not-a-number")).toBe("—");
  });
});
