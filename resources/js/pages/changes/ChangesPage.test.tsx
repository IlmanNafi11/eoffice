/**
 * Unit test ChangesPage (modul change-package — Phase 3 Task 4).
 * Kontrak yang dijaga (plan Task 4 + spec):
 * - mount → dispatch `fetchPackages` dengan query bersih (halaman 1);
 * - baris render `doc_number`, deskripsi, inisiator, bidang, badge status via
 *   `WfhStatusBadge` (union status sama — satu sumber label);
 * - filter status lokal sampai "Terapkan" → fetch `{status, page: 1}`;
 *   kosong → fetch TANPA `status` (reset);
 * - pagination → fetch halaman tujuan dengan filter aktif dipertahankan;
 * - "Terapkan" setelah pindah halaman → kembali ke halaman 1;
 * - tombol "Buat Paket" digate `can(user, "change.initiation.create")` +
 *   `user.team.field` terisi (Resolved #2 — admin tanpa tim tak melihat);
 *   klik → navigasi `/changes/new`;
 * - klik baris → navigasi `/changes/:packageId`;
 * - list kosong → empty state bahasa Indonesia; fetch gagal → pesan error.
 */
import { afterEach, beforeEach, describe, expect, it, vi, type Mock } from "vitest";
import { render, screen, waitFor } from "@testing-library/react";
import { userEvent, settlePortal } from "@/test/portal";
import { Provider } from "react-redux";
import { MemoryRouter, Route, Routes } from "react-router-dom";
import type { ChangePackage, PaginationMeta } from "@/api/types";

vi.mock("@/api/change-package", () => ({
  listPackages: vi.fn(),
  showPackage: vi.fn(),
  createPackage: vi.fn(),
  updatePackage: vi.fn(),
  deletePackage: vi.fn(),
  submitPackage: vi.fn(),
  approvePackage: vi.fn(),
  rejectPackage: vi.fn(),
  uploadPackageAttachments: vi.fn(),
  exportInitiationPdf: vi.fn(),
  exportImplementationPdf: vi.fn(),
  listChangeTypes: vi.fn(),
}));

import { ApiError } from "@/api/client";
import * as changePackageApi from "@/api/change-package";
import { ChangesPage } from "@/pages/changes/ChangesPage";
import { makeStore } from "@/store";
import { setUser } from "@/store/authSlice";

const mockedList = changePackageApi.listPackages as unknown as Mock;
const mockedApprove = changePackageApi.approvePackage as unknown as Mock;
const mockedInitiationPdf = changePackageApi.exportInitiationPdf as unknown as Mock;
const mockedImplementationPdf = changePackageApi.exportImplementationPdf as unknown as Mock;

const meta: PaginationMeta = { current_page: 1, last_page: 3, per_page: 15, total: 25 };

const pkgA: ChangePackage = {
  initiation: {
    id: 12,
    field_id: 3,
    initiator_id: 8,
    doc_number: "001/9/1.1/114/2025",
    description: "Migrasi server aplikasi e-Office ke cloud Kominfo",
    reason: "Server on-premise sudah tidak memadai.",
    status: "draft",
    field: { id: 3, name: "Bidang Aplikasi" },
    initiator: { id: 8, name: "Budi Santoso", nip: "199001012023011001" },
  },
  implementation: null,
};

const pkgB: ChangePackage = {
  initiation: {
    ...pkgA.initiation,
    id: 13,
    initiator_id: 9,
    doc_number: "002/9/1.1/114/2025",
    description: "Penggantian perangkat jaringan edge",
    status: "pending",
    field: { id: 3, name: "Bidang Aplikasi" },
    initiator: { id: 9, name: "Siti Aminah", nip: "198001012023011002" },
  },
  implementation: null,
};

/** Staf pembuat paket: punya `create` + tim dengan bidang (sumber field_id). */
const staf = {
  id: 8,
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
  permissions: ["change.initiation.view", "change.initiation.create"],
  team: { id: 5, name: "Tim Aplikasi", field: { id: 3, name: "Bidang Aplikasi" } },
};

/** renderPage dengan user khusus (default: staf pembuat paket). */
function renderPageAs(overrides?: Partial<typeof staf>) {
  const store = makeStore();
  store.dispatch(setUser({ ...staf, ...overrides }));

  render(
    <Provider store={store}>
      <MemoryRouter initialEntries={["/changes"]}>
        <Routes>
          <Route path="/changes" element={<ChangesPage />} />
          <Route path="/changes/new" element={<div>changes-form-stub</div>} />
          <Route path="/changes/:packageId" element={<div>changes-detail-stub</div>} />
        </Routes>
      </MemoryRouter>
    </Provider>,
  );

  return store;
}

function renderPage() {
  return renderPageAs();
}

