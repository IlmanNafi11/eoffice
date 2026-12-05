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
