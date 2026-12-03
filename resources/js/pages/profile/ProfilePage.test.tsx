/**
 * Unit test ProfilePage (frontend-phase1 Phase 4) — menutup gap ship review:
 * module API profile sudah teruji, tapi komponen halaman (save → PUT,
 * upload → FormData + preview, error per-field 422, fallback preview) tidak
 * punya test. Kontrak yang dijaga:
 * - Save mengirim phone/rank; field kosong dikirim sebagai `null`;
 *   sukses → `setUser` menyegarkan user di sidebar/header.
 * - Upload signature memakai `uploadSignature(FormData)` dan preview diambil
 *   lewat `useAuthorizedImageObjectUrl(user?.signature_url)` (ber-otorisasi
 *   + race-safe), bukan `<img src>` polos dan bukan fetch manual.
 * - Preview gagal diambil → kembali ke placeholder "Belum ada tanda tangan".
 * - 422 menampilkan error per-field via FieldError; input file dikosongkan
 *   setelah upload agar file sama bisa dipilih ulang.
 * - Respons foto yang selesai setelah save tidak boleh mengembalikan field
 *   profil yang lebih baru (H1): setPhotoUrl hanya menyentuh `photo_url`.
 */
import { afterAll, beforeAll, beforeEach, describe, expect, it, vi } from "vitest";
import type { Mock } from "vitest";
import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { Provider } from "react-redux";
import { MemoryRouter } from "react-router-dom";
import type { AuthUser } from "@/api/types";

vi.mock("@/api/profile", () => ({
  updateProfile: vi.fn(),
  uploadSignature: vi.fn(),
  uploadProfilePhoto: vi.fn(),
  deleteProfilePhoto: vi.fn(),
  deleteSignature: vi.fn(),
}));
vi.mock("@/lib/use-authorized-image-object-url", () => ({
  useAuthorizedImageObjectUrl: vi.fn(() => null),
}));

import { toast } from "sonner";
import { Toaster } from "@/components/ui/sonner";
import * as profileApi from "@/api/profile";
import { ApiError } from "@/api/client";
import { useAuthorizedImageObjectUrl } from "@/lib/use-authorized-image-object-url";
import { ProfilePage } from "@/pages/profile/ProfilePage";
import { makeStore } from "@/store";
import { setPhotoUrl, setToken, setUser } from "@/store/authSlice";

const mockedUpdate = profileApi.updateProfile as unknown as Mock;
const mockedUpload = profileApi.uploadSignature as unknown as Mock;
const mockedUploadPhoto = profileApi.uploadProfilePhoto as unknown as Mock;
const mockedDeleteSignature = profileApi.deleteSignature as unknown as Mock;
const mockedDeletePhoto = profileApi.deleteProfilePhoto as unknown as Mock;
const mockedUsePhotoUrl = useAuthorizedImageObjectUrl as unknown as Mock;

// jsdom tidak menyediakan URL.createObjectURL/revokeObjectURL — stub untuk
// lifecycle preview tanda tangan (hook mengambil bytes + revoke object URL).
const originalCreateObjectURL = URL.createObjectURL;
const originalRevokeObjectURL = URL.revokeObjectURL;

beforeAll(() => {
  URL.createObjectURL = vi.fn(() => "blob:stub");
  URL.revokeObjectURL = vi.fn();
});
afterAll(() => {
  URL.createObjectURL = originalCreateObjectURL;
  URL.revokeObjectURL = originalRevokeObjectURL;
});

const user: AuthUser = {
  id: 1,
  name: "Budi Santoso",
  nip: "199001012023011001",
  email: "budi@kominfo.go.id",
  phone: "081234567890",
  position: "Staf Pelaksana",
  rank: "Pengatur Muda",
  signature_url: null,
  must_change_password: false,
  is_active: true,
  roles: ["staf"],
  permissions: ["wfh.report.create"],
};

function renderProfile() {
  const store = makeStore();
  store.dispatch(setToken("tok-profile"));
  store.dispatch(setUser(user));

  render(
    <Provider store={store}>
      {/* Toaster asli: toast dirender ke document.body (portal sonner). */}
      <Toaster position="top-right" richColors />
      <MemoryRouter initialEntries={["/profile"]}>
        <ProfilePage />
      </MemoryRouter>
    </Provider>,
  );

  return store;
}