beforeEach(() => {
  vi.clearAllMocks();
  mockedList.mockResolvedValue({ packages: [pkgA, pkgB], meta });
});

/** Buka dropdown filter header (kontennya unmount saat tertutup). */
async function openFilter() {
  await userEvent.click(screen.getByTestId("changes-filter-trigger"));
}

/** Buka dropdown filter, pilih opsi status, settle portal. */
async function pickStatus(label: string) {
  await openFilter();
  await userEvent.click(screen.getByLabelText("Status"));
  const items = await screen.findAllByRole("option", { name: label });
  const item = items.find((el) => el.getAttribute("data-slot") === "select-item") ?? items[items.length - 1]!;
  await userEvent.click(item);
  await settlePortal();
}

describe("ChangesPage — fetch awal & render", () => {
  it("mount mem-fetch daftar dengan query bersih dan menampilkan baris", async () => {
    renderPage();

    await waitFor(() => {
      expect(mockedList).toHaveBeenCalledTimes(1);
    });
    // Query bersih: tanpa status/page/per_page (default 15 tak dikirim).
    expect(mockedList).toHaveBeenCalledWith({});

    // Baris tabel: doc_number, inisiator, bidang, badge status.
    await screen.findByText("001/9/1.1/114/2025");
    expect(screen.getByText("002/9/1.1/114/2025")).toBeTruthy();
    expect(screen.getByText("Migrasi server aplikasi e-Office ke cloud Kominfo")).toBeTruthy();
    expect(screen.getByText("Budi Santoso")).toBeTruthy();
    // "Bidang Aplikasi" juga ada di filter select user → cek dalam baris.
    expect(screen.getByTestId("change-package-row-12").textContent).toContain("Bidang Aplikasi");
    // Badge status: label "Draf"/"pending" juga muncul di select filter, jadi
    // di-scope ke badge itu sendiri (satu sumber label Indonesia).
    const badges = screen.getAllByTestId("wfh-status-badge");
    expect(badges).toHaveLength(2);
    expect(badges.map((b) => b.textContent)).toEqual(["Draf", "Menunggu persetujuan"]);
  });

  it("klik baris → navigasi ke /changes/:packageId", async () => {
    renderPage();
    await screen.findByText("001/9/1.1/114/2025");

    await userEvent.click(screen.getByText("001/9/1.1/114/2025"));

    expect(await screen.findByText("changes-detail-stub")).toBeTruthy();
  });

  it("list kosong → empty state bahasa Indonesia, tanpa tabel", async () => {
    mockedList.mockResolvedValueOnce({ packages: [], meta: { ...meta, total: 0, last_page: 1 } });
    renderPage();

    expect(await screen.findByText(/belum ada paket perubahan/i)).toBeTruthy();
    expect(screen.queryByRole("table")).toBeNull();
  });

  it("fetch gagal → pesan error tampil", async () => {
    mockedList.mockRejectedValueOnce(new ApiError("http", "Server sibuk", { status: 500 }));
    renderPage();

    expect(await screen.findByText("Server sibuk")).toBeTruthy();
  });
});

describe("ChangesPage — tombol Buat Paket (gate create + tim, Resolved #2)", () => {
  it("staf pemegang create dengan tim → tombol tampil; klik → /changes/new", async () => {
    renderPage();
    await screen.findByText("001/9/1.1/114/2025");

    await userEvent.click(screen.getByRole("button", { name: /buat paket/i }));

    expect(await screen.findByText("changes-form-stub")).toBeTruthy();
  });

  it("pemegang view tanpa create → tombol tak dirender", async () => {
    renderPageAs({
      id: 9,
      permissions: ["change.initiation.view"],
      team: { id: 5, name: "Tim Aplikasi", field: { id: 3, name: "Bidang Aplikasi" } },
    });
    await screen.findByText("001/9/1.1/114/2025");

    expect(screen.queryByRole("button", { name: /buat paket/i })).toBeNull();
  });

  it("pemegang create tanpa tim/bidang (admin) → tombol tak dirender", async () => {
    renderPageAs({
      roles: ["admin"],
      team: undefined,
    });
    await screen.findByText("001/9/1.1/114/2025");

    expect(screen.queryByRole("button", { name: /buat paket/i })).toBeNull();
  });
});

