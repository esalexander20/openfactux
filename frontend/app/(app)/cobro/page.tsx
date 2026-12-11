import CobroRapido from "@/components/cobro/CobroRapido";
import ConfigPendiente from "@/components/ConfigPendiente";
import { apiGet, ItemGuardado, Me, Page, Sucursal } from "@/lib/api-server";
import { getCatalogos } from "@/lib/catalogos";
import { puedeEmitir } from "@/lib/roles";
import Link from "next/link";
import { redirect } from "next/navigation";

export const metadata = { title: "Cobro rápido" };

export default async function CobroPage() {
  const me = await apiGet<Me>("me");
  if (!puedeEmitir(me.role)) redirect("/emitir"); // explains the lectura role
  if (!me.company?.modo_servicios) redirect("/empresa");

  const [items, sucursales, cat, cajas] = await Promise.all([
    apiGet<ItemGuardado[]>("items?rapido=1"), apiGet<Sucursal[]>("sucursales"), getCatalogos("CAT-017"),
    apiGet<Page<{ punto_venta_id: string }>>("turnos?estado=ABIERTO"),
  ]);
  const puntos = sucursales.filter((s) => s.activo).flatMap((s) =>
    (s.puntos_venta ?? []).filter((p) => p.activo).map((p) => ({ id: p.id, label: `${s.codEstableMH}${p.codPuntoVentaMH} · ${s.nombre} / ${p.nombre}` })),
  );

  return (
    <>
      <ConfigPendiente faltantes={me.company?.faltantes_envio} ambiente={me.company?.ambiente} />
      {puntos.length ? (
        <CobroRapido servicios={items} puntos={puntos} pagos={cat["CAT-017"].items.filter((p) => p.codigo !== "99")}
          local={!!me.company.envio_local} freelance={me.company.clasificacion === "freelance"}
          cajaAbierta={me.company.modo_caja ? cajas.data.map((t) => t.punto_venta_id) : null}
          enContingencia={(me.contingencias ?? []).filter((k) => k.estado === "ACTIVA").map((k) => k.punto_venta_id)} />
      ) : (
        <p className="card text-sm">Configure al menos una <Link className="underline" href="/sucursales">sucursal con punto de venta</Link>.</p>
      )}
    </>
  );
}
