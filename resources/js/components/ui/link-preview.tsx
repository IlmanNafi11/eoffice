/**
 * `link-preview` — tautan bukti kegiatan dengan kartu pratinjau (animate-ui
 * Preview Link Card).
 *
 * Kontrak:
 * - Satu-satunya tempat merender URL bukti yang bisa diklik: hover (atau
 *   fokus keyboard) memunculkan screenshot halaman tujuan lewat Microlink;
 *   klik membuka tautan di tab baru seperti `<a target="_blank">` biasa.
 * - `PreviewLinkCardTrigger` sendiri adalah `<a>` — tidak ada anchor bersarang.
 * - Warna, border, dan radius mengikuti token tema (`popover`, `border`,
 *   `muted-foreground`), bukan hardcode, sehingga mode gelap ikut menyesuaikan.
 */
import {
  PreviewLinkCard,
  PreviewLinkCardImage,
  PreviewLinkCardPopup,
  PreviewLinkCardPortal,
  PreviewLinkCardPositioner,
  PreviewLinkCardTrigger,
} from "@animate-ui/react/primitives/base-ui/preview-link-card";
import { cn } from "cn";

interface LinkPreviewProps {
  /** URL tujuan (http/https) sekaligus sumber screenshot pratinjau. */
  href: string;
  /** Teks tautan; default URL itu sendiri. */
  label?: string;
  className?: string;
}

export function LinkPreview({ href, label, className }: LinkPreviewProps) {
  return (
    <PreviewLinkCard href={href}>
      <PreviewLinkCardTrigger
        target="_blank"
        rel="noopener noreferrer"
        className={cn("text-xs text-primary underline underline-offset-4 hover:text-primary/80", className)}
      >
        {label ?? href}
      </PreviewLinkCardTrigger>
      <PreviewLinkCardPortal>
        <PreviewLinkCardPositioner side="top" sideOffset={10}>
          <PreviewLinkCardPopup className="rounded-lg border bg-popover p-1 shadow-md">
            <PreviewLinkCardImage
              alt={`Pratinjau ${href}`}
              className="block rounded-md"
            />
          </PreviewLinkCardPopup>
        </PreviewLinkCardPositioner>
      </PreviewLinkCardPortal>
    </PreviewLinkCard>
  );
}
