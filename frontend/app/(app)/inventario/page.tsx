import { apiGet, ItemGuardado, Me, Sucursal } from "@/lib/api-server";
import Link from "next/link";
import { redirect } from "next/navigation";

export const metadata = { title: "Inventario" };

const num = (n: number) => n.toLocaleString("es-SV", { maximumFractionDigits: 4 });

export default async function InventarioPage({ searchParams }: { searchParams: Promise<{ q?: string; sucursal_id?: string; bajo?: string }> }) {
  const sp = await searchParams;
  const me = await apiGet<Me>("me");
  if (!me.company?.modo_inventario) redirect("/empresa"); // optional module
  const qs = new URLSearchParams();
  if (sp.q) qs.set("q", sp.q.slice(0, 50));
  if (sp.sucursal_id && /^[a-f0-9]{24}$/.test(sp.sucursal_id)) qs.set("sucursal_id", sp.sucursal_id);
  if (sp.bajo === "1") qs.set("bajo", "1");
  const [items, sucursales] = await Promise.all([apiGet<ItemGuardado[]>(`inventario?${qs}`), apiGet<Sucursal[]>("sucursales")]);
  const activas = sucursales.filter((s) => s.activo);
  const columnas = qs.get("sucursal_id") ? activas.filter((s) => s.id === qs.get("sucursal_id")) : activas;

  return (
    <>
      <div>
        <h1 className="h1">Inventario</h1>
        <p className="text-sm text-text-tertiary">Existencias por sucursal. Bajan al vender (por el código del producto) y vuelven al invalidar. Para controlar un producto, márquelo en <Link href="/items" className="underline">Productos y servicios</Link>.</p>
      </div>
      <form className="card grid gap-3 sm:grid-cols-4">
        <label className="sm:col-span-2"><span className="label">Buscar (descripción o código)</span>
          <input name="q" defaultValue={sp.q} maxLength={50} className="input" placeholder="Escanee o escriba" /></label>
        {activas.length > 1 && (
          <label><span className="label">Sucursal</span>
            <select name="sucursal_id" defaultValue={qs.get("sucursal_id") ?? ""} className="input">
              <option value="">Todas</option>{activas.map((s) => <option key={s.id} value={s.id}>{s.nombre}</option>)}
            </select></label>
        )}
        <div className="flex items-end gap-3">
          <label className="flex items-center gap-2 pb-2 text-sm"><input type="checkbox" name="bajo" value="1" defaultChecked={sp.bajo === "1"} className="size-4" /> Solo bajo el mínimo</label>
          <button className="btn ml-auto">Filtrar</button>
        </div>
      </form>
      <section className="card">
        <div className="overflow-x-auto">
          <table className="table">
            <thead><tr><th className="w-14" /><th>Producto</th>{columnas.map((s) => <th key={s.id} className="text-right">{s.nombre}</th>)}<th className="text-right">Mínimo</th></tr></thead>
            <tbody>
              {items.map((i) => (
                <tr key={i.id}>
                  <td>
                    {i.tiene_foto
                      // eslint-disable-next-line @next/next/no-img-element -- private image behind the session proxy
                      ? <img src={`/api/proxy/items/${i.id}/foto`} alt="" className="size-10 rounded-md object-cover" loading="lazy" />
                      : <div className="size-10 rounded-md bg-background-gray-primary" />}
                  </td>
                  <td><Link href={`/inventario/${i.id}`} className="font-medium text-brand-600 hover:underline dark:text-brand-300">{i.descripcion}</Link>
                    {i.codigo && <span className="block font-mono text-xs text-text-tertiary">{i.codigo}</span>}</td>
                  {columnas.map((s) => {
                    const n = i.stock?.[s.id] ?? 0;
                    const bajo = n <= (i.stock_minimo ?? 0);
                    return <td key={s.id} className={`text-right tabular-nums ${n < 0 ? "font-semibold text-red-600 dark:text-red-400" : bajo ? "text-amber-700 dark:text-amber-300" : ""}`}
                      title={n < 0 ? "Negativo: se vendió más de lo registrado; haga un ajuste" : bajo ? "En o bajo el mínimo" : undefined}>{num(n)}</td>;
                  })}
                  <td className="text-right tabular-nums text-text-tertiary">{i.stock_minimo != null ? num(i.stock_minimo) : "—"}</td>
                </tr>
              ))}
              {!items.length && <tr><td colSpan={columnas.length + 3} className="text-text-tertiary">
                {sp.q || sp.bajo ? "Nada con estos filtros." : <>Todavía no hay productos con control de existencias. Márquelos en <Link href="/items" className="underline">Productos y servicios</Link> («Controlar existencias»).</>}
              </td></tr>}
            </tbody>
          </table>
        </div>
      </section>
    </>
  );
}