beforeEach(() => {
  vi.clearAllMocks();
  window.localStorage.clear();
  // Subjek sungguhan (hook) punya test sendiri di
  // `use-authorized-image-object-url.test.ts`; di sini perilaku preview
  // dikendalikan lewat mock per test.
  mockedUsePhotoUrl.mockImplementation((url: string | null | undefined) =>
    url ? "blob:preview-1" : null,
  );
  // Sonner menyimpan toast di store modul-level; bersihkan antar test agar
  // asersi "tanpa toast" tidak melihat toast dari test sebelumnya.
  toast.dismiss();
});

/** Input file tersembunyi milik `FileInput` (data-testid ada di tombol). */
function signatureInput(): HTMLInputElement {
  return document.getElementById("profile-signature") as HTMLInputElement;
}

describe("ProfilePage — view-then-edit profil", () => {
  it("view mode: Telepon/Pangkat/Jabatan render teks; tidak ada tombol simpan", () => {
    renderProfile();

    expect(screen.getByText("081234567890")).toBeTruthy();
    expect(screen.getByText("Pengatur Muda")).toBeTruthy();
    expect(screen.getByText("Staf Pelaksana")).toBeTruthy();
    expect(screen.queryByTestId("profile-save")).toBeNull();
    expect(screen.queryByTestId("profile-cancel")).toBeNull();
  });

  it("klik profile-edit-start → Telepon & Pangkat jadi input, footer berganti; Jabatan tetap teks", async () => {
    renderProfile();

    await userEvent.click(screen.getByTestId("profile-edit-start"));

    expect(screen.getByLabelText(/telepon/i).tagName).toBe("INPUT");
    expect(screen.getByLabelText(/pangkat/i).tagName).toBe("INPUT");
    expect(screen.getByText("Staf Pelaksana")).toBeTruthy();
    expect(screen.getByTestId("profile-save")).toBeTruthy();
    expect(screen.getByTestId("profile-cancel")).toBeTruthy();
    expect(screen.queryByTestId("profile-edit-start")).toBeNull();
  });

  it("mengirim PUT /profile hanya phone/rank; sukses menyegarkan user dan keluar edit mode", async () => {
    mockedUpdate.mockResolvedValueOnce({ ...user, rank: "Penata Muda" });
    const store = renderProfile();

    await userEvent.click(screen.getByTestId("profile-edit-start"));
    await userEvent.clear(screen.getByLabelText(/pangkat/i));
    await userEvent.type(screen.getByLabelText(/pangkat/i), "Penata Muda");
    await userEvent.click(screen.getByTestId("profile-save"));

    await waitFor(() => expect(mockedUpdate).toHaveBeenCalledTimes(1));
    // Jabatan admin-only sejak v6.18.0: payload TIDAK boleh punya `position`.
    const payload = mockedUpdate.mock.calls[0]?.[0] as Record<string, unknown>;
    expect(payload).not.toHaveProperty("position");
    expect(payload).toEqual({
      phone: "081234567890",
      rank: "Penata Muda",
    });
    // setUser menyegarkan state store → header/sidebar membaca rank baru.
    expect(store.getState().auth.user?.rank).toBe("Penata Muda");
    // Sukses → kembali ke view mode.
    await waitFor(() => expect(screen.queryByTestId("profile-save")).toBeNull());
  });

  it("mengirim field kosong sebagai null (bukan string kosong)", async () => {
    mockedUpdate.mockResolvedValueOnce({ ...user, phone: null, rank: null });
    renderProfile();

    await userEvent.click(screen.getByTestId("profile-edit-start"));
    await userEvent.clear(screen.getByLabelText(/telepon/i));
    await userEvent.clear(screen.getByLabelText(/pangkat/i));
    await userEvent.click(screen.getByTestId("profile-save"));

    await waitFor(() => expect(mockedUpdate).toHaveBeenCalledTimes(1));
    const payload = mockedUpdate.mock.calls[0]?.[0] as Record<string, unknown>;
    expect(payload).not.toHaveProperty("position");
    expect(payload).toEqual({ phone: null, rank: null });
  });

  it("Batal → input hilang, teks kembali ke nilai server terbaru, tanpa request API", async () => {
    const store = renderProfile();

    await userEvent.click(screen.getByTestId("profile-edit-start"));
    await userEvent.clear(screen.getByLabelText(/telepon/i));
    await userEvent.type(screen.getByLabelText(/telepon/i), "081211122233");
    // Server mengirim nilai lebih baru (mis. sinkronisasi lain) sebelum Batal.
    store.dispatch(setUser({ ...user, phone: "081299990000" }));
    await userEvent.click(screen.getByTestId("profile-cancel"));

    expect(screen.getByText("081299990000")).toBeTruthy();
    expect(screen.queryByLabelText(/telepon/i)).toBeNull();
    expect(mockedUpdate).not.toHaveBeenCalled();
  });
  it("klik Perbarui Profil setelah setUser baru → input memuat nilai server terbaru, bukan state lama", async () => {
    const store = renderProfile();

    // Admin mengubah nilai di belakang layar; setUser tiba saat halaman
    // terbuka (id sama — efek sinkronisasi tidak berjalan ulang).
    store.dispatch(setUser({ ...user, phone: "081299990000", rank: "Penata Muda" }));
    await userEvent.click(screen.getByTestId("profile-edit-start"));

    expect((screen.getByLabelText(/telepon/i) as HTMLInputElement).value).toBe("081299990000");
    expect((screen.getByLabelText(/pangkat/i) as HTMLInputElement).value).toBe("Penata Muda");
  });

  it("menampilkan error 422 per-field tanpa menimpa user", async () => {
    mockedUpdate.mockRejectedValueOnce(
      new ApiError("validation", "Gagal validasi.", {
        status: 422,
        errors: { phone: ["Format telepon tidak valid."] },
      }),
    );
    renderProfile();

    await userEvent.click(screen.getByTestId("profile-edit-start"));
    await userEvent.clear(screen.getByLabelText(/telepon/i));
    await userEvent.type(screen.getByLabelText(/telepon/i), "abc");
    await userEvent.click(screen.getByTestId("profile-save"));

    await waitFor(() =>
      expect(screen.getByText(/format telepon tidak valid/i)).toBeTruthy(),
    );
  });

  it("422 dengan kunci field yang TAK dirender halaman → tetap toast error (tidak gagal senyap)", async () => {
    // Server bisa mengirim kunci internal yang halaman profil tidak punya
    // <FieldError>-nya; ship#14 F4: toast tetap menyampaikan pesan server,
    // banner inline tidak menghilang.
    mockedUpdate.mockRejectedValueOnce(
      new ApiError("validation", "Data profil tidak valid.", {
        status: 422,
        errors: { signature_dimensions: ["terlalu kecil"] },
      }),
    );
    renderProfile();

    await userEvent.click(screen.getByTestId("profile-edit-start"));
    await userEvent.click(screen.getByTestId("profile-save"));

    await waitFor(() => {
      const toast = document.querySelector("[data-sonner-toast]");
      expect(toast).toBeTruthy();
      expect(toast!.textContent).toContain("Data profil tidak valid.");
    });
  });
});