describe("ChangesPage — filter & paginate", () => {
  it("filter status + Terapkan → fetch {status, page: 1}", async () => {
    renderPage();
    await screen.findByText("001/9/1.1/114/2025");
    mockedList.mockClear();

    await pickStatus("Menunggu persetujuan");
    await userEvent.click(screen.getByRole("button", { name: /terapkan/i }));

    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({ status: "pending", page: 1 });
    });
  });

  it("Terapkan tanpa filter → fetch tanpa status (reset)", async () => {
    renderPage();
    await screen.findByText("001/9/1.1/114/2025");

    await openFilter();
    await userEvent.click(screen.getByRole("button", { name: /terapkan/i }));

    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({ page: 1 });
    });
  });

  it("pagination mempertahankan filter aktif; Terapkan kembali ke halaman 1", async () => {
    renderPage();
    await screen.findByText("001/9/1.1/114/2025");

    // 1. Terapkan filter status pending.
    await pickStatus("Menunggu persetujuan");
    await userEvent.click(screen.getByRole("button", { name: /terapkan/i }));
    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({ status: "pending", page: 1 });
    });

    // 2. Pagination halaman 2 — filter dipertahankan.
    await userEvent.click(screen.getByRole("button", { name: "Berikutnya" }));
    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({ status: "pending", page: 2 });
    });

    // 3. Terapkan lagi → reset ke halaman 1.
    await openFilter();
    await userEvent.click(screen.getByRole("button", { name: /terapkan/i }));
    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({ status: "pending", page: 1 });
    });
  });

  it("M2 regresi: opsi Semua status mengembalikan filter ke semua", async () => {
    renderPage();
    await screen.findByText("001/9/1.1/114/2025");

    await pickStatus("Menunggu persetujuan");
    await userEvent.click(screen.getByRole("button", { name: /terapkan/i }));
    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({ status: "pending", page: 1 });
    });

    await pickStatus("Semua status");
    await userEvent.click(screen.getByRole("button", { name: /terapkan/i }));
    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({ page: 1 });
    });
  });

  it("Terapkan setelah pindah halaman tanpa filter → reset bersih ke halaman 1", async () => {
    renderPage();
    await screen.findByText("001/9/1.1/114/2025");

    await userEvent.click(screen.getByRole("button", { name: "Berikutnya" }));
    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({ page: 2 });
    });

    await openFilter();
    await userEvent.click(screen.getByRole("button", { name: /terapkan/i }));
    await waitFor(() => {
      // Bukan gabungan query lama ({page: 2}) — reset bersih ke halaman 1.
      expect(mockedList).toHaveBeenLastCalledWith({ page: 1 });
    });
  });

  it("ubah per halaman → fetch dengan per_page, kembali ke halaman 1", async () => {
    renderPage();
    await screen.findByText("001/9/1.1/114/2025");
    mockedList.mockClear();

    await userEvent.click(screen.getByLabelText("Per halaman"));
    await userEvent.click(await screen.findByRole("option", { name: "25" }));
    await settlePortal();

    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({ per_page: 25, page: 1 });
    });
  });
});

/** Approver beda orang dari inisiator — kontrak server menolak self-decision. */
const approver = {
  ...staf,
  id: 4,
  name: "Siti Aminah",
  permissions: [
    "change.initiation.view",
    "change.initiation.approve",
    "change.initiation.reject",
    "change.initiation.export_pdf",
    "change.implementation.export_pdf",
  ],
};

const approvedPkg: ChangePackage = {
  initiation: { ...pkgA.initiation, id: 14, status: "approved" },
  implementation: {
    id: 40,
    change_initiation_id: 14,
    status: "completed",
  },
};

/** helper: buka menu aksi baris lalu klik satu item. */
async function chooseRowAction(packageId: number, name: RegExp) {
  await userEvent.click(screen.getByTestId(`change-actions-${packageId}`));
  await userEvent.click(await screen.findByRole("menuitem", { name }));
  await settlePortal();
}

