/**
 * `can` / `hasRole` — satu pintu pengecekan RBAC di sisi klien.
 *
 * Kontrak backend tetap sumber kebenaran: `permissions` pada payload user
 * (login, `/auth/me`, `/profile`) sudah berupa role + direct permission
 * gabungan (lihat `postman/specs/openapi.yaml` → `AuthUser.permissions`).
 * Frontend hanya membaca daftar itu — tidak ada grant implisit per nama role,
 * tidak ada cache permission terpisah.
 *
 * Semua fungsi menerima user yang mungkin belum terisi (null/undefined saat
 * shell render sebelum `GET /auth/me` selesai) dan menjawab `false`.
 */

/** Bentuk minimal user yang diperlukan — cukup `AuthUser` penuh maupun slice-nya. */
interface PermissionUser {
  permissions?: string[] | null;
}

/** Bentuk minimal user untuk `hasRole` — cukup `AuthUser` penuh maupun slice-nya. */
interface RoleUser {
  roles?: string[] | null;
}

type MaybeUser<T> = T | null | undefined;

/** True bila user memegang permission persis ini (string sama dengan seeder). */
export function can(
  user: MaybeUser<PermissionUser>,
  permission: string,
): boolean {
  return user?.permissions?.includes(permission) ?? false;
}

/** True bila user memegang salah satu role di daftar. */
export function hasRole(user: MaybeUser<RoleUser>, role: string): boolean {
  return user?.roles?.includes(role) ?? false;
}

/**
 * True bila user boleh membuka halaman detail satu tim di papan monitoring.
 *
 * Cermin klien dari `ResolvesMonitoringScope::monitoringTeamAccess`
 * (backend tetap sumber kebenaran): butuh permission `wfh.monitoring.view`
 * (middleware rute menegakkannya) DAN salah satu role berikut: admin
 * (semua tim), kepala_bidang (field yang dikepalai), kepala_tim (tim
 * pertama yang dipimpin). Ini tetap APROKSIMASI role: keanggotaan
 * tim/bidang dicek server per-request — kepala tanpa tim/bidang yang bisa
 * diresolvakan tetap dijawab 403 meski link ini tampil.
 */
export function canViewTeamDetail(user: MaybeUser<RoleUser & PermissionUser>): boolean {
  return (
    can(user, "wfh.monitoring.view") &&
    (hasRole(user, "admin") ||
      hasRole(user, "kepala_bidang") ||
      hasRole(user, "kepala_tim"))
  );
}