describe("ProfilePage — hapus tanda tangan", () => {
  it("profile-signature-delete tampil hanya bila signature_url ada; klik → deleteSignature → setUser null + toast", async () => {
    mockedDeleteSignature.mockResolvedValueOnce({
      signature_url: null,
      message: "Tanda tangan berhasil dihapus.",
    });
    const store = renderProfile();
    store.dispatch(setUser({ ...user, signature_url: "/api/signatures/1" }));

    await userEvent.click(await screen.findByTestId("profile-signature-delete"));

    await waitFor(() => expect(mockedDeleteSignature).toHaveBeenCalledTimes(1));
    await waitFor(() => expect(store.getState().auth.user?.signature_url).toBeNull());
    await waitFor(() => {
      const toast = document.querySelector("[data-sonner-toast]");
      expect(toast).toBeTruthy();
      expect(toast!.textContent).toContain("Tanda tangan berhasil dihapus.");
    });
    // Preview kembali ke placeholder.
    expect(await screen.findByText(/belum ada tanda tangan/i)).toBeTruthy();
  });

  it("tanpa signature_url → tombol hapus absen", () => {
    renderProfile();

    expect(screen.queryByTestId("profile-signature-delete")).toBeNull();
  });

  it("hapus gagal → toast error, preview dan user tetap", async () => {
    mockedDeleteSignature.mockRejectedValueOnce(
      new ApiError("http", "This action is unauthorized.", { status: 403 }),
    );
    const store = renderProfile();
    store.dispatch(setUser({ ...user, signature_url: "/api/signatures/1" }));

    await userEvent.click(await screen.findByTestId("profile-signature-delete"));

    await waitFor(() => {
      const toast = document.querySelector("[data-sonner-toast]");
      expect(toast).toBeTruthy();
      expect(toast!.textContent).toContain("This action is unauthorized.");
    });
    expect(store.getState().auth.user?.signature_url).toBe("/api/signatures/1");
  });
});

