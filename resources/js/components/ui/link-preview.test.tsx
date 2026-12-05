/**
 * Unit test `link-preview` (animate-ui Preview Link Card wrapper).
 *
 * Kontrak yang dijaga:
 * - tautan bukti dirender sebagai SATU anchor (Trigger) — bukan anchor di
 *   dalam anchor — dengan `href`/`target`/`rel` sesuai masukan;
 * - kartu pratinjau mengambil screenshot dari URL tujuan (Microlink), bukan
 *   URL lain, dan `label` kustom menggantikan teks URL;
 * - TIDAK ADA request Microlink saat mount (privacy: URL bukti karyawan
 *   tidak dikirim ke pihak ketiga tanpa interaksi) — preload hanya setelah
 *   hover.
 */
import { afterEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, render, screen } from "@testing-library/react";
import { isPreviewableUrl, LinkPreview } from "./link-preview";

afterEach(cleanup);

describe("LinkPreview", () => {
  it("merender tautan dengan href + target tab baru", () => {
    render(<LinkPreview href="https://example.test/bukti" />);

    const link = screen.getByRole("link", { name: "https://example.test/bukti" });
    expect(link.tagName).toBe("A");
    expect(link.getAttribute("href")).toBe("https://example.test/bukti");
    expect(link.getAttribute("target")).toBe("_blank");
    expect(link.getAttribute("rel")).toContain("noopener");
  });

  it("label kustom menggantikan teks URL", () => {
    render(<LinkPreview href="https://example.test/bukti" label="Lihat bukti" />);

    expect(screen.getByRole("link", { name: "Lihat bukti" }).getAttribute("href")).toBe(
      "https://example.test/bukti",
    );
  });

  it("tidak ada request Microlink saat mount tanpa hover", () => {
    render(<LinkPreview href="https://example.test/bukti" />);

    // Ship review #49 B4 — preload on-mount mengirim URL bukti karyawan ke
    // pihak ketiga tanpa interaksi apa pun. Mount polos harus bebas dari
    // request Microlink: preload <link> DAN <img> sama sekali.
    expect(document.head.querySelectorAll('link[rel="preload"]')).toHaveLength(0);
    expect(document.head.querySelectorAll('img[src*="microlink"]')).toHaveLength(0);
  });

  it("hover memicu request screenshot dengan URL tujuan", async () => {
    vi.useFakeTimers();
    try {
      render(<LinkPreview href="https://example.test/bukti" />);

      const trigger = screen.getByRole("link", { name: "https://example.test/bukti" });
      // Base UI membuka kartu setelah delay hover (600 ms). jsdom tidak punya
      // pointer events nyata, jadi dispatch manual + majukan timer.
      trigger.dispatchEvent(new window.MouseEvent("mouseenter", { bubbles: true }));
      await act(async () => {
        vi.advanceTimersByTime(700);
      });

      const image = document.body.querySelector<HTMLImageElement>('img[src*="microlink"]');
      expect(image).not.toBeNull();
      expect(decodeURIComponent(image?.getAttribute("src") ?? "")).toContain(
        "https://example.test/bukti",
      );
    } finally {
      vi.useRealTimers();
    }
  });
});

describe("LinkPreview — skema URL", () => {
  /**
   * Ship review #50 SecAudit50: buildPreviewSrc menyisipkan href mentah ke
   * URL Microlink. Untuk `javascript:`/`data:` itu berarti menyerahkan
   * eksekusi ke layanan pihak ketiga saat pengguna hover. Non-HTTP harus
   * dirender sebagai anchor polos, tanpa kartu pratinjau.
   */
  it.each([
    "javascript:alert(1)",
    "data:text/html,<script>alert(1)</script>",
    "mailto:a@b.test",
    "ftp://files.example.test/bukti",
  ])("skema non-HTTP (%s) dirender tanpa kartu pratinjau", async (href) => {
    vi.useFakeTimers();
    try {
      render(<LinkPreview href={href} />);

      const link = screen.getByRole("link", { name: href });
      expect(link.tagName).toBe("A");
      // React sendiri menolak `javascript:` sebagai href (diganti pesan
      // blokir); yang penting skema itu tidak pernah sampai ke Microlink.
      if (!href.startsWith("javascript:")) {
        expect(link.getAttribute("href")).toBe(href);
      }

      link.dispatchEvent(new window.MouseEvent("mouseenter", { bubbles: true }));
      await act(async () => {
        vi.advanceTimersByTime(700);
      });

      expect(document.body.querySelector('img[src*="microlink"]')).toBeNull();
      expect(document.head.querySelectorAll('link[rel="preload"]')).toHaveLength(0);
    } finally {
      vi.useRealTimers();
    }
  });

  it("http(s) tetap memakai kartu pratinjau", () => {
    expect(isPreviewableUrl("https://example.test/a")).toBe(true);
    expect(isPreviewableUrl("http://example.test/a")).toBe(true);
    expect(isPreviewableUrl("javascript:alert(1)")).toBe(false);
  });
});
