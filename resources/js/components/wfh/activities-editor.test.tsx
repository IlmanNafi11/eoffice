/**
 * Unit test `activities-editor` (frontend-phase2 — modul wfh-reports).
 * Kontrak yang dijaga (plan Task "Primitives shared", spec §Code Style):
 * - satu editor controlled: `activities` + `onChange(next[])` (orang tua yang
 *   mempersisten ke API, titik tunggal sinkronisasi);
 * - aksi tambah/ubah/hapus/reorder tampil HANYA saat `canEdit` (dihitung
 *   orang tua via helper `canEditReport(status)` → draft|rejected);
 * - `canEdit=false` → murni read-only (aksi disembunyikan, bukan disabled).
 */
import { describe, it, expect, vi } from "vitest";
import { render, screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import type { WfhReportActivity } from "@/api/types";
import { TimeInput } from "@/components/ui/time-input";
import { ActivitiesEditor, formatDisplayTime, sortForDisplay } from "./activities-editor";

const ACT_A: WfhReportActivity = {
  id: 11,
  activity: "Menyusun laporan",
  start_time: "09:00",
  end_time: "11:00",
  sort_order: 1,
  links: [{ id: 21, url: "https://example.com/a" }],
};
const ACT_B: WfhReportActivity = {
  id: 12,
  activity: "Rapat koordinasi",
  sort_order: 2,
  links: [],
};
const ACT_C: WfhReportActivity = {
  id: 13,
  activity: "Membuat dokumen test case aplikasi eoffice",
  start_time: "08:00",
  end_time: "10:00",
  sort_order: 3,
  links: [{ id: 31, url: "https://example.com/proof" }],
};

describe("sortForDisplay", () => {
  it("mengurutkan baris sesuai sort_order tanpa memutasi input", () => {
    const input = [ACT_B, ACT_A];
    const sorted = sortForDisplay(input);
    expect(sorted.map((a) => a.id)).toEqual([11, 12]);
    expect(input.map((a) => a.id)).toEqual([12, 11]);
    expect(sorted[0]).toBe(ACT_A);
  });
});

describe("ActivitiesEditor", () => {
  it("menampilkan deskripsi + tautan tiap kegiatan", () => {
    render(<ActivitiesEditor activities={[ACT_A, ACT_B]} canEdit={false} onChange={() => {}} />);
    expect(screen.getByText("Menyusun laporan")).toBeTruthy();
    expect(screen.getByText("Rapat koordinasi")).toBeTruthy();
    expect(screen.getByText("https://example.com/a")).toBeTruthy();
  });

  it("canEdit=true → tombol tambah/ubah/hapus/reorder tampil", () => {
    render(<ActivitiesEditor activities={[ACT_A]} canEdit onChange={() => {}} />);
    expect(screen.getByRole("button", { name: /tambah kegiatan/i })).toBeTruthy();
    expect(screen.getByRole("button", { name: /ubah kegiatan/i })).toBeTruthy();
    expect(screen.getByRole("button", { name: /hapus kegiatan/i })).toBeTruthy();
    expect(screen.getByRole("button", { name: /naikkan/i })).toBeTruthy();
    expect(screen.getByRole("button", { name: /turunkan/i })).toBeTruthy();
  });

  it("canEdit=false → semua aksi disembunyikan (read-only)", () => {
    render(<ActivitiesEditor activities={[ACT_A]} canEdit={false} onChange={() => {}} />);
    expect(screen.queryByRole("button")).toBeNull();
  });

  it("tambah kegiatan: isi deskripsi → onChange mendapat baris baru", async () => {
    const onChange = vi.fn();
    render(<ActivitiesEditor activities={[ACT_A]} canEdit onChange={onChange} />);

    await userEvent.click(screen.getByRole("button", { name: /tambah kegiatan/i }));
    await userEvent.type(screen.getByLabelText(/^kegiatan$/i), "Tugas baru");
    await userEvent.click(screen.getByRole("button", { name: /^simpan$/i }));

    const next = onChange.mock.lastCall![0] as WfhReportActivity[];
    expect(next).toHaveLength(2);
    expect(next[1]!.activity).toBe("Tugas baru");
    expect(next[1]!.id).toBeUndefined();
  });

  it("hapus kegiatan: onChange tanpa baris itu", async () => {
    const onChange = vi.fn();
    render(<ActivitiesEditor activities={[ACT_A, ACT_B]} canEdit onChange={onChange} />);

    const row = screen.getAllByRole("listitem")[0]!;
    await userEvent.click(within(row).getByRole("button", { name: /hapus kegiatan/i }));

    const next = onChange.mock.lastCall![0] as WfhReportActivity[];
    expect(next.map((a) => a.id)).toEqual([12]);
  });

  it("reorder: 'Naikkan' kegiatan kedua menukar urutan", async () => {
    const onChange = vi.fn();
    render(<ActivitiesEditor activities={[ACT_A, ACT_B]} canEdit onChange={onChange} />);

    const second = screen.getAllByRole("listitem")[1]!;
    await userEvent.click(within(second).getByRole("button", { name: /naikkan/i }));

    const next = onChange.mock.lastCall![0] as WfhReportActivity[];
    expect(next.map((a) => a.id)).toEqual([12, 11]);
  });

  it("ubah kegiatan: ganti deskripsi → onChange dengan deskripsi baru", async () => {
    const onChange = vi.fn();
    render(<ActivitiesEditor activities={[ACT_A]} canEdit onChange={onChange} />);

    await userEvent.click(screen.getByRole("button", { name: /ubah kegiatan/i }));
    const desc = screen.getByLabelText(/^kegiatan$/i);
    await userEvent.clear(desc);
    await userEvent.type(desc, "Laporan direvisi");
    await userEvent.click(screen.getByRole("button", { name: /simpan perubahan/i }));

    const next = onChange.mock.lastCall![0] as WfhReportActivity[];
    expect(next[0]!.activity).toBe("Laporan direvisi");
  });

  it("tambah kegiatan: waktu awal/akhir + link ikut terkirim, bukan hanya deskripsi", async () => {
    const onChange = vi.fn();
    render(<ActivitiesEditor activities={[]} canEdit onChange={onChange} />);
    await userEvent.click(screen.getByRole("button", { name: /tambah kegiatan/i }));
    await userEvent.type(screen.getByLabelText(/^kegiatan$/i), "Membuat dokumen test case aplikasi eoffice");
    await userEvent.click(screen.getByRole("button", { name: /waktu pelaksanaan awal/i }));
    await userEvent.click(screen.getByRole("button", { name: /jam 08/i }));
    await userEvent.click(screen.getAllByRole("button", { name: /menit 00/i }).at(-1)!);
    await userEvent.click(screen.getByRole("button", { name: /waktu pelaksanaan akhir/i }));
    await userEvent.click(screen.getAllByRole("button", { name: /jam 10/i }).at(-1)!);
    await userEvent.click(screen.getAllByRole("button", { name: /menit 00/i }).at(-1)!);
    await userEvent.type(screen.getByLabelText(/^link$/i), "https://google.com");
    await userEvent.click(screen.getByRole("button", { name: /^simpan$/i }));

    const next = onChange.mock.lastCall![0] as WfhReportActivity[];
    expect(next).toHaveLength(1);
    expect(next[0]).toMatchObject({
      activity: "Membuat dokumen test case aplikasi eoffice",
      start_time: "08:00",
      end_time: "10:00",
      links: [{ url: "https://google.com" }],
    });
  });

  it("ubah kegiatan: waktu dan link baru ikut terkirim", async () => {
    const onChange = vi.fn();
    render(<ActivitiesEditor activities={[ACT_A]} canEdit onChange={onChange} />);

    await userEvent.click(screen.getByRole("button", { name: /ubah kegiatan/i }));
    await userEvent.click(screen.getByRole("button", { name: /waktu pelaksanaan awal/i }));
    await userEvent.click(screen.getByRole("button", { name: /jam 13/i }));
    await userEvent.click(screen.getByRole("button", { name: /menit 30/i }));
    const linkInput = screen.getByLabelText(/^link$/i) as HTMLInputElement;
    await userEvent.tripleClick(linkInput);
    await userEvent.keyboard("{Backspace}");
    await userEvent.type(linkInput, "https://google.com/baru");
    await userEvent.click(screen.getByRole("button", { name: /simpan perubahan/i }));

    const next = onChange.mock.lastCall![0] as WfhReportActivity[];
    expect(next[0]).toMatchObject({ start_time: "13:30", links: [{ url: "https://google.com/baru" }] });
  });

  it("tampilan link bukti kerja dapat diklik", () => {
    render(<ActivitiesEditor activities={[ACT_C]} canEdit={false} onChange={() => {}} />);
    expect(screen.getByRole("link", { name: "https://example.com/proof" }).getAttribute("href")).toBe("https://example.com/proof");
  });

  it("waktu tampil HH:mm, bukan timestamp ISO mentah", () => {
    const legacy: WfhReportActivity = {
      id: 14,
      activity: "Kerja lama",
      start_time: "2026-11-20T18:00:00.000000Z",
      end_time: "2026-11-20T19:25:00.000000Z",
      sort_order: 1,
      links: [],
    };
    render(<ActivitiesEditor activities={[legacy]} canEdit={false} onChange={() => {}} />);
    expect(screen.getByText(/–/).textContent).toBe("18:00 – 19:25");
  });

  it("edit kegiatan dengan timestamp ISO warisan → TimeInput menerima HH:mm", async () => {
    const onChange = vi.fn();
    const legacy: WfhReportActivity = {
      id: 15,
      activity: "Kerja lama",
      start_time: "2026-11-20T18:00:00.000000Z",
      end_time: "2026-11-20T19:25:00.000000Z",
      sort_order: 1,
      links: [],
    };
    render(<ActivitiesEditor activities={[legacy]} canEdit onChange={onChange} />);
    await userEvent.click(screen.getByRole("button", { name: /ubah kegiatan/i }));
    // aria-label menimpa teks visual sebagai accessible name — asersi teks
    // trigger (apa yang user lihat) bukan nama role.
    const startTrigger = screen.getByRole("button", {
      name: /waktu pelaksanaan awal/i,
    });
    expect(startTrigger.textContent).toContain("18:00");
    const endTrigger = screen.getByRole("button", {
      name: /waktu pelaksanaan akhir/i,
    });
    expect(endTrigger.textContent).toContain("19:25");
  });

  it("formatDisplayTime tidak bergantung zona waktu proses", () => {
    // Ship review #33: getHours() rendered "18:00Z" as "01:00" on UTC
    // machines. The stored wall-clock must come from the string itself.
    expect(formatDisplayTime("2026-11-20T18:00:00.000000Z")).toBe("18:00");
    expect(formatDisplayTime("2026-11-20T19:25:00.000000Z")).toBe("19:25");
    expect(formatDisplayTime("07:45")).toBe("07:45");
    expect(formatDisplayTime("—")).toBe("—");
  });
});

describe("ActivitiesEditor — formulir kegiatan", () => {
  it("input kegiatan dan link memiliki label terlihat (Kegiatan / Link)", async () => {
    render(<ActivitiesEditor activities={[]} canEdit onChange={vi.fn()} />);
    await userEvent.click(screen.getByRole("button", { name: /tambah kegiatan/i }));

    expect(screen.getByLabelText(/^kegiatan$/i)).toBeTruthy();
    expect(screen.getByLabelText(/^link$/i)).toBeTruthy();
  });

  it("semua input berada dalam satu baris flex yang responsif", async () => {
    render(<ActivitiesEditor activities={[]} canEdit onChange={vi.fn()} />);
    await userEvent.click(screen.getByRole("button", { name: /tambah kegiatan/i }));

    const form = screen.getByLabelText(/^kegiatan$/i).closest("form") as HTMLElement;
    expect(form.className).toContain("flex-wrap");
    expect(form.className).toContain("items-end");

    // Waktu awal, waktu akhir, Kegiatan, dan Link langsung bersaudara dalam
    // satu baris (bukan bertumpuk di dalam grid/time wrapper terpisah).
    const fields = Array.from(form.querySelectorAll('[data-slot="field"]')) as HTMLElement[];
    // Input tidak menyumbang textContent (placeholder bukan text) —
    // cukup verifikasi label + kontrol dari tiap Field bersaudara.
    expect(fields.map((f) => f.textContent?.replace(/\s+/g, " ").trim())).toEqual([
      "Waktu awalPilih jam",
      "Waktu akhirPilih jam",
      "Kegiatan",
      "Link",
    ]);
    expect(fields.every((f) => f.parentElement === form)).toBe(true);
    const linkInput = fields[3]!.querySelector("input");
    expect(linkInput?.getAttribute("placeholder")).toBe("https://google.com");
  });

  it("TimeInput tidak memakai lebar tetap yang membuat tombol X overflow", () => {
    render(<TimeInput value="08:00" onChange={vi.fn()} aria-label="Waktu awal" />);
    const trigger = screen.getByRole("button", { name: /waktu awal/i });
    expect(trigger.className).not.toContain("w-45");
  });
});