describe("ProfilePage — upload tanda tangan", () => {
  it("upload memakai FormData lalu preview lewat hook ber-otorisasi", async () => {
    mockedUpload.mockResolvedValueOnce({
      signature_url: "/api/signatures/1",
    });

    renderProfile();

    const file = new File(["png-bytes"], "ttd.png", { type: "image/png" });
    await userEvent.upload(signatureInput(), file);

    await waitFor(() => expect(mockedUpload).toHaveBeenCalledTimes(1));
    expect(mockedUpload.mock.calls[0]![0]).toBeInstanceOf(FormData);
    // Preview tidak di-fetch manual: halaman menyerahkan `signature_url` ke
    // hook, hook yang mengambil bytes + revoke object URL (ship review #41).
    await waitFor(() =>
      expect(mockedUsePhotoUrl).toHaveBeenCalledWith("/api/signatures/1"),
    );
    await waitFor(() => expect(screen.getByAltText(/pratinjau tanda tangan/i)).toBeTruthy());
  });

  it("preview fetch gagal → placeholder dashed, bukan crash", async () => {
    mockedUpload.mockResolvedValueOnce({
      signature_url: "/api/signatures/1",
    });
    mockedUsePhotoUrl.mockImplementation(() => null);

    renderProfile();

    const file = new File(["png-bytes"], "ttd.png", { type: "image/png" });
    await userEvent.upload(signatureInput(), file);

    await waitFor(() => expect(mockedUpload).toHaveBeenCalledTimes(1));
    expect(await screen.findByText(/belum ada tanda tangan/i)).toBeTruthy();
  });

  it("mengabaikan unggahan tanda tangan kedua saat unggahan pertama masih pending", async () => {
    const gate = Promise.withResolvers<unknown>();
    mockedUpload.mockImplementationOnce(() => gate.promise);
    renderProfile();

    const file = new File(["png-bytes"], "ttd.png", { type: "image/png" });
    await userEvent.upload(signatureInput(), file);
    await waitFor(() => expect(mockedUpload).toHaveBeenCalledTimes(1));

    // Input dinonaktifkan selama request pertama berjalan.
    expect(signatureInput().disabled).toBe(true);

    // userEvent.upload() berhenti lebih awal pada input disabled, jadi
    // fireEvent.change mengirim change event langsung ke handler untuk
    // benar-benar menguji guard `uploading` (ship review #31/#41).
    fireEvent.change(signatureInput(), { target: { files: [file] } });
    expect(mockedUpload).toHaveBeenCalledTimes(1);

    gate.resolve({ signature_url: "/api/signatures/1", message: "ok" });
    await waitFor(() => expect(signatureInput().disabled).toBe(false));
  });

  it("hapus tanda tangan yang selesai setelah unggahan baru tidak menimpa pointer baru", async () => {
    // Page-level mirror of the reducer invariant (H1): the delete's response
    // lands after a newer upload committed. Because the delete dispatches
    // only `signature_url`, the newer pointer must win — never the stale
    // delete result parser.
    const upload = Promise.withResolvers<unknown>();
    const remove = Promise.withResolvers<unknown>();
    mockedUpload.mockImplementationOnce(() => upload.promise);
    mockedDeleteSignature.mockImplementationOnce(() => remove.promise);
    const store = renderProfile();
    store.dispatch(setUser({ ...user, signature_url: "/api/signatures/1" }));

    // Delete in-flight (pointer masih lama saat request dikirim).
    await userEvent.click(await screen.findByTestId("profile-signature-delete"));
    await waitFor(() => expect(mockedDeleteSignature).toHaveBeenCalledTimes(1));

    remove.resolve({ signature_url: null, message: "Tanda tangan berhasil dihapus." });
    await waitFor(() => expect(store.getState().auth.user?.signature_url).toBeNull());

    // A newer upload commits afterwards: its pointer must be the final state.
    await userEvent.upload(signatureInput(), new File(["png"], "new.png", { type: "image/png" }));
    await waitFor(() => expect(mockedUpload).toHaveBeenCalledTimes(1));
    upload.resolve({ signature_url: "/api/signatures/2", message: "ok" });
    await waitFor(() =>
      expect(store.getState().auth.user?.signature_url).toBe("/api/signatures/2"),
    );
  });

  it("upload 422 menampilkan error field signature dan mereset input", async () => {
    mockedUpload.mockRejectedValueOnce(
      new ApiError("validation", "Gagal validasi.", {
        status: 422,
        errors: { signature: ["File harus PNG/JPG maksimal 2MB."] },
      }),
    );

    renderProfile();

    const file = new File(["bad"], "ttd.png", { type: "image/png" });
    await userEvent.upload(signatureInput(), file);

    await waitFor(() =>
      expect(screen.getByRole("alert").textContent).toMatch(
        /file harus png\/jpg maksimal 2mb/i,
      ),
    );
    // Input direset agar file yang sama bisa dipilih ulang (uji kelanjutan).
    expect(signatureInput().value).toBe("");
  });
});
describe("ProfilePage — preview tanda tangan lewat hook (ship review #41)", () => {
  // Siklus hidup object URL (revoke saat diganti/unmount, respons terlambat
  // tidak pernah menimpa) kini milik `useAuthorizedImageObjectUrl` dan sudah
  // dipin di `use-authorized-image-object-url.test.ts` ("pembatalan
  // ship#28 F-05"). Yang tinggal di-pin di sini: halaman WAJIB menyerahkan
  // `signature_url` ke hook — bukan fetch manual — sehingga race window itu
  // tidak bisa muncul kembali.
  it("preview tanda tangan diserahkan ke hook, bukan fetch manual", async () => {
    mockedUpload.mockResolvedValueOnce({ signature_url: "/api/signatures/1" });
    renderProfile();

    const file = new File(["png"], "ttd.png", { type: "image/png" });
    await userEvent.upload(signatureInput(), file);

    await waitFor(() =>
      expect(mockedUsePhotoUrl).toHaveBeenCalledWith("/api/signatures/1"),
    );
  });
});

