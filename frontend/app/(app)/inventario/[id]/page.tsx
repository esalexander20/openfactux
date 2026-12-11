import { FotoProducto, MovimientoStock } from "@/components/inventario/InventarioAcciones";
import { apiGet, ItemGuardado, Me, Page, Sucursal } from "@/lib/api-server";
import { puedeEmitir } from "@/lib/roles";
import Link from "next/link";
import { notFound, redirect } from "next/navigation";

export const metadata = { title: "Producto · inventario" };

type Mov = {
  id: string; tipo: "entrada" | "salida" | "ajuste" | "venta" | "anulacion"; cantidad: number; saldo: number; motivo: string;
  ref: { codigo_generacion: string; numero_control: string } | null; usuario: string | null; sucursal_id: string; created_at: string;
};
const TIPO: Record<Mov["tipo"], string> = { entrada: "Entrada", salida: "Salida", ajuste: "Ajuste", venta: "Venta", anulacion: "Devolución por anulación" };
const num = (n: number) => n.toLocaleString("es-SV", { maximumFractionDigits: 4 });
const fecha = (iso: string) => new Date(iso).toLocaleString("es-SV", { timeZone: "America/El_Salvador", day: "2-digit", month: "short", year: "numeric", hour: "2-digit", minute: "2-digit" });

export default async function ProductoInventario({ params, searchParams }: { params: Promise<{ id: string }>; searchParams: Promise<{ page?: string }> }) {
  const { id } = await params;
  if (!/^[a-f0-9]{24}$/.test(id)) notFound();
  const sp = await searchParams;
  const pagina = /^\d{1,4}$/.test(sp.page ?? "") ? sp.page! : "1";
  const [me, k, sucursales] = await Promise.all([
    apiGet<Me>("me"), apiGet<Page<Mov> & { item: ItemGuardado }>(`inventario/${id}/movimientos?page=${pagina}`), apiGet<Sucursal[]>("sucursales"),
  ]);
  if (!me.company?.modo_inventario) redirect("/empresa");
  const item = k.item;
  const activas = sucursales.filter((s) => s.activo);
  const nombre = Object.fromEntries(sucursales.map((s) => [s.id, s.nombre]));
  const editable = puedeEmitir(me.role);

  return (
    <>
      <div>
        <Link href="/inventario" className="text-sm text-text-tertiary hover:text-text-primary">← Inventario</Link>
        <h1 className="h1 mt-1">{item.descripcion}</h1>
        {item.codigo && <p className="font-mono text-sm text-text-tertiary">{item.codigo}</p>}
        {!item.controla_stock && <p className="text-sm text-amber-700 dark:text-amber-300">Este producto no controla existencias: actívelo en <Link href="/items" className="underline">Productos y servicios</Link>.</p>}
      </div>

      <div className="grid gap-4 lg:grid-cols-[16rem_1fr]">
        <section className="card"><FotoProducto itemId={item.id} tieneFoto={!!item.tiene_foto} editable={editable} descripcion={item.descripcion} /></section>
        <div className="space-y-4">
          <section className="card space-y-2">
            <h2 className="font-medium text-text-primary">Existencias</h2>
            <table className="w-full text-sm"><tbody>
              {activas.map((s) => {
                const n = item.stock?.[s.id] ?? 0;
                return <tr key={s.id}><td className="py-1">{s.nombre}</td>
                  <td className={`text-right tabular-nums ${n < 0 ? "font-semibold text-red-600 dark:text-red-400" : n <= (item.stock_minimo ?? 0) ? "text-amber-700 dark:text-amber-300" : ""}`}>{num(n)}</td></tr>;
              })}
            </tbody></table>
            {item.stock_minimo != null && <p className="text-xs text-text-tertiary">Mínimo: {num(item.stock_minimo)}</p>}
          </section>
          {editable && item.controla_stock && (
            <section className="card space-y-3"><h2 className="font-medium text-text-primary">Registrar movimiento</h2>
              <MovimientoStock itemId={item.id} sucursales={activas.map((s) => ({ id: s.id, nombre: s.nombre }))} /></section>
          )}
        </div>
      </div>

      <section className="card space-y-2">
        <h2 className="font-medium text-text-primary">Movimientos (kardex)</h2>
        <div className="overflow-x-auto">
          <table className="table">
            <thead><tr><th>Fecha</th><th>Movimiento</th><th>Sucursal</th><th>Motivo / documento</th><th className="text-right">Cantidad</th><th className="text-right">Existencia</th></tr></thead>
            <tbody>
              {k.data.map((m) => (
                <tr key={m.id}>
                  <td className="whitespace-nowrap text-xs">{fecha(m.created_at)}</td>
                  <td>{TIPO[m.tipo] ?? m.tipo}<span className="block text-xs text-text-tertiary">{m.usuario ?? ""}</span></td>
                  <td className="text-xs">{nombre[m.sucursal_id] ?? "—"}</td>
                  <td className="text-sm">{m.ref ? <Link href={`/dtes/${encodeURIComponent(m.ref.codigo_generacion)}`} className="font-mono text-xs break-all text-brand-600 hover:underline dark:text-brand-300">{m.ref.numero_control}</Link> : m.motivo}</td>
                  <td className={`text-right tabular-nums ${m.cantidad < 0 ? "text-red-600 dark:text-red-400" : "text-green-700 dark:text-green-400"}`}>{m.cantidad > 0 ? "+" : ""}{num(m.cantidad)}</td>
                  <td className="text-right tabular-nums">{num(m.saldo)}</td>
                </tr>
              ))}
              {!k.data.length && <tr><td colSpan={6} className="text-text-tertiary">Sin movimientos todavía.</td></tr>}
            </tbody>
          </table>
        </div>
        {k.last_page > 1 && (
          <div className="flex justify-end gap-2 text-sm">
            {k.current_page > 1 && <Link className="btn-ghost" href={`/inventario/${id}?page=${k.current_page - 1}`}>Anterior</Link>}
            <span className="self-center">Página {k.current_page} de {k.last_page}</span>
            {k.current_page < k.last_page && <Link className="btn-ghost" href={`/inventario/${id}?page=${k.current_page + 1}`}>Siguiente</Link>}
          </div>
        )}
      </section>
    </>
  );
}
