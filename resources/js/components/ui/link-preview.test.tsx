/**
 * Unit test `link-preview` (animate-ui Preview Link Card wrapper).
 *
 * Kontrak yang dijaga:
 * - tautan bukti dirender sebagai SATU anchor (Trigger) — bukan anchor di
 *   dalam anchor — dengan `href`/`target`/`rel` sesuai masukan;
 * - kartu pratinjau mengambil screenshot dari URL tujuan (Microlink), bukan
 *   URL lain, dan `label` kustom menggantikan teks URL.
 */
import { describe, expect, it } from "vitest";
import { render, screen } from "@testing-library/react";
import { LinkPreview } from "./link-preview";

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

  it("screenshot pratinjau memakai URL tujuan sebagai sumber Microlink", () => {
    render(<LinkPreview href="https://example.test/bukti" />);

    const trigger = screen.getByRole("link", { name: "https://example.test/bukti" });
    // Preload dijalankan oleh internal Base UI saat hover; jsdom tidak punya
    // pointer events nyata — dispatch manual cukup untuk memicunya.
    trigger.dispatchEvent(new window.MouseEvent("mouseenter", { bubbles: true }));

    const preload = document.head.querySelector<HTMLLinkElement>('link[rel="preload"]');
    expect(preload).not.toBeNull();
    expect(preload?.getAttribute("href")).toContain("api.microlink.io");
    expect(decodeURIComponent(preload?.getAttribute("href") ?? "")).toContain("https://example.test/bukti");
  });
});