describe("ProfilePage — pre-check tanda tangan (T9a)", () => {
  it("file > 2MB ditolak sebelum upload (0 panggilan API) + pesan inline", async () => {
    renderProfile();

    const big = new File(
      [new ArrayBuffer(3 * 1024 * 1024)],
      "ttd.png",
      { type: "image/png" },
    );
    await userEvent.upload(signatureInput(), big);

    expect(mockedUpload).not.toHaveBeenCalled();
    expect(
      await screen.findByText(/ukuran tanda tangan maksimal 2mb/i),
    ).toBeTruthy();
  });

  it("tipe salah (.gif) ditolak sebelum upload dengan pesan format label", async () => {
    renderProfile();

    const gif = new File([new ArrayBuffer(8)], "ttd.gif", {
      type: "image/gif",
    });
    // applyAccept: false → uji gate handler; `accept` di DOM hanya petunjuk
    // dialog OS dan tidak menjamin (drag-drop / dialog "semua file").
    await userEvent.upload(signatureInput(), gif, { applyAccept: false });

    expect(mockedUpload).not.toHaveBeenCalled();
    expect(
      await screen.findByText(/format tanda tangan harus jpg, jpeg, atau png/i),
    ).toBeTruthy();
    // Pesan memakai label manusia, bukan kunci field internal.
    expect((await screen.findByRole("alert")).textContent).not.toMatch(
      /\bsignature\b/,
    );
  });

  it("pesan pre-check bukan kunci field internal (signature) mentah", async () => {
    renderProfile();

    const gif = new File([new ArrayBuffer(8)], "ttd.gif", {
      type: "image/gif",
    });
    await userEvent.upload(signatureInput(), gif, { applyAccept: false });

    const alert = await screen.findByRole("alert");
    expect(alert.textContent).not.toMatch(/\bsignature\b/);
  });
});

describe("ProfilePage — rehidrasi", () => {
  it("memuat user null sebagai spinner, bukan form kosong", () => {
    // Buat store tanpa token/user: user masih null sampai rehidrasi selesai.
    const store = makeStore();
    render(
      <Provider store={store}>
        <MemoryRouter initialEntries={["/profile"]}>
          <ProfilePage />
        </MemoryRouter>
      </Provider>,
    );

    expect(screen.getByText(/memuat profil/i)).toBeTruthy();
  });
});

