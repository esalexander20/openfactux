"use client";

import { LogoutIcon, MenuIcon } from "@/components/common/header/icons";
import ThemeToggle from "@/components/common/header/theme-toggle";
import {
  DropdownMenu, DropdownMenuContent, DropdownMenuHeader, DropdownMenuItem, DropdownMenuTrigger,
} from "@/components/tailgrids/core/dropdown";
import { AltArrowDownIcon, LogoWithText } from "@/utils/icon";
import Link from "next/link";

export type ShellUser = { name: string; email: string; role: string; empresa: string | null; ambiente: string; productionEnabled: boolean; clasificacion?: string | null; local?: boolean; servicios?: boolean; caja?: boolean; inventario?: boolean; cotizaciones?: boolean;
  /** activa = issuing offline now; pendiente = the event or the documents still have to go to Hacienda. */
  contingencia?: "activa" | "pendiente" | null;
};

function AmbienteBadge({ u }: { u: ShellUser }) {
  if (u.local) {
    return <span title="Nada se envía a Hacienda" className="rounded-full bg-violet-100 px-3 py-1 text-xs font-semibold text-violet-900 dark:bg-violet-500/20 dark:text-violet-200">11 · LOCAL SIMULADO</span>;
  }
  return u.ambiente === "01" ? (
    <span className="rounded-full bg-red-600 px-3 py-1 text-xs font-semibold text-white">PRODUCCIÓN</span>
  ) : (
    <span title={u.productionEnabled ? undefined : "Producción bloqueada en este servidor"}
      className="rounded-full bg-amber-100 px-3 py-1 text-xs font-semibold text-amber-900 dark:bg-amber-500/20 dark:text-amber-200">
      PRUEBAS · 00
    </span>
  );
}

function UserMenu({ u }: { u: ShellUser }) {
  async function logout() {
    await fetch("/api/auth/logout", { method: "POST" });
    // eslint-disable-next-line @next/next/no-location-assign-relative-destination -- full reload resets server-rendered session state
    window.location.assign("/login");
  }
  return (
    <DropdownMenu>
      <DropdownMenuTrigger className="group flex items-center gap-2.5 rounded-lg border-0 p-0 outline-none focus-visible:ring-4 focus-visible:ring-input-primary-focus-border/20">
        <span aria-hidden className="flex size-10 items-center justify-center rounded-lg border border-border-secondary-alt bg-background-gray-secondary_alt font-semibold text-text-primary">
          {u.name.charAt(0).toUpperCase()}
        </span>
        <span className="hidden text-left sm:block">
          <span className="block text-sm leading-5 font-medium text-text-primary">{u.name}</span>
          <span className="block text-xs text-text-tertiary">{u.empresa ?? "Sin empresa"}</span>
        </span>
        <AltArrowDownIcon className="text-icon-tertiary transition-transform duration-200 group-aria-expanded:-rotate-180" />
      </DropdownMenuTrigger>
      <DropdownMenuContent placement="bottom end" className="w-70 overflow-hidden p-0 shadow-3xl">
        <DropdownMenuHeader className="flex flex-col border-b border-border-secondary-alt px-4 py-3">
          <span className="text-sm font-medium text-text-primary">{u.name}</span>
          <span className="truncate text-xs text-text-tertiary">{u.email} · {u.role}</span>
        </DropdownMenuHeader>
        <DropdownMenuItem onAction={logout} className="m-1.5 w-auto cursor-pointer px-3 py-2.5">
          <span className="text-icon-secondary group-hover:text-text-primary"><LogoutIcon /></span>
          <span className="leading-5">Cerrar sesión</span>
        </DropdownMenuItem>
      </DropdownMenuContent>
    </DropdownMenu>
  );
}

export default function Header({ user, onMenuClick }: { user: ShellUser; onMenuClick?: () => void }) {
  return (
    <header className="sticky top-0 z-40 w-full border-b-[0.5px] border-card-border bg-card-surface-area px-3 py-3 lg:px-5">
      <div className="flex items-center gap-3">
        <button onClick={onMenuClick} aria-label="Abrir menú" className="rounded-md px-1.5 py-1 text-icon-tertiary hover:text-text-primary xl:hidden">
          <MenuIcon />
        </button>
        <Link href="/" className="xl:hidden"><LogoWithText /></Link>
        <div className="flex flex-1 items-center justify-end gap-2.5">
          <AmbienteBadge u={user} />
          <ThemeToggle />
          <UserMenu u={user} />
        </div>
      </div>
    </header>
  );
}
