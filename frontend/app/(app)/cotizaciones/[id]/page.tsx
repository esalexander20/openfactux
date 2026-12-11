import CotizacionAcciones from "@/components/cotizaciones/CotizacionAcciones";
import CotizacionEditor from "@/components/cotizaciones/CotizacionEditor";
import { apiGet, Cotizacion, Me } from "@/lib/api-server";
import { getCatalogos } from "@/lib/catalogos";
import { ESTADO_COT, moneyUsd as money } from "@/lib/cotizaciones";
import { TIPOS_DTE } from "@/lib/dte";
import { puedeEmitir } from "@/lib/roles";
import Link from "next/link";
import { notFound, redirect } from "next/navigation";

export const metadata = { title: "Cotización" };

const fecha = (iso?: string | null) => (iso ? new Date(iso).toLocaleString("es-SV", { timeZone: "America/El_Salvador", day: "2-digit", month: "short", year: "numeric", hour: "2-digit", minute: "2-digit" }) : "");

export default async function CotizacionPage({ params }: { params: Promise<{ id: string }> }) {
  const { id } = await params;
  if (!/^[a-f0-9]{24}$/.test(id)) notFound();
  const me = await apiGet<Me>("me");
  if (!me.company?.modo_cotizaciones) redirect("/empresa"); // optional module (the API answers 409 when off)
  const [q, cat] = await Promise.all([apiGet<Cotizacion>(`cotizaciones/${id}`), getCatalogos("CAT-011", "CAT-014")]);
  const [txt, cls] = ESTADO_COT[q.estado_visible] ?? [q.estado_visible, ""];
  const editable = ["BORRADOR", "POR_APROBAR"].includes(q.estado) && puedeEmitir(me.role);

  const linea: [string, React.ReactNode][] = [
    ["Creada", `${q.creado_por?.nombre ?? ""} · ${fecha(q.created_at)}`],
    ...(q.devolucion ? [["Devuelta para corregir", `${q.devolucion.nombre}: «${q.devolucion.comentario}» · ${fecha(q.devolucion.fecha)}`] as [string, string]] : []),
    ...(q.aprobado_por ? [["Aprobada", `${q.aprobado_por.nombre} · ${fecha(q.aprobado_por.fecha)}`] as [string, string]] : []),
    ...(q.enviada_en ? [["Sellada y enviada", <span key="s">{fecha(q.enviada_en)}{q.sello?.firma_simulada ? " · sello simulado (modo local)" : " · sello con el certificado de la empresa"}
      <span className="block font-mono text-xs break-all text-text-tertiary">SHA-256 {q.sello?.hash_sha256}</span></span>] as [string, React.ReactNode]] : []),
    ...(q.aceptacion ? [["Aceptada por el cliente", <span key="a">{q.aceptacion.nombre}{q.aceptacion.documento ? ` (${q.aceptacion.documento})` : ""} · {fecha(q.aceptacion.fecha)} ·{" "}
      {q.aceptacion.via === "enlace" ? `firmó por enlace desde ${q.aceptacion.ip}` : `registrada por la empresa: ${q.aceptacion.nota}`}</span>] as [string, React.ReactNode]] : []),
    ...(q.rechazo ? [["Rechazada por el cliente", `«${q.rechazo.motivo}» · ${fecha(q.rechazo.fecha)}`] as [string, string]] : []),
    ...(q.anulacion ? [["Anulada", `${q.anulacion.nombre}: «${q.anulacion.motivo}» · ${fecha(q.anulacion.fecha)}`] as [string, string]] : []),
  ];

  return (
    <>
      <div className="min-w-0">
        <Link href="/cotizaciones" className="text-sm text-text-tertiary hover:text-text-primary">← Cotizaciones</Link>
        <h1 className="h1 mt-1">{q.titulo}</h1>
        <p className="text-sm text-text-secondary"><span className="font-mono">{q.numero}</span> · versión {q.version} · {q.cliente.nombre} · válida hasta {q.valida_hasta}{" "}
          <span className={`ml-1 rounded-full px-2 py-0.5 text-xs font-semibold ${cls}`}>{txt}</span></p>
        {q.reemplaza_id && <p className="text-xs text-text-tertiary">Reemplaza a la <Link href={`/cotizaciones/${q.reemplaza_id}`} className="underline">versión anterior</Link>.</p>}
        {q.reemplazada_por && <p className="text-xs text-amber-700 dark:text-amber-300">Reemplazada por una <Link href={`/cotizaciones/${q.reemplazada_por}`} className="underline">nueva versión</Link>.</p>}
      </div>

      <CotizacionAcciones q={q} rol={me.role} />

      {!editable && q.sello && <p className="rounded-lg bg-background-gray-primary p-3 text-sm text-text-secondary">Esta cotización está sellada y no se puede modificar. Para cambiarla, cree una nueva versión.</p>}

      <div className="grid gap-4 lg:grid-cols-[1fr_20rem]">
        <div className="min-w-0">
          {editable ? <CotizacionEditor inicial={q} cat={cat} /> : (
            <section className="card space-y-3">
              {q.alcance && <p className="whitespace-pre-wrap text-sm">{q.alcance}</p>}
              <div className="overflow-x-auto"><table className="table">
                <thead><tr><th>Descripción</th><th className="text-right">Cant.</th><th className="text-right">Precio (sin IVA)</th><th className="text-right">Subtotal</th></tr></thead>
                <tbody>{q.items.map((i, k) => <tr key={k}><td>{i.descripcion}</td><td className="text-right tabular-nums">{i.cantidad}</td><td className="text-right tabular-nums">{money(i.precioUni)}</td>
                  <td className="text-right tabular-nums">{money(i.cantidad * i.precioUni - (i.montoDescu ?? 0))}</td></tr>)}</tbody>
              </table></div>
              <div className="ml-auto max-w-xs space-y-1 text-sm">
                <p className="flex justify-between"><span>Subtotal</span><span className="tabular-nums">{money(q.totales.subtotal)}</span></p>
                <p className="flex justify-between"><span>IVA</span><span className="tabular-nums">{money(q.totales.iva)}</span></p>
                <p className="flex justify-between border-t border-card-border pt-1 font-semibold"><span>Total</span><span className="tabular-nums">{money(q.totales.total)}</span></p>
              </div>
              {q.condiciones && <p className="whitespace-pre-wrap text-sm text-text-secondary"><b>Condiciones:</b> {q.condiciones}</p>}
            </section>
          )}
        </div>
        <aside className="space-y-4">
          <section className="card space-y-2">
            <h2 className="font-medium text-text-primary">Facturación</h2>
            <p className="text-sm">Facturado <b className="tabular-nums">{money(q.facturado)}</b> de {money(q.totales.subtotal)} <span className="text-text-tertiary">(sin IVA)</span></p>
            <div className="h-2 overflow-hidden rounded-full bg-background-gray-primary"><div className="h-full bg-green-500" style={{ width: `${Math.min(100, (q.facturado / (q.totales.subtotal || 1)) * 100)}%` }} /></div>
            <p className="text-xs text-text-tertiary">Se cuenta sin IVA: así una Factura de exportación (libre de IVA) también completa la cotización.</p>
            <ul className="space-y-1 text-sm">
              {q.facturas.map((f) => <li key={f.codigo_generacion}><Link href={`/dtes/${encodeURIComponent(f.codigo_generacion)}`} className="text-brand-600 hover:underline dark:text-brand-300">{TIPOS_DTE[f.tipo_dte] ?? f.tipo_dte}</Link>
                {" "}<span className="tabular-nums">{money(f.monto)}</span><span className="block font-mono text-xs break-all text-text-tertiary">{f.numero_control}</span></li>)}
              {!q.facturas.length && <li className="text-text-tertiary">Sin facturas todavía.</li>}
            </ul>
          </section>
          <section className="card space-y-2">
            <h2 className="font-medium text-text-primary">Historial</h2>
            <ol className="space-y-2 text-sm">{linea.map(([t, v]) => <li key={t}><span className="block font-medium">{t}</span><span className="text-text-secondary">{v}</span></li>)}</ol>
          </section>
        </aside>
      </div>
    </>
  );
}
