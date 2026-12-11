import CotizacionEditor from "@/components/cotizaciones/CotizacionEditor";
import { apiGet, Me } from "@/lib/api-server";
import { getCatalogos } from "@/lib/catalogos";
import { puedeEmitir } from "@/lib/roles";
import Link from "next/link";
import { redirect } from "next/navigation";

export const metadata = { title: "Nueva cotización" };

export default async function NuevaCotizacion() {
  const [me, cat] = await Promise.all([apiGet<Me>("me"), getCatalogos("CAT-011", "CAT-014")]);
  if (!me.company?.modo_cotizaciones) redirect("/empresa");
  if (!puedeEmitir(me.role)) redirect("/cotizaciones");

  return (
    <>
      <div>
        <Link href="/cotizaciones" className="text-sm text-text-tertiary hover:text-text-primary">← Cotizaciones</Link>
        <h1 className="h1 mt-1">Nueva cotización</h1>
        <p className="text-sm text-text-tertiary">Se guarda como borrador. {me.role === "admin" ? "Al enviarla se aprueba y se sella con su certificado." : "Un administrador debe aprobarla antes de enviarla."}</p>
      </div>
      <CotizacionEditor cat={cat} />
    </>
  );
}