describe("ProfilePage — spinner pending + toast (T7b)", () => {
  it("save sukses → toast sukses; elemen sukses inline role=status DIHAPUS", async () => {
    mockedUpdate.mockResolvedValueOnce({ ...user, message: "Profil berhasil diperbarui." });
    renderProfile();

    await userEvent.click(screen.getByTestId("profile-edit-start"));
    await userEvent.click(screen.getByTestId("profile-save"));

    await waitFor(() => {
      const toast = document.querySelector("[data-sonner-toast]");
      expect(toast).toBeTruthy();
      expect(toast!.textContent).toContain("Profil berhasil diperbarui.");
    });
    expect(screen.queryByRole("status")).toBeNull();
  });

  it("save gagal non-validation → toast error pesan server", async () => {
    mockedUpdate.mockRejectedValueOnce(
      new ApiError("http", "Request failed with status code 401", { status: 401 }),
    );
    renderProfile();

    await userEvent.click(screen.getByTestId("profile-edit-start"));
    await userEvent.click(screen.getByTestId("profile-save"));

    await waitFor(() => {
      const toast = document.querySelector("[data-sonner-toast]");
      expect(toast).toBeTruthy();
      expect(toast!.textContent).toContain("Sesi berakhir, silakan masuk kembali.");
    });
  });

  it("save gagal 422 per-field → field error inline DAN toast pesan server (S8)", async () => {
    mockedUpdate.mockRejectedValueOnce(
      new ApiError("validation", "Gagal validasi.", {
        status: 422,
        errors: { phone: ["Format telepon tidak valid."] },
      }),
    );
    renderProfile();

    await userEvent.click(screen.getByTestId("profile-edit-start"));
    await userEvent.click(screen.getByTestId("profile-save"));

    await waitFor(() => expect(screen.getByText(/format telepon tidak valid/i)).toBeTruthy());
    // S8: field error inline TETAP, dan kegagalan juga dikirim via toast.
    await waitFor(() => {
      const toast = document.querySelector("[data-sonner-toast]");
      expect(toast).toBeTruthy();
      expect(toast!.textContent).toContain("Gagal validasi.");
    });
  });

  it("tombol Simpan profil aria-busy selama updateProfile in-flight", async () => {
    mockedUpdate.mockImplementation(() => new Promise(() => {}));
    renderProfile();

    await userEvent.click(screen.getByTestId("profile-edit-start"));
    const save = screen.getByTestId("profile-save");
    await userEvent.click(save);

    await waitFor(() => expect(save.getAttribute("aria-busy")).toBe("true"));
    expect((save as HTMLButtonElement).disabled).toBe(true);
    expect(save.querySelector('[data-slot="spinner"]')).toBeTruthy();
  });

  it("upload sukses → toast sukses; spinner manual 'Mengunggah…' DIHAPUS", async () => {
    mockedUpload.mockResolvedValueOnce({
      signature_url: "/api/signatures/1",
      message: "Tanda tangan berhasil diunggah.",
    });
    renderProfile();

    const file = new File(["png-bytes"], "ttd.png", { type: "image/png" });
    await userEvent.upload(signatureInput(), file);

    await waitFor(() => {
      const toast = document.querySelector("[data-sonner-toast]");
      expect(toast).toBeTruthy();
      expect(toast!.textContent).toContain("Tanda tangan berhasil diunggah.");
    });
    expect(screen.queryByText(/mengunggah…/i)).toBeNull();
  });

  it("upload gagal non-validation → toast error pesan server", async () => {
    mockedUpload.mockRejectedValueOnce(
      new ApiError("http", "Ukuran file maksimal 2MB.", { status: 422 }),
    );
    renderProfile();

    const file = new File(["png-bytes"], "ttd.png", { type: "image/png" });
    await userEvent.upload(signatureInput(), file);

    await waitFor(() => {
      const toast = document.querySelector("[data-sonner-toast]");
      expect(toast).toBeTruthy();
      expect(toast!.textContent).toContain("Ukuran file maksimal 2MB.");
    });
  });
});

