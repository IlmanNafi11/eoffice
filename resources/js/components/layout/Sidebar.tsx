/**
 * Sidebar — render dinamis dari `NAV_REGISTRY` (frontend-phase1 Phase 2).
 *
 * Aturan spec (§Boundaries — Never): TIDAK ADA hardcode role name di sini.
 * Item yang tampil murni hasil filter `visibleNav(user)`, yaitu
 * `requiredPermission` dicocokkan ke payload `permissions` dari server.
 *
 * Catatan: variant sidebar `radix-nova` TIDAK membungkus `TooltipProvider`
 * sendiri (berbeda dari distribusi shadcn upstream), sedangkan
 * `SidebarMenuButton tooltip=` memakai `Tooltip` — jadi provider dipasang di
 * sini agar tooltip mode collapsed berfungsi.
 */

import { useState } from "react";
import { Link, NavLink } from "react-router-dom";
import { ArrowRight, ChevronRight } from "lucide-react";
import {
  Sidebar as SidebarRoot,
  SidebarContent,
  SidebarGroup,
  SidebarGroupContent,
  SidebarGroupLabel,
  SidebarHeader,
  SidebarMenu,
  SidebarMenuButton,
  SidebarMenuItem,
  SidebarMenuSub,
  SidebarMenuSubButton,
  SidebarMenuSubItem,
  SidebarFooter,
} from "@/components/ui/sidebar";
import { Button } from "@/components/ui/button";
import { TooltipProvider } from "@/components/ui/tooltip";
import ctaBg from "@/pages/dashboard/assets/cta-bg.webp";
import { visibleNav, type NavItem } from "@/lib/nav-registry";
import { can } from "@/lib/permissions";
import { useAppSelector } from "@/store/hooks";
import { selectUser } from "@/store/authSlice";

/**
 * Kartu CTA laporan WFH di footer sidebar (Task 7, plan wfh-monitoring-ux).
 * Statis — tanpa state "sudah lapor hari ini" (design doc 2026-12-05):
 * sidebar render di semua route, status harian per user butuh request
 * tambahan per halaman. Gambar latar `cta-bg.webp` dari frame Pencil
 * `PSiLv`; overlay `bg-card/85` menjaga kontras tema gelap. Disembunyikan
 * saat sidebar diciutkan ke mode ikon karena kartu ini padat teks.
 */
function WfhReportCta() {
  return (
    <div
      data-testid="sidebar-wfh-cta"
      className="relative space-y-2 overflow-hidden rounded-xl border border-border bg-cover bg-center p-2.5 group-data-[collapsible=icon]:hidden"
      style={{ backgroundImage: `url(${ctaBg})` }}
    >
      <div className="absolute inset-0 bg-card/85" aria-hidden="true" />
      <div className="relative space-y-2">
        <p className="text-[13px] font-semibold leading-[1.4]">
          Laporkan WFH sebelum terlewat
        </p>
        <p className="text-xs leading-[1.45] text-muted-foreground">
          Laporan hari ini belum terkirim.
        </p>
        <Button asChild variant="outline" size="sm" className="w-full justify-center">
          <Link data-testid="sidebar-wfh-cta-button" to="/wfh">
            Laporkan sekarang
            <ArrowRight aria-hidden="true" className="size-3.5" />
          </Link>
        </Button>
      </div>
    </div>
  );
}

/**
 * Entri dengan `children` = super menu: parent jadi tombol expand (bukan
 * link), submenu dirender `SidebarMenuSub`. State expand per item lokal —
 * cukup untuk kedalaman satu tingkat, tanpa perlu menyimpan ke store.
 */
function NavTreeItem({ item }: { item: NavItem }) {
  const [open, setOpen] = useState(false);

  if (!item.children?.length) {
    return (
      <SidebarMenuItem>
        <SidebarMenuButton asChild tooltip={item.label}>
          <NavLink to={item.path} end={item.path === "/"}>
            <item.icon aria-hidden="true" />
            <span>{item.label}</span>
          </NavLink>
        </SidebarMenuButton>
      </SidebarMenuItem>
    );
  }

  return (
    <SidebarMenuItem>
      <SidebarMenuButton
        tooltip={item.label}
        aria-expanded={open}
        onClick={() => setOpen((prev) => !prev)}
      >
        <item.icon aria-hidden="true" />
        <span>{item.label}</span>
        <ChevronRight
          aria-hidden="true"
          className="ml-auto transition-transform duration-200 group-data-[collapsible=icon]:hidden"
          data-state={open ? "open" : "closed"}
        />
      </SidebarMenuButton>
      {open && (
        <SidebarMenuSub>
          {item.children.map((child) => (
            <SidebarMenuSubItem key={child.id}>
              <SidebarMenuSubButton asChild>
                <NavLink to={child.path}>
                  <child.icon aria-hidden="true" />
                  <span>{child.label}</span>
                </NavLink>
              </SidebarMenuSubButton>
            </SidebarMenuSubItem>
          ))}
        </SidebarMenuSub>
      )}
    </SidebarMenuItem>
  );
}

export function Sidebar() {
  const user = useAppSelector(selectUser);
  const items = visibleNav(user);

  return (
    <TooltipProvider>
      <SidebarRoot collapsible="icon">
        <SidebarHeader>
          <div className="flex items-center gap-2 px-2 py-1.5">
            <img
              src="/images/logo-app.webp"
              alt="eOffice"
              className="h-8 w-8 shrink-0 rounded-sm object-contain group-data-[collapsible=icon]:h-8 group-data-[collapsible=icon]:w-8"
            />
            <span className="text-lg font-bold tracking-tight group-data-[collapsible=icon]:hidden">
              eOffice
            </span>
          </div>
        </SidebarHeader>
        <SidebarContent>
          <SidebarGroup>
            <SidebarGroupLabel>Menu</SidebarGroupLabel>
            <SidebarGroupContent>
              <SidebarMenu>
                {items.map((item) => (
                  <NavTreeItem key={item.id} item={item} />
                ))}
              </SidebarMenu>
            </SidebarGroupContent>
          </SidebarGroup>
        </SidebarContent>
        {can(user, "wfh.report.create") ? (
          <SidebarFooter>
            <WfhReportCta />
          </SidebarFooter>
        ) : null}
      </SidebarRoot>
    </TooltipProvider>
  );
}
