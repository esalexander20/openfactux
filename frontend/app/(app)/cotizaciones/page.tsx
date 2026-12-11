import { apiGet, Cotizacion, Me, Page } from "@/lib/api-server";
import { ESTADO_COT, moneyUsd as money } from "@/lib/cotizaciones";
import { puedeEmitir } from "@/lib/roles";
import Link from "next/link";
import { redirect } from "next/navigation";

export const metadata = { title: "Cotizaciones" };

export default async function CotizacionesPage({ searchParams }: { searchParams: Promise<{ estado?: string; q?: string; page?: string }> }) {
  const sp = await searchParams;
  const me = await apiGet<Me>("me");
  if (!me.company?.modo_cotizaciones) redirect("/empresa"); // optional module
  const qs = new URLSearchParams();
  if (sp.estado && ESTADO_COT[sp.estado] && sp.estado !== "VENCIDA") qs.set("estado", sp.estado);
  if (sp.q) qs.set("q", sp.q.slice(0, 50));
  if (sp.page && /^\d{1,4}$/.test(sp.page)) qs.set("page", sp.page);
  const page = await apiGet<Page<Cotizacion>>(`cotizaciones?${qs}`);
  const link = (p: number) => { const q = new URLSearchParams(qs); q.set("page", String(p)); return `/cotizaciones?${q}`; };

  return (
    <>
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h1 className="h1">Cotizaciones</h1>
          <p className="text-sm text-text-tertiary">Cree, apruebe y envíe cotizaciones selladas; el cliente las firma por enlace y usted las factura completas o por partes.</p>
        </div>
        {puedeEmitir(me.role) && <Link href="/cotizaciones/nueva" className="btn">+ Nueva cotización</Link>}
      </div>
      <form className="card grid gap-3 sm:grid-cols-4">
        <label className="sm:col-span-2"><span className="label">Buscar</span><input name="q" defaultValue={sp.q} placeholder="Número, título o cliente" className="input" /></label>
        <label><span className="label">Estado</span>
          <select name="estado" defaultValue={sp.estado ?? ""} className="input"><option value="">Todos</option>
            {Object.entries(ESTADO_COT).filter(([k]) => k !== "VENCIDA").map(([k, [v]]) => <option key={k} value={k}>{v}</option>)}</select></label>
        <div className="flex items-end"><button className="btn w-full">Filtrar</button></div>
      </form>
      <section className="card">
        <div className="overflow-x-auto">
          <table className="table">
            <thead><tr><th>Número</th><th>Cliente / título</th><th>Estado</th><th>Válida hasta</th><th className="text-right">Total</th><th className="text-right">Facturado (sin IVA)</th></tr></thead>
            <tbody>
              {page.data.map((q) => {
                const [txt, cls] = ESTADO_COT[q.estado_visible] ?? [q.estado_visible, ""];
                return (
                  <tr key={q.id}>
                    <td className="whitespace-nowrap"><Link href={`/cotizaciones/${q.id}`} className="font-mono text-sm text-brand-600 hover:underline dark:text-brand-300">{q.numero}</Link>
                      {q.version > 1 && <span className="ml-1 text-xs text-text-tertiary">v{q.version}</span>}</td>
                    <td><span className="font-medium">{q.cliente.nombre}</span><span className="block text-xs text-text-tertiary">{q.titulo}</span></td>
                    <td><span className={`rounded-full px-2 py-0.5 text-xs font-semibold ${cls}`}>{txt}</span></td>
                    <td className="text-sm">{q.valida_hasta}</td>
                    <td className="text-right tabular-nums">{money(q.totales.total)}</td>
                    <td className="text-right tabular-nums text-text-tertiary">{q.facturado ? money(q.facturado) : "—"}</td>
                  </tr>
                );
              })}
              {!page.data.length && <tr><td colSpan={6} className="text-text-tertiary">Todavía no hay cotizaciones.</td></tr>}
            </tbody>
          </table>
        </div>
        {page.last_page > 1 && (
          <div className="mt-3 flex justify-end gap-2 text-sm">
            {page.current_page > 1 && <Link className="btn-ghost" href={link(page.current_page - 1)}>Anterior</Link>}
            <span className="self-center">Página {page.current_page} de {page.last_page}</span>
            {page.current_page < page.last_page && <Link className="btn-ghost" href={link(page.current_page + 1)}>Siguiente</Link>}
          </div>
        )}
      </section>
    </>
  );
}
