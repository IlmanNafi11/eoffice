/**
 * `link-preview` — tautan bukti kegiatan dengan kartu pratinjau.
 *
 * Kontrak:
 * - Satu-satunya tempat merender URL bukti yang bisa diklik: hover (atau
 *   fokus keyboard) memunculkan screenshot halaman tujuan lewat Microlink;
 *   klik membuka tautan di tab baru seperti `<a target="_blank">` biasa.
 * - PRIVACY: tidak ada request ke Microlink saat mount. Popup (dan `<img>`
 *   screenshot) baru di-mount ketika kartu dibuka — URL bukti karyawan tidak
 *   dikirim ke pihak ketiga tanpa interaksi. Karena itu wrapper ini memakai
 *   primitive `PreviewCard` langsung; `PreviewLinkCard` animate-ui memanggil
 *   `usePreloadImage` saat mount dan bocor URL sebelum hover (ship review #49).
 * - `PreviewCard.Trigger` sendiri adalah `<a>` — tidak ada anchor bersarang.
 * - Kartu pratinjau di-anchor ke TAUTAN itu sendiri (ref trigger), bukan ke
 *   posisi default Base UI: tanpa anchor eksplisit popup bisa jatuh di tengah
 *   halaman (bug dilaporkan setelah rilis pertama).
 * - Warna, border, dan radius mengikuti token tema (`popover`, `border`,
 *   `muted-foreground`), bukan hardcode, sehingga mode gelap ikut menyesuaikan.
 */
import { useRef } from "react";
import { PreviewCard } from "@animate-ui/react/primitives/base-ui/preview-card";
import { cn } from "cn";

interface LinkPreviewProps {
  /** URL tujuan (http/https) sekaligus sumber screenshot pratinjau. */
  href: string;
  /** Teks tautan; default URL itu sendiri. */
  label?: string;
  className?: string;
}

const PREVIEW_WIDTH = 240;
const PREVIEW_HEIGHT = 135;

/**
 * URL screenshot Microlink. Parameter sama dengan `buildPreviewSrc` animate-ui
 * (3x viewport untuk layar retina) supaya hasil visual tetap identik.
 */
function buildPreviewSrc(href: string): string {
  const search = new URLSearchParams({
    url: href,
    screenshot: "true",
    meta: "false",
    embed: "screenshot.url",
    colorScheme: "light",
    "viewport.isMobile": "true",
    "viewport.deviceScaleFactor": "1",
    "viewport.width": String(PREVIEW_WIDTH * 3),
    "viewport.height": String(PREVIEW_HEIGHT * 3),
  });

  return `https://api.microlink.io/?${search.toString()}`;
}

export function LinkPreview({ href, label, className }: LinkPreviewProps) {
  const triggerRef = useRef<HTMLAnchorElement>(null);

  return (
    <PreviewCard.Root>
      <PreviewCard.Trigger
        ref={triggerRef}
        href={href}
        target="_blank"
        rel="noopener noreferrer"
        className={cn(
          "inline-block max-w-full truncate text-xs text-primary underline underline-offset-4 hover:text-primary/80",
          className,
        )}
      >
        {label ?? href}
      </PreviewCard.Trigger>
      <PreviewCard.Portal>
        <PreviewCard.Positioner side="top" sideOffset={10} align="start" anchor={triggerRef}>
          <PreviewCard.Popup className="rounded-lg border bg-popover p-1 shadow-md">
            <img
              src={buildPreviewSrc(href)}
              alt={`Pratinjau ${href}`}
              width={PREVIEW_WIDTH}
              height={PREVIEW_HEIGHT}
              loading="lazy"
              className="block rounded-md"
            />
          </PreviewCard.Popup>
        </PreviewCard.Positioner>
      </PreviewCard.Portal>
    </PreviewCard.Root>
  );
}