describe("ChangesPage — kolom aksi dinamis", () => {
  beforeEach(() => {
    URL.createObjectURL = vi.fn(() => "blob:test");
    URL.revokeObjectURL = vi.fn();
    vi.spyOn(HTMLAnchorElement.prototype, "click").mockImplementation(() => undefined);
  });
  afterEach(() => {
    vi.restoreAllMocks();
  });

  it("setiap baris punya trigger aksi dengan label nama dokumen", async () => {
    renderPage();
    await screen.findByText("001/9/1.1/114/2025");

    expect(screen.getByTestId("change-actions-12").getAttribute("aria-label")).toBe(
      "Aksi 001/9/1.1/114/2025",
    );
  });

  it("Detail menavigasi ke halaman detail paket yang bersangkutan", async () => {
    renderPage();
    await screen.findByText("001/9/1.1/114/2025");

    await chooseRowAction(12, /detail/i);

    expect(await screen.findByText("changes-detail-stub")).toBeTruthy();
  });

  it("pending + approver → Setujui/Tolak tersedia dan memanggil API", async () => {
    mockedApprove.mockResolvedValue({ message: "Disetujui" });
    mockedList.mockResolvedValue({
      packages: [pkgB],
      meta: { ...meta, total: 1 },
    });
    renderPageAs(approver);
    await screen.findByText("002/9/1.1/114/2025");

    await chooseRowAction(13, /setujui/i);

    await waitFor(() => expect(mockedApprove).toHaveBeenCalledWith(13));
  });

  it("non-pending tidak menawarkan Setujui/Tolak", async () => {
    mockedList.mockResolvedValue({ packages: [approvedPkg], meta: { ...meta, total: 1 } });
    renderPageAs(approver);
    await screen.findByTestId("change-actions-14");

    await userEvent.click(screen.getByTestId("change-actions-14"));

    expect(await screen.findByRole("menuitem", { name: /detail/i })).toBeTruthy();
    expect(screen.queryByRole("menuitem", { name: /setujui/i })).toBeNull();
    expect(screen.queryByRole("menuitem", { name: /tolak/i })).toBeNull();
  });

  it("approved + export_pdf → Unduh PDF Inisiasi memanggil exportInitiationPdf", async () => {
    mockedInitiationPdf.mockResolvedValue(new Blob(["pdf"]));
    mockedList.mockResolvedValue({ packages: [approvedPkg], meta: { ...meta, total: 1 } });
    renderPageAs(approver);
    await screen.findByTestId("change-actions-14");

    await chooseRowAction(14, /unduh pdf inisiasi/i);

    await waitFor(() => expect(mockedInitiationPdf).toHaveBeenCalledWith(14));
  });

  it("implementasi completed + export_pdf → Unduh PDF Implementasi", async () => {
    mockedImplementationPdf.mockResolvedValue(new Blob(["pdf"]));
    mockedList.mockResolvedValue({ packages: [approvedPkg], meta: { ...meta, total: 1 } });
    renderPageAs(approver);
    await screen.findByTestId("change-actions-14");

    await chooseRowAction(14, /unduh pdf implementasi/i);

    await waitFor(() => expect(mockedImplementationPdf).toHaveBeenCalledWith(14));
  });
});

describe("ChangesPage — sort kolom (Task 13)", () => {
  /** Header sortable kolom Status (satu-satunya kolom di whitelist backend). */
  const statusHeader = () => screen.getByRole("button", { name: /^status$/i });

  it("klik header Status → refetch server-side sort=status asc + aria-sort ascending", async () => {
    renderPage();
    await screen.findByText("001/9/1.1/114/2025");
    mockedList.mockClear();

    await userEvent.click(statusHeader());

    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({
        sort: "status",
        direction: "asc",
        page: 1,
      });
    });
    const header = screen.getByRole("columnheader", { name: /^status/i });
    expect(header.getAttribute("aria-sort")).toBe("ascending");
  });

  it("klik header Status aktif men-toggle arah ke desc", async () => {
    renderPage();
    await screen.findByText("001/9/1.1/114/2025");

    await userEvent.click(statusHeader());
    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({
        sort: "status",
        direction: "asc",
        page: 1,
      });
    });

    await userEvent.click(statusHeader());
    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({
        sort: "status",
        direction: "desc",
        page: 1,
      });
    });
    expect(
      screen.getByRole("columnheader", { name: /^status/i }).getAttribute("aria-sort"),
    ).toBe("descending");
  });

  it("sort dari halaman 2 → page 1 dengan filter aktif; Terapkan membawa sort", async () => {
    renderPage();
    await screen.findByText("001/9/1.1/114/2025");

    await pickStatus("Menunggu persetujuan");
    await userEvent.click(screen.getByRole("button", { name: /terapkan/i }));
    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({ status: "pending", page: 1 });
    });

    await userEvent.click(screen.getByRole("button", { name: "Berikutnya" }));
    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({ status: "pending", page: 2 });
    });

    await userEvent.click(statusHeader());
    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({
        status: "pending",
        sort: "status",
        direction: "asc",
        page: 1,
      });
    });

    // Terapkan filter baru tetap membawa sort aktif (applyFilter me-REPLACE query).
    await pickStatus("Disetujui");
    await userEvent.click(screen.getByRole("button", { name: /terapkan/i }));
    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({
        status: "approved",
        sort: "status",
        direction: "asc",
        page: 1,
      });
    });
  });

  it("pagination dan per-page membawa sort aktif", async () => {
    renderPage();
    await screen.findByText("001/9/1.1/114/2025");

    await userEvent.click(statusHeader());
    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({
        sort: "status",
        direction: "asc",
        page: 1,
      });
    });

    await userEvent.click(screen.getByRole("button", { name: "Berikutnya" }));
    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({
        sort: "status",
        direction: "asc",
        page: 2,
      });
    });

    await userEvent.click(screen.getByLabelText("Per halaman"));
    await userEvent.click(await screen.findByRole("option", { name: "25" }));
    await settlePortal();
    await waitFor(() => {
      expect(mockedList).toHaveBeenLastCalledWith({
        sort: "status",
        direction: "asc",
        per_page: 25,
        page: 1,
      });
    });
  });
});
