import AppShell from "@/components/common/AppShell";
import { apiGet, Me } from "@/lib/api-server";
import { redirect } from "next/navigation";

export default async function AppLayout({ children }: { children: React.ReactNode }) {
  const me = await apiGet<Me>("me");
  if (me.company?.onboarding === "pending") redirect("/bienvenida");

  const user = {
    name: me.name, email: me.email, role: me.role, empresa: me.company?.nombre ?? null,
    ambiente: me.company?.ambiente ?? "00", productionEnabled: me.production_enabled,
    clasificacion: me.company?.clasificacion ?? null, local: !!me.company?.envio_local, servicios: !!me.company?.modo_servicios, caja: !!me.company?.modo_caja, inventario: !!me.company?.modo_inventario, cotizaciones: !!me.company?.modo_cotizaciones,
    contingencia: (me.contingencias ?? []).some((k) => k.estado === "ACTIVA") ? "activa" as const
      : (me.contingencias ?? []).length ? "pendiente" as const : null,
  };
  return <AppShell user={user}>{children}</AppShell>;
}
