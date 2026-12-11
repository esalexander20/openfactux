import { apiGet, Me, Page } from "@/lib/api-server";
import Link from "next/link";

export const metadata = { title: "Bitácora" };

type Entrada = {
  id: string; created_at: string; usuario: string; rol: string; accion: string; descripcion: string;
  detalle: string | null; objeto: { tipo: string; id: string | null; ref: string | null } | null; ip: string | null;
};
const FILTERS = ["grupo", "user_id", "desde", "hasta", "page"] as const;
const GRUPOS: Record<string, string> = {
  dte: "Documentos", contingencia: "Contingencia", cliente: "Clientes", item: "Productos y servicios", usuario: "Usuarios",
  empresa: "Empresa", certificado: "Certificado de firma", sucursal: "Sucursales", punto_venta: "Puntos de venta", turno: "Caja", inventario: "Inventario", importar: "Importaciones", exportar: "Exportaciones", cotizacion: "Cotizaciones", sesion: "Sesiones", otro: "Otras",
};
const ROLES: Record<string, string> = { admin: "Administrador", emisor: "Emisor", lectura: "Solo lectura", cliente: "Cliente (por enlace)" };

/** Where an entry's object can be seen, if anywhere. */
function enlace(o: Entrada["objeto"]): string | null {
  if (!o) return null;
  if (o.tipo === "dte" && o.id) return `/dtes/${encodeURIComponent(o.id)}`;
  if (o.tipo === "cotizacion" && o.id && /^[a-f0-9]{24}$/.test(o.id)) return `/cotizaciones/${o.id}`;
  if (o.tipo === "turno" && o.id && /^[a-f0-9]{24}$/.test(o.id)) return `/caja/${o.id}`;
  if (o.tipo === "sucursal" && o.id && /^[a-f0-9]{24}$/.test(o.id)) return `/sucursales/${o.id}`;
  return ({ contingencia: "/contingencia", cliente: "/clientes", item: "/items", usuario: "/usuarios", empresa: "/empresa" } as Record<string, string>)[o.tipo] ?? null;
}

export default async function BitacoraPage({ searchParams }: { searchParams: Promise<Record<string, string | undefined>> }) {
  const me = await apiGet<Me>("me");
  if (me.role !== "admin") {
    return <p className="card max-w-xl text-sm">La bitácora solo la ve un administrador de la empresa.</p>;
  }
  const sp = await searchParams;
  const qs = new URLSearchParams();
  FILTERS.forEach((k) => sp[k] && qs.set(k, sp[k]!));
  const page = await apiGet<Page<Entrada> & { usuarios: { id: string; name: string }[] }>(`bitacora?${qs}`);
  const link = (p: number) => { const q = new URLSearchParams(qs); q.set("page", String(p)); return `/bitacora?${q}`; };
  const fecha = (iso: string) => new Date(iso).toLocaleString("es-SV", { timeZone: "America/El_Salvador", day: "2-digit", month: "short", year: "numeric", hour: "2-digit", minute: "2-digit" });

  return (
    <>
      <div>
        <h1 className="h1">Bitácora</h1>
        <p className="text-sm text-text-tertiary">Quién hizo cada acción y cuándo: emisiones, invalidaciones, cambios de datos, usuarios e ingresos. No se puede modificar ni borrar.</p>
      </div>
      <form className="card grid gap-3 sm:grid-cols-5">
        <label><span className="label">Tipo de acción</span>
          <select name="grupo" defaultValue={sp.grupo ?? ""} className="input">
            <option value="">Todas</option>
            {Object.entries(GRUPOS).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
          </select></label>
        <label><span className="label">Usuario</span>
          <select name="user_id" defaultValue={sp.user_id ?? ""} className="input">
            <option value="">Todos</option>
            {page.usuarios.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
          </select></label>
        <label><span className="label">Desde</span><input type="date" name="desde" defaultValue={sp.desde} className="input" /></label>
        <label><span className="label">Hasta</span><input type="date" name="hasta" defaultValue={sp.hasta} className="input" /></label>
        <div className="flex items-end"><button className="btn w-full">Filtrar</button></div>
      </form>
      <section className="card space-y-3">
        <div className="overflow-x-auto">
          <table className="table">
            <thead><tr><th>Fecha</th><th>Usuario</th><th>Acción</th><th>Detalle</th><th>IP</th></tr></thead>
            <tbody>
              {page.data.map((e) => {
                const href = enlace(e.objeto);
                const ref = e.objeto?.ref ?? (e.objeto?.tipo === "dte" ? e.objeto.id : null);
                return (
                  <tr key={e.id}>
                    <td className="whitespace-nowrap text-xs">{fecha(e.created_at)}</td>
                    <td><span className="font-medium">{e.usuario}</span><span className="block text-xs text-text-tertiary">{ROLES[e.rol] ?? e.rol}</span></td>
                    <td className={e.accion === "sesion.fallida" ? "text-red-600 dark:text-red-400" : ""}>{e.descripcion}</td>
                    <td className="text-sm">
                      {ref && (href ? <Link href={href} className="font-mono text-xs break-all text-brand-600 hover:underline dark:text-brand-300">{ref}</Link>
                        : <span className="font-mono text-xs break-all">{ref}</span>)}
                      {e.detalle && <span className="block text-xs text-text-tertiary">{e.detalle}</span>}
                    </td>
                    <td className="font-mono text-xs text-text-tertiary">{e.ip ?? "—"}</td>
                  </tr>
                );
              })}
              {!page.data.length && <tr><td colSpan={5} className="text-text-tertiary">Sin acciones con estos filtros.</td></tr>}
            </tbody>
          </table>
        </div>
        <div className="flex items-center justify-between text-sm text-slate-500">
          <span>{page.total} acciones</span>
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
