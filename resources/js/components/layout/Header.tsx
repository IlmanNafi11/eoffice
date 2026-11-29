/**
 * Header — identitas user + tombol keluar (frontend-phase1 Phase 2).
 *
 * Keluar memanggil thunk `logout` (POST /auth/logout + bersih-bersih state
 * via slice). Saat `user` belum terisi (sebelum `GET /auth/me` selesai),
 * header menampilkan placeholder — tanpa asumsi role.
 */

import { Loader2, LogOut, UserRound } from "lucide-react";
import { Link } from "react-router-dom";
import { useState } from "react";
import { Avatar, AvatarFallback, AvatarImage } from "@/components/ui/avatar";
import { Button } from "@/components/ui/button";
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuLabel,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu";
import { Separator } from "@/components/ui/separator";
import { SidebarTrigger } from "@/components/ui/sidebar";
import { ThemeToggle } from "@/components/layout/theme-toggle";
import { useAppDispatch, useAppSelector } from "@/store/hooks";
import { logout, selectUser } from "@/store/authSlice";
import { useAuthorizedImageObjectUrl } from "@/lib/use-authorized-image-object-url";

/** Inisial nama untuk avatar fallback ("Budi Santoso" → "BS"). */
function initials(name: string): string {
  return name
    .split(/\s+/)
    .filter(Boolean)
    .slice(0, 2)
    .map((part) => part[0]?.toUpperCase() ?? "")
    .join("");
}

export function Header() {
  const dispatch = useAppDispatch();
  const user = useAppSelector(selectUser);
  // Logout in-flight: item menu / tombol placeholder pending (aria-busy +
  // spinner) sampai thunk settle — auth tidak memakai toast (konvensi T7b).
  const [loggingOut, setLoggingOut] = useState(false);
  // Foto diambil sebagai blob ber-otorisasi; hook sama dengan ProfilePage.
  // null (tanpa foto / fetch gagal) → AvatarFallback inisial tetap tampil.
  const photoUrl = useAuthorizedImageObjectUrl(user?.photo_url);

  function runLogout() {
    if (loggingOut) return;
    setLoggingOut(true);
    void dispatch(logout()).finally(() => setLoggingOut(false));
  }

  return (
    <header className="flex h-14 items-center gap-2 border-b px-4">
      <SidebarTrigger />
      <Separator orientation="vertical" className="mr-2 h-4" />

      <div className="ml-auto flex items-center gap-2">
        {/* Toggle tema Terang/Gelap/Sistem (modul theme-modes). */}
        <ThemeToggle />
        {user ? (
          <DropdownMenu>
            <DropdownMenuTrigger asChild>
              <Button
                variant="ghost"
                className="h-9 gap-2 px-2"
                data-testid="user-menu"
              >
                <Avatar className="size-7">
                  {photoUrl ? <AvatarImage src={photoUrl} alt="Foto profil" /> : null}
                  <AvatarFallback>{initials(user.name)}</AvatarFallback>
                </Avatar>
                <span className="hidden flex-col items-start leading-tight sm:flex">
                  <span className="text-sm font-medium">{user.name}</span>
                  {user.position ? (
                    <span className="text-xs text-muted-foreground">
                      {user.position}
                    </span>
                  ) : null}
                </span>
              </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end">
              <DropdownMenuLabel>
                <div className="text-sm font-medium">{user.name}</div>
                <div className="text-xs text-muted-foreground">{user.email}</div>
              </DropdownMenuLabel>
              <DropdownMenuSeparator />
              {/* Profil Saya pindah dari sidebar ke dropdown avatar — item
                  terakhir sebelum Keluar (umpan balik UX 2026-11-22). */}
              <DropdownMenuItem asChild>
                <Link to="/profile">
                  <UserRound aria-hidden="true" />
                  Profil Saya
                </Link>
              </DropdownMenuItem>
              <DropdownMenuItem onSelect={runLogout} aria-busy={loggingOut || undefined}>
                {loggingOut ? (
                  <Loader2 data-slot="spinner" aria-hidden="true" className="animate-spin" />
                ) : (
                  <LogOut aria-hidden="true" />
                )}
                Keluar
              </DropdownMenuItem>
            </DropdownMenuContent>
          </DropdownMenu>
        ) : (
          <Button variant="ghost" pending={loggingOut} onClick={runLogout}>
            <LogOut aria-hidden="true" />
            Keluar
          </Button>
        )}
      </div>
    </header>
  );
}
