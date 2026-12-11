"use client";

import Header, { ShellUser } from "@/components/common/header";
import Sidebar from "@/components/common/sidebar";
import { SheetContent, SheetOverlay, SheetTitle } from "@/components/tailgrids/core/sheet";
import { cn } from "@/utils/cn";
import Link from "next/link";
import { ReactNode, useState } from "react";

/** NextAdmin layout: collapsible sidebar (xl+), sheet sidebar on mobile, sticky header. */
export default function AppShell({ user, children }: { user: ShellUser; children: ReactNode }) {
  const [isSidebarOpen, setIsSidebarOpen] = useState(true);
  const [isMobileSheetOpen, setIsMobileSheetOpen] = useState(false);

  return (
    <div className="flex h-full print:block print:h-auto">
      <aside
        style={{ width: isSidebarOpen ? "270px" : "72px", minWidth: isSidebarOpen ? "270px" : "72px", transition: "width 300ms, min-width 300ms" }}
        className="hidden shrink-0 overflow-hidden xl:block print:hidden"
      >
        <Sidebar clasificacion={user.clasificacion} rol={user.role} servicios={user.servicios} caja={user.caja} inventario={user.inventario} cotizaciones={user.cotizaciones} isSidebarOpen={isSidebarOpen} toggleSidebar={() => setIsSidebarOpen((v) => !v)} />
      </aside>

      <SheetOverlay isOpen={isMobileSheetOpen} onOpenChange={setIsMobileSheetOpen}>
        <SheetContent side="left" showCloseButton={false} className="w-67.5! max-w-67.5! border-r border-card-border bg-card-surface-area p-0">
          <SheetTitle className="sr-only">Menú</SheetTitle>
          <Sidebar clasificacion={user.clasificacion} rol={user.role} servicios={user.servicios} caja={user.caja} inventario={user.inventario} cotizaciones={user.cotizaciones} isSidebarOpen toggleSidebar={() => setIsMobileSheetOpen(false)} onItemClick={() => setIsMobileSheetOpen(false)} isMobileSheet />
        </SheetContent>
      </SheetOverlay>

      <div className={cn("min-w-0 flex-1 print:p-0", isSidebarOpen ? "lg:p-4 xl:pr-4" : "lg:py-4 xl:px-4")}>
        <div className="flex h-full flex-col overflow-hidden border-[0.5px] border-card-surface-border bg-card-surface-area lg:rounded-2xl print:block print:h-auto print:overflow-visible print:border-0">
          <div className="contents print:hidden">
          <Header user={user} onMenuClick={() => setIsMobileSheetOpen(true)} />
          {user.contingencia && (
            <Link href="/contingencia" role="status" className="border-b border-orange-300 bg-orange-50 px-4 py-1.5 text-center text-xs font-semibold text-orange-900 hover:underline dark:border-orange-500/40 dark:bg-orange-500/10 dark:text-orange-100">
              {user.contingencia === "activa"
                ? "Contingencia activa: los documentos se firman y se guardan sin enviarse a Hacienda. Termínela cuando vuelva el servicio →"
                : "Contingencia por completar: envíe el evento (24 h) y luego los documentos (72 h) a Hacienda →"}
            </Link>
          )}
          {user.local ? (
            <div role="status" className="border-b border-violet-200 bg-violet-50 px-4 py-1.5 text-center text-xs font-medium text-violet-900 dark:border-violet-500/30 dark:bg-violet-500/10 dark:text-violet-200">
              Modo LOCAL (simulado): nada se envía a Hacienda · los sellos son simulados y los documentos no tienen validez
            </div>
          ) : user.ambiente !== "01" && !user.productionEnabled && (
            <div role="status" className="border-b border-amber-200 bg-amber-50 px-4 py-1.5 text-center text-xs font-medium text-amber-900 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-200">
              Ambiente de PRUEBAS (00): los documentos no tienen validez fiscal · producción bloqueada en este servidor
            </div>
          )}
          </div>
          <main className="scrollbar-thin min-h-0 flex-1 overflow-y-auto print:overflow-visible">
            <div className="mx-auto w-full max-w-384 space-y-6 p-4 pb-8 lg:p-6">{children}</div>
          </main>
        </div>
      </div>
    </div>
  );
}
