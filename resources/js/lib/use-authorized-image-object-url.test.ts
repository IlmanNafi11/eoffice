/**
 * Test lifecycle hook object URL untuk foto ber-otorisasi (T7).
 * jsdom tidak menyediakan createObjectURL/revokeObjectURL → stub di sini.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import type { Mock } from "vitest";
import { renderHook, waitFor } from "@testing-library/react";
import { AxiosHeaders } from "axios";
import type { AxiosResponse, InternalAxiosRequestConfig } from "axios";
import { useAuthorizedImageObjectUrl } from "@/lib/use-authorized-image-object-url";
import { httpClient, setAuthToken } from "@/api/client";

type Queued = { status: number; body: unknown } | "network";
type TrackedConfig = InternalAxiosRequestConfig & { signal?: AbortSignal };
type Deferred = {
  config: TrackedConfig;
  resolve: (response: AxiosResponse) => void;
};

const queue: Queued[] = [];
const requests: Array<{ url?: string; headers: AxiosHeaders }> = [];
const abortSignals: AbortSignal[] = [];
let deferred: Deferred[] = [];
const originalCreate = URL.createObjectURL;
const originalRevoke = URL.revokeObjectURL;

function fakeAdapter(config: InternalAxiosRequestConfig) {
  requests.push({ url: config.url, headers: AxiosHeaders.from(config.headers) });
  const tracked = config as TrackedConfig;
  if (tracked.signal) abortSignals.push(tracked.signal);

  const nextDeferred = deferred.shift();
  if (nextDeferred) {
    const gate = Promise.withResolvers<AxiosResponse>();
    nextDeferred.resolve = gate.resolve;
    nextDeferred.config = tracked;
    return gate.promise;
  }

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
  // Mirror axios: non-2xx rejections carry response.status so consumers can
  // distinguish auth failures (suppressed) from real errors (warned).
  const error = new Error("fakeAdapter: request failed") as Error & { response?: unknown };
  error.response = next === "network" ? undefined : response;
  return Promise.reject(error);
}

beforeEach(() => {
  queue.length = 0;
  requests.length = 0;
  abortSignals.length = 0;
  deferred = [];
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
const deferredResponse = (config: TrackedConfig) => ({
  status: 200,
  statusText: "OK",
  data: blob(),
  headers: {},
  config,
}) as AxiosResponse;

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

describe("useAuthorizedImageObjectUrl — auth errors (ship#30)", () => {
  it.each([401, 403])("suppresses console.warn on %i", async (status) => {
    const warn = vi.spyOn(console, "warn").mockImplementation(() => {});
    queue.push({ status, body: { success: false } });

    const { result } = renderHook(() => useAuthorizedImageObjectUrl("/profile-photos/1"));

    await waitFor(() => expect(requests).toHaveLength(1));
    expect(result.current).toBeNull();
    expect(warn).not.toHaveBeenCalled();
    warn.mockRestore();
  });
});

describe("useAuthorizedImageObjectUrl — pembatalan (ship#28 F-05)", () => {
  it("membatalkan fetch lama saat url berubah dan mengabaikan respons terlambat", async () => {
    const oldRequest: Deferred = { config: undefined as unknown as TrackedConfig, resolve: () => {} };
    deferred.push(oldRequest);
    queue.push({ status: 200, body: blob() });
    let current = "/profile-photos/old";

    const { result, rerender } = renderHook(() => useAuthorizedImageObjectUrl(current));
    await waitFor(() => expect(requests).toHaveLength(1));

    current = "/profile-photos/new";
    rerender();
    await waitFor(() => expect(requests).toHaveLength(2));
    await waitFor(() => expect(result.current).toBe("blob:photo-1"));
    expect(URL.createObjectURL).toHaveBeenCalledTimes(1);

    const urlStub = URL.createObjectURL as unknown as Mock;
    urlStub.mockClear();
    oldRequest.resolve(deferredResponse(oldRequest.config));
    await Promise.resolve();
    await Promise.resolve();

    expect(abortSignals[0]?.aborted).toBe(true);
    expect(URL.createObjectURL).not.toHaveBeenCalled();
    expect(result.current).toBe("blob:photo-1");
  });

  it("membatalkan fetch saat unmount dan tidak membuat object URL dari respons terlambat", async () => {
    const pending: Deferred = { config: undefined as unknown as TrackedConfig, resolve: () => {} };
    deferred.push(pending);

    const { unmount } = renderHook(() => useAuthorizedImageObjectUrl("/profile-photos/1"));
    await waitFor(() => expect(requests).toHaveLength(1));

    unmount();
    expect(abortSignals[0]?.aborted).toBe(true);

    pending.resolve(deferredResponse(pending.config));
    await Promise.resolve();
    await Promise.resolve();

    expect(URL.createObjectURL).not.toHaveBeenCalled();
  });

  it("mencatat kegagalan fetch non-401/403 tanpa data sensitif", async () => {
    const warn = vi.spyOn(console, "warn").mockImplementation(() => {});
    queue.push({ status: 500, body: { message: "token-rahasia" } });

    const { result } = renderHook(() => useAuthorizedImageObjectUrl("/profile-photos/1"));
    await waitFor(() => expect(requests).toHaveLength(1));
    await waitFor(() => expect(result.current).toBeNull());

    expect(warn).toHaveBeenCalled();
    const text = warn.mock.calls.map((args) => JSON.stringify(args)).join(" ");
    expect(text).not.toContain("token-rahasia");
    warn.mockRestore();
  });
});
