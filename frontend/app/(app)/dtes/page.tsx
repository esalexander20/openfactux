import Link from "next/link";
import DteTable from "@/components/DteTable";
import { apiGet, DteRow, Page } from "@/lib/api-server";
import { TIPOS_DTE } from "@/lib/dte";

const FILTERS = ["tipo_dte", "estado", "desde", "hasta", "page"] as const;

export default async function DtesPage({ searchParams }: { searchParams: Promise<Record<string, string | undefined>> }) {
  const sp = await searchParams;
  const qs = new URLSearchParams();
  FILTERS.forEach((k) => sp[k] && qs.set(k, sp[k]!));
  const page = await apiGet<Page<DteRow>>(`dtes?${qs}`);
  const link = (p: number) => { const q = new URLSearchParams(qs); q.set("page", String(p)); return `/dtes?${q}`; };

  return (
    <>
      <div className="flex flex-wrap items-center justify-between gap-3">
        <h1 className="h1">Documentos tributarios</h1>
        <a href={`/api/proxy/exportar/documentos?${new URLSearchParams([...qs].filter(([k]) => k !== "page"))}`} className="btn-ghost h-10" download
          title="Con los filtros de esta página">Exportar Excel</a>
      </div>
      <form className="card grid gap-3 sm:grid-cols-5">
        <label><span className="label">Tipo</span>
          <select name="tipo_dte" defaultValue={sp.tipo_dte ?? ""} className="input">
            <option value="">Todos</option>
            {Object.entries(TIPOS_DTE).map(([k, v]) => <option key={k} value={k}>{k} · {v}</option>)}
          </select></label>
        <label><span className="label">Estado</span>
          <select name="estado" defaultValue={sp.estado ?? ""} className="input">
            <option value="">Todos</option><option>PROCESADO</option><option>RECHAZADO</option><option>PENDIENTE</option><option>CONTINGENCIA</option><option value="ENVIADO_LOTE">ENVIADO EN LOTE</option><option>ERROR</option>
          </select></label>
        <label><span className="label">Desde</span><input type="date" name="desde" defaultValue={sp.desde} className="input" /></label>
        <label><span className="label">Hasta</span><input type="date" name="hasta" defaultValue={sp.hasta} className="input" /></label>
        <div className="flex items-end"><button className="btn w-full">Filtrar</button></div>
      </form>
      <section className="card space-y-3">
        <DteTable rows={page.data} />
        <div className="flex items-center justify-between text-sm text-slate-500">
          <span>{page.total} documentos</span>
          <span className="space-x-2">
            {page.current_page > 1 && <Link className="btn-ghost" href={link(page.current_page - 1)}>Anterior</Link>}
            <span>Página {page.current_page} de {Math.max(page.last_page, 1)}</span>
            {page.current_page < page.last_page && <Link className="btn-ghost" href={link(page.current_page + 1)}>Siguiente</Link>}
          </span>
        </div>
      </section>
    </>
  );
}