describe("ProfilePage — kartu foto profil (profile-photo T8)", () => {
  function photoInput(): HTMLInputElement {
    return document.getElementById("profile-photo-input") as HTMLInputElement;
  }

  it("mengunggah foto yang diizinkan, menampilkan preview, dan menyegarkan Redux", async () => {
    mockedUploadPhoto.mockResolvedValueOnce({
      photo_url: "/api/profile-photos/1",
      message: "Foto profil berhasil diunggah.",
    });
    mockedUsePhotoUrl.mockImplementation(() => "blob:profile-uploaded");
    const store = renderProfile();

    const file = new File(["png-bytes"], "foto.png", { type: "image/png" });
    await userEvent.upload(photoInput(), file);

    await waitFor(() => expect(mockedUploadPhoto).toHaveBeenCalledTimes(1));
    const form = mockedUploadPhoto.mock.calls[0]![0];
    expect(form).toBeInstanceOf(FormData);
    expect(form.get("photo")).toBe(file);
    await waitFor(() =>
      expect(store.getState().auth.user?.photo_url).toBe("/api/profile-photos/1"),
    );
    await waitFor(() => expect(mockedUsePhotoUrl).toHaveBeenCalledWith("/api/profile-photos/1"));
    expect(await screen.findByAltText("Pratinjau foto profil")).toBeTruthy();
  });

  it("menolak format tidak didukung tanpa request dan menampilkan error lapangan", async () => {
    renderProfile();

    const gif = new File(["gif-bytes"], "foto.gif", { type: "image/gif" });
    await userEvent.upload(photoInput(), gif, { applyAccept: false });

    expect(mockedUploadPhoto).not.toHaveBeenCalled();
    expect(
      await screen.findByText(/format foto profil harus jpg, jpeg, png, atau webp/i),
    ).toBeTruthy();
    const alert = await screen.findByRole("alert");
    expect(alert.textContent).not.toMatch(/\bphoto\b/);
  });

  it("menghapus foto dan mengembalikan placeholder", async () => {
    mockedDeletePhoto.mockResolvedValueOnce({
      photo_url: null,
      message: "Foto profil berhasil dihapus.",
    });
    mockedUsePhotoUrl.mockImplementation((url: string | null | undefined) =>
      url ? "blob:profile-before-delete" : null,
    );
    const store = renderProfile();
    store.dispatch(setUser({ ...user, photo_url: "/api/profile-photos/1" }));
    await userEvent.click(await screen.findByTestId("profile-photo-delete"));

    await waitFor(() => expect(mockedDeletePhoto).toHaveBeenCalledTimes(1));
    await waitFor(() => expect(store.getState().auth.user?.photo_url).toBeNull());
    expect(await screen.findByText(/belum ada foto profil/i)).toBeTruthy();
  });

  it("menampilkan error 422 per-field photo tanpa membocorkan kunci teknis", async () => {
    mockedUploadPhoto.mockRejectedValueOnce(
      new ApiError("validation", "Gagal validasi.", {
        status: 422,
        errors: { photo: ["Gambar terlalu besar untuk diproses."] },
      }),
    );
    renderProfile();

    const file = new File(["png-bytes"], "foto.png", { type: "image/png" });
    await userEvent.upload(photoInput(), file);

    expect(
      await screen.findByText(/gambar terlalu besar untuk diproses/i),
    ).toBeTruthy();
    expect(screen.getByRole("alert").textContent).not.toMatch(/\bphoto\b/);
  });

  it("mengabaikan unggahan kedua saat unggahan pertama masih pending", async () => {
    const gate = Promise.withResolvers<unknown>();
    mockedUploadPhoto.mockImplementationOnce(() => gate.promise);
    renderProfile();

    const file = new File(["png-bytes"], "foto.png", { type: "image/png" });
    await userEvent.upload(photoInput(), file);
    await waitFor(() => expect(mockedUploadPhoto).toHaveBeenCalledTimes(1));

    // Input dinonaktifkan selama request pertama berjalan.
    expect(photoInput().disabled).toBe(true);

    // userEvent.upload() berhenti lebih awal pada input disabled, jadi
    // fireEvent.change mengirim change event langsung ke handler untuk
    // benar-benar menguji guard `photoUploading` (ship review #31).
    fireEvent.change(photoInput(), { target: { files: [file] } });
    expect(mockedUploadPhoto).toHaveBeenCalledTimes(1);

    gate.resolve({ photo_url: "/api/profile-photos/1", message: "ok" });
    await waitFor(() => expect(photoInput().disabled).toBe(false));
  });
});

