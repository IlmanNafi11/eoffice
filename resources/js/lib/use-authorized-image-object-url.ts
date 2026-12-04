/**
 * Hook object URL gambar privat (T7).
 *
 * `photo_url` menunjuk endpoint yang wajib bearer token, jadi `<img src>` biasa
 * tidak akan membawa header Authorization. Hook ini mengambil bytes lewat
 * `httpClient`, membuat object URL, dan me-revoke URL lama saat `url` berubah
 * atau komponen unmount. Kegagalan fetch dianggap "tidak ada foto" (null).
 */
import { useEffect, useState } from "react";
import { ApiError, httpClient } from "@/api/client";

export function useAuthorizedImageObjectUrl(
  url: string | null | undefined,
): string | null {
  const [objectUrl, setObjectUrl] = useState<string | null>(null);

  useEffect(() => {
    if (!url) {
      setObjectUrl(null);
      return;
    }

    // Request terbaru yang menang; cleanup membatalkan fetch dan menandai
    // efek lama agar respons yang terlambat tidak pernah dipakai.
    const controller = new AbortController();
    let active = true;
    let created: string | null = null;

    const load = async () => {
      try {
        const res = await httpClient.get<Blob>(url, {
          responseType: "blob",
          signal: controller.signal,
        });
        if (!active || controller.signal.aborted) return;
        created = URL.createObjectURL(res.data);
        setObjectUrl(created);
      } catch (err) {
        // 401/403 sudah ditangani interceptor (token/redirect) — jangan
        // menggandakan noise. Kegagalan lain dicatat tanpa body/header URL
        // yang mungkin memuat data sensitif (ship review #30).
        if (!active) return;
        const status = errorStatus(err);
        setObjectUrl(null);
        if (status !== 401 && status !== 403) {
          // Generic wording: this hook serves both the profile photo and
          // the signature preview, so naming one resource is misleading.
          console.warn(
            "Gagal memuat gambar ber-otorisasi.",
            status === undefined ? "unknown error" : `HTTP ${status}`,
          );
        }
      }
    };

    void load();

    return () => {
      active = false;
      controller.abort();
      if (created !== null) URL.revokeObjectURL(created);
    };
  }, [url]);

  return objectUrl;
}

/** Status HTTP dari ApiError (interceptor) atau axios error mentah. */
function errorStatus(err: unknown): number | undefined {
  if (err instanceof ApiError) return err.status ?? undefined;
  if (typeof err !== "object" || err === null || !("response" in err)) return undefined;
  const response: unknown = err.response;
  if (typeof response !== "object" || response === null || !("status" in response)) return undefined;
  const status: unknown = response.status;
  return typeof status === "number" ? status : undefined;
}
