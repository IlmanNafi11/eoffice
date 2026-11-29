/**
 * Test lifecycle hook object URL untuk foto ber-otorisasi (T7).
 * jsdom tidak menyediakan createObjectURL/revokeObjectURL → stub di sini.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { renderHook, waitFor } from "@testing-library/react";
import { AxiosHeaders } from "axios";
import type { AxiosResponse, InternalAxiosRequestConfig } from "axios";
import { useAuthorizedImageObjectUrl } from "@/lib/use-authorized-image-object-url";
import { httpClient, setAuthToken } from "@/api/client";

type Queued = { status: number; body: unknown } | "network";

const queue: Queued[] = [];
const requests: Array<{ url?: string; headers: AxiosHeaders }> = [];
const originalCreate = URL.createObjectURL;
const originalRevoke = URL.revokeObjectURL;

function fakeAdapter(config: InternalAxiosRequestConfig) {
  requests.push({ url: config.url, headers: AxiosHeaders.from(config.headers) });
  const next = queue.shift() ?? "network";
  const response = {
    status: next === "network" ? 0 : next.status,
    statusText: "OK",
    data: next === "network" ? undefined : next.body,
    headers: {},
    config,
  } as AxiosResponse;
  if (next !== "network" && next.status >= 200 && next.status < 300) {
    return Promise.resolve(response);
  }
  return Promise.reject(new Error("fakeAdapter: request failed"));
}

beforeEach(() => {
  queue.length = 0;
  requests.length = 0;
  window.localStorage.clear();
  setAuthToken(null);
  httpClient.defaults.adapter = fakeAdapter;
  URL.createObjectURL = vi.fn(() => "blob:photo-1");
  URL.revokeObjectURL = vi.fn();
});

afterEach(() => {
  URL.createObjectURL = originalCreate;
  URL.revokeObjectURL = originalRevoke;
});

const blob = () => new Blob([new Uint8Array([0x89, 0x50])], { type: "image/png" });

describe("useAuthorizedImageObjectUrl (profile-photo T7)", () => {
  it("returns null for an empty url without fetching", async () => {
    const { result } = renderHook(() => useAuthorizedImageObjectUrl(null));

    expect(result.current).toBeNull();
    await waitFor(() => expect(requests).toHaveLength(0));
  });

  it("fetches with bearer auth and exposes an object URL", async () => {
    setAuthToken("tok-photo");
    queue.push({ status: 200, body: blob() });

    const { result } = renderHook(() => useAuthorizedImageObjectUrl("/profile-photos/1"));

    await waitFor(() => expect(result.current).toBe("blob:photo-1"));
    expect(requests[0]?.url).toBe("/profile-photos/1");
    expect(requests[0]?.headers.get("authorization")).toBe("Bearer tok-photo");
    expect(URL.createObjectURL).toHaveBeenCalledTimes(1);
  });

  it("revokes the previous object URL when the url changes", async () => {
    let current = "/profile-photos/1";
    queue.push({ status: 200, body: blob() });
    queue.push({ status: 200, body: blob() });

    const { result, rerender } = renderHook(() => useAuthorizedImageObjectUrl(current));
    await waitFor(() => expect(result.current).toBe("blob:photo-1"));

    current = "/profile-photos/2";
    rerender();
    await waitFor(() => expect(requests).toHaveLength(2));
    expect(URL.revokeObjectURL).toHaveBeenCalledWith("blob:photo-1");
  });

  it("revokes the final object URL on unmount", async () => {
    queue.push({ status: 200, body: blob() });

    const { result, unmount } = renderHook(() => useAuthorizedImageObjectUrl("/profile-photos/1"));
    await waitFor(() => expect(result.current).toBe("blob:photo-1"));

    unmount();
    expect(URL.revokeObjectURL).toHaveBeenCalledWith("blob:photo-1");
  });

  it("yields null when the authorized fetch fails", async () => {
    queue.push({ status: 404, body: { success: false, message: "Tidak ditemukan." } });

    const { result } = renderHook(() => useAuthorizedImageObjectUrl("/profile-photos/999"));

    await waitFor(() => expect(requests).toHaveLength(1));
    expect(result.current).toBeNull();
    expect(URL.createObjectURL).not.toHaveBeenCalled();
  });
});
