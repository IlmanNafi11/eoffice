/**
 * Unit test kartu "Perlu Perhatian" papan monitoring (Task 7,
 * plan wfh-monitoring-dashboard). Kontrak yang dijaga:
 * - maksimal 5 baris dari `users`, badge header "{total} orang";
 * - setiap baris: inisial avatar, nama, nama tim atau "Tanpa Tim",
 *   tag "Belum lapor";
 * - tombol "Lihat detail" memanggil `onOpenDetail`.
 */
import { describe, expect, it, vi } from "vitest";
import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";

import type { MonitoringUser } from "@/api/types";
import { AttentionCard } from "@/components/wfh/monitoring/attention-card";

function user(id: number, name: string, teamName: string | null): MonitoringUser {
  return {
    id,
    name,
    nip: `1990010${id}2023011001`,
    email: `${name.split(" ")[0]!.toLowerCase()}@kominfo.go.id`,
    is_active: true,
    team_id: teamName === null ? null : 3,
    team: teamName === null ? null : { id: 3, name: teamName },
  };
}

const eightUsers: MonitoringUser[] = [
  user(1, "Andi Prasetyo", "Tim Aplikasi"),
  user(2, "Citra Dewi", "Tim Aplikasi"),
  user(3, "Budi Santoso", null),
  user(4, "Eka Putri", "Tim Jaringan"),
  user(5, "Fajar Nugroho", "Tim Jaringan"),
  user(6, "Gita Hapsari", "Tim Data"),
  user(7, "Hendra Wijaya", "Tim Data"),
  user(8, "Intan Permata", "Tim Data"),
];

describe("AttentionCard", () => {
  it("renders at most 5 rows and the total badge", () => {
    render(<AttentionCard users={eightUsers} total={8} onOpenDetail={() => {}} />);

    expect(screen.getByText("8 orang")).toBeTruthy();
    expect(screen.getByText("Andi Prasetyo")).toBeTruthy();
    expect(screen.getByText("Fajar Nugroho")).toBeTruthy();
    // Hanya 5 baris pertama yang tampil; user ke-6 dan seterusnya tidak ada.
    expect(screen.queryByText("Gita Hapsari")).toBeNull();
    expect(screen.queryByText("Intan Permata")).toBeNull();
    // Semua baris bawa tag "Belum lapor".
    expect(screen.getAllByText("Belum lapor")).toHaveLength(5);
  });

  it("shows team name or Tanpa Tim per row", () => {
    render(<AttentionCard users={eightUsers} total={8} onOpenDetail={() => {}} />);

    expect(screen.getAllByText("Tim Aplikasi")).toHaveLength(2);
    expect(screen.getByText("Tanpa Tim")).toBeTruthy();
  });

  it("Lihat detail button calls onOpenDetail", async () => {
    const onOpenDetail = vi.fn();
    render(<AttentionCard users={eightUsers} total={8} onOpenDetail={onOpenDetail} />);

    await userEvent.click(screen.getByRole("button", { name: "Lihat detail" }));
    expect(onOpenDetail).toHaveBeenCalledTimes(1);
  });
});
