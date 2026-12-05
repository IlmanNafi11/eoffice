/**
 * Unit test util tanggal/nama bersama (ship review #35, test-engineer Gap-4):
 * `formatLongDate` harus tidak pernah menghasilkan "Invalid Date" di UI —
 * tanggal kosong atau tak-valid dikembalikan apa adanya — dan `initials`
 * hanya memakai maksimal dua kata pertama.
 */
import { describe, it, expect } from "vitest";
import { formatLocalYmd, formatLongDate, initials, resolveUrlDate } from "@/lib/utils";

describe("resolveUrlDate", () => {
  it("memakai tanggal format valid dan kalender nyata apa adanya", () => {
    expect(resolveUrlDate("2026-12-01")).toBe("2026-12-01");
    expect(resolveUrlDate("2024-02-29")).toBe("2024-02-29"); // tahun kabisat
  });

  it("menolak tanggal kalender mustahil yang lolos regex format", () => {
    // Ship review #49 B6 — `2026-02-30` berformat benar tapi tidak pernah ada.
    expect(resolveUrlDate("2026-02-30", "fallback")).toBe("fallback");
    expect(resolveUrlDate("2026-13-01", "fallback")).toBe("fallback");
    expect(resolveUrlDate("2025-02-29", "fallback")).toBe("fallback");
  });

  it("menolak format lain dan nilai kosong", () => {
    expect(resolveUrlDate(null, "fallback")).toBe("fallback");
    expect(resolveUrlDate("2026-2-3", "fallback")).toBe("fallback");
    expect(resolveUrlDate("bukan-tanggal", "fallback")).toBe("fallback");
  });

  it("menolak tahun di luar rentang 1000–9999 (string 4 digit tanpa makna tanggal)", () => {
    // `0000-01-01` round-trips konsisten di JS, tapi bukan tanggal WFH yang
    // sah; papan memakai rentang tahun nyata.
    expect(resolveUrlDate("0000-01-01", "fallback")).toBe("fallback");
    expect(resolveUrlDate("0100-01-01", "fallback")).toBe("fallback");
    expect(resolveUrlDate("0999-12-31", "fallback")).toBe("fallback");
    expect(resolveUrlDate("1000-01-01")).toBe("1000-01-01");
  });

  it("default fallback adalah tanggal hari ini (lokal)", () => {
    expect(resolveUrlDate("2026-02-30")).toBe(formatLocalYmd());
  });
});

describe("formatLongDate", () => {
  it("memformat yyyy-MM-dd menjadi tanggal panjang id-ID", () => {
    expect(formatLongDate("2026-11-28")).toBe("28 November 2026");
  });

  it("mengembalikan string kosong apa adanya (papan belum termuat)", () => {
    expect(formatLongDate("")).toBe("");
  });

  it("mengembalikan input tak-valid apa adanya, bukan 'Invalid Date'", () => {
    expect(formatLongDate("bukan-tanggal")).toBe("bukan-tanggal");
    expect(formatLongDate("bukan-tanggal")).not.toMatch(/Invalid/i);
  });
});

describe("formatLocalYmd", () => {
  it("memformat tanggal dengan padding dua digit tanpa geser zona", () => {
    // 1 Februari 2026 07:30 waktu lokal — bukan toISOString (UTC).
    expect(formatLocalYmd(new Date(2026, 1, 1, 7, 30))).toBe("2026-02-01");
  });

  it("default ke sekarang dan cocok dengan komponen tanggalnya", () => {
    const today = formatLocalYmd();
    expect(today).toMatch(/^\d{4}-\d{2}-\d{2}$/);
  });
});

describe("initials", () => {
  it("mengambil dua kata pertama", () => {
    expect(initials("Budi Santoso")).toBe("BS");
    expect(initials("Budi Santoso Wijaya")).toBe("BS");
  });

  it("menangani nama tunggal dan spasi berlebih", () => {
    expect(initials("Andi")).toBe("A");
    expect(initials("  Andi   Prasetyo  ")).toBe("AP");
    expect(initials("")).toBe("");
  });
});
