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
import { NavLink } from "react-router-dom";
import { ChevronRight } from "lucide-react";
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
} from "@/components/ui/sidebar";
import { TooltipProvider } from "@/components/ui/tooltip";
import { visibleNav, type NavItem } from "@/lib/nav-registry";
import { useAppSelector } from "@/store/hooks";
import { selectUser } from "@/store/authSlice";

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
      </SidebarRoot>
    </TooltipProvider>
  );
}