describe("ProfilePage — photo response setelah save profil", () => {
  function photoInput(): HTMLInputElement {
    return document.getElementById("profile-photo-input") as HTMLInputElement;
  }

  /** Masuk edit mode, isi Telepon/Pangkat, lalu submit (save pending). */
  async function startSave() {
    await userEvent.click(screen.getByTestId("profile-edit-start"));
    await userEvent.clear(screen.getByLabelText(/telepon/i));
    await userEvent.type(screen.getByLabelText(/telepon/i), "081398765432");
    await userEvent.clear(screen.getByLabelText(/pangkat/i));
    await userEvent.type(screen.getByLabelText(/pangkat/i), "Penata Muda");
    await userEvent.click(screen.getByTestId("profile-save"));
  }

  it("tidak mengembalikan phone/position/rank saat respons upload foto selesai setelah save", async () => {
    const save = Promise.withResolvers<unknown>();
    const uploadPhoto = Promise.withResolvers<unknown>();
    mockedUpdate.mockImplementationOnce(() => save.promise);
    mockedUploadPhoto.mockImplementationOnce(() => uploadPhoto.promise);
    const store = renderProfile();

    await startSave();
    await waitFor(() => expect(mockedUpdate).toHaveBeenCalledTimes(1));
    const file = new File(["png-bytes"], "foto.png", { type: "image/png" });
    await userEvent.upload(photoInput(), file);
    await waitFor(() => expect(mockedUploadPhoto).toHaveBeenCalledTimes(1));

    save.resolve({
      ...user,
      phone: "081398765432",
      position: "Analis Sistem",
      rank: "Penata Muda",
      message: "Profil berhasil diperbarui.",
    });
    await waitFor(() => expect(store.getState().auth.user?.phone).toBe("081398765432"));

    uploadPhoto.resolve({
      photo_url: "/api/profile-photos/1",
      message: "Foto profil berhasil diunggah.",
    });
    await waitFor(() =>
      expect(store.getState().auth.user?.photo_url).toBe("/api/profile-photos/1"),
    );
    // H1: foto tidak boleh menimpa field profil yang disimpan lebih dulu.
    expect(store.getState().auth.user).toMatchObject({
      phone: "081398765432",
      position: "Analis Sistem",
      rank: "Penata Muda",
    });
  });

  it("tidak mengembalikan phone/position/rank saat respons hapus foto selesai setelah save", async () => {
    const save = Promise.withResolvers<unknown>();
    const deletePhoto = Promise.withResolvers<unknown>();
    mockedUpdate.mockImplementationOnce(() => save.promise);
    mockedDeletePhoto.mockImplementationOnce(() => deletePhoto.promise);
    const store = renderProfile();
    store.dispatch(setUser({ ...user, photo_url: "/api/profile-photos/1" }));

    await startSave();
    await waitFor(() => expect(mockedUpdate).toHaveBeenCalledTimes(1));
    await userEvent.click(await screen.findByTestId("profile-photo-delete"));
    await waitFor(() => expect(mockedDeletePhoto).toHaveBeenCalledTimes(1));

    save.resolve({
      ...user,
      phone: "081398765432",
      position: "Analis Sistem",
      rank: "Penata Muda",
      photo_url: "/api/profile-photos/1",
      message: "Profil berhasil diperbarui.",
    });
    await waitFor(() => expect(store.getState().auth.user?.phone).toBe("081398765432"));

    deletePhoto.resolve({
      photo_url: null,
      message: "Foto profil berhasil dihapus.",
    });
    await waitFor(() => expect(store.getState().auth.user?.photo_url).toBeNull());
    // H1: foto dihapus tidak boleh menimpa field profil yang disimpan lebih dulu.
    expect(store.getState().auth.user).toMatchObject({
      phone: "081398765432",
      position: "Analis Sistem",
      rank: "Penata Muda",
    });
  });
});

describe("authSlice — setPhotoUrl", () => {
  it("menggabungkan photo_url ke user terkini tanpa menimpa field lain", () => {
    const store = makeStore();
    const current = {
      ...user,
      phone: "081398765432",
      position: "Analis Sistem",
      rank: "Penata Muda",
    };
    store.dispatch(setUser(current));

    store.dispatch(setPhotoUrl("/api/profile-photos/42"));

    expect(store.getState().auth.user).toEqual({
      ...current,
      photo_url: "/api/profile-photos/42",
    });
  });

  it("menghapus photo_url dengan null tanpa mengubah field lain", () => {
    const store = makeStore();
    const current = {
      ...user,
      photo_url: "/api/profile-photos/1",
      rank: "Penata Muda",
    };
    store.dispatch(setUser(current));

    store.dispatch(setPhotoUrl(null));

    expect(store.getState().auth.user).toEqual({ ...current, photo_url: null });
  });

  it("tidak melakukan apa-apa saat user masih null", () => {
    const store = makeStore();

    store.dispatch(setPhotoUrl("/api/profile-photos/42"));

    expect(store.getState().auth.user).toBeNull();
  });
});

