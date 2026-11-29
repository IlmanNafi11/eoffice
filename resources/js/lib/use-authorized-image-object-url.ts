/**
 * Hook object URL gambar privat (T7).
 *
 * `photo_url` menunjuk endpoint yang wajib bearer token, jadi `<img src>` biasa
 * tidak akan membawa header Authorization. Hook ini mengambil bytes lewat
 * `httpClient`, membuat object URL, dan me-revoke URL lama saat `url` berubah
 * atau komponen unmount. Kegagalan fetch dianggap "tidak ada foto" (null).
 */
import { useEffect, useState } from "react";
import { httpClient } from "@/api/client";

export function useAuthorizedImageObjectUrl(
  url: string | null | undefined,
): string | null {
  const [objectUrl, setObjectUrl] = useState<string | null>(null);

  useEffect(() => {
    if (!url) {
      setObjectUrl(null);
      return;
    }

    let active = true;
    let created: string | null = null;

    const load = async () => {
      try {
        const res = await httpClient.get<Blob>(url, { responseType: "blob" });
        if (!active) return;
        created = URL.createObjectURL(res.data);
        setObjectUrl(created);
      } catch {
        if (active) setObjectUrl(null);
      }
    };

    void load();

    return () => {
      active = false;
      if (created !== null) URL.revokeObjectURL(created);
    };
  }, [url]);

  return objectUrl;
}
