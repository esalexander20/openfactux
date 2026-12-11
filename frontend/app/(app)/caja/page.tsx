import { AbrirCaja } from "@/components/caja/CajaAcciones";
import { apiGet, Me, Page, Sucursal } from "@/lib/api-server";
import { puedeEmitir } from "@/lib/roles";
import Link from "next/link";
import { redirect } from "next/navigation";

export const metadata = { title: "Caja" };

type Persona = { user_id: string; nombre: string };
type TurnoFila = {
  id: string; punto_venta_id: string; estado: "ABIERTO" | "CERRADO"; abierto_por: Persona; abierto_en: string; monto_inicial: number;
  cerrado_por?: Persona; cerrado_en?: string; efectivo_contado?: number; corte?: { total_ventas: number; efectivo_esperado: number; diferencia: number };
};
const money = (n?: number) => (n ?? 0).toLocaleString("es-SV", { style: "currency", currency: "USD" });
const fecha = (iso?: string) => (iso ? new Date(iso).toLocaleString("es-SV", { timeZone: "America/El_Salvador", day: "2-digit", month: "short", hour: "2-digit", minute: "2-digit" }) : "—");

export default async function CajaPage({ searchParams }: { searchParams: Promise<{ page?: string }> }) {
  const sp = await searchParams;
  const pagina = /^\d{1,4}$/.test(sp.page ?? "") ? sp.page! : "1";
  const [me, sucursales, abiertos, historial] = await Promise.all([
    apiGet<Me>("me"), apiGet<Sucursal[]>("sucursales"),
    apiGet<Page<TurnoFila>>("turnos?estado=ABIERTO"), apiGet<Page<TurnoFila>>(`turnos?estado=CERRADO&page=${pagina}`),
  ]);
  const puntos = sucursales.filter((s) => s.activo).flatMap((s) =>
    (s.puntos_venta ?? []).filter((p) => p.activo).map((p) => ({ id: p.id, label: `${s.codEstableMH}${p.codPuntoVentaMH} · ${s.nombre} / ${p.nombre}` })),
  );
  const nombre = Object.fromEntries(puntos.map((p) => [p.id, p.label]));
  if (!me.company?.modo_caja) redirect("/empresa"); // optional module
  const opera = puedeEmitir(me.role);

  return (
    <>
      <div>
        <h1 className="h1">Caja</h1>
        <p className="text-sm text-text-tertiary">Abra la caja con el efectivo inicial y ciérrela al final del turno: el corte compara el efectivo esperado con el contado. Las ventas son los documentos emitidos en ese punto de venta mientras la caja estuvo abierta.</p>
      </div>

      <section className="grid gap-4 md:grid-cols-2">
        {puntos.map((p) => {
          const t = abiertos.data.find((x) => x.punto_venta_id === p.id);
          return (
            <div key={p.id} className="card space-y-3">
              <div className="flex items-start justify-between gap-2">
                <h2 className="font-medium text-text-primary">{p.label}</h2>
                <span className={`rounded-full px-2 py-0.5 text-xs font-semibold ${t ? "bg-green-100 text-green-800 dark:bg-green-500/15 dark:text-green-300" : "bg-background-gray-primary text-text-tertiary"}`}>{t ? "ABIERTA" : "CERRADA"}</span>
              </div>
              {t ? (
                <>
                  <p className="text-sm text-text-secondary">Abierta por <b>{t.abierto_por.nombre}</b> el {fecha(t.abierto_en)} con {money(t.monto_inicial)}.</p>
                  <Link href={`/caja/${t.id}`} className="btn h-10">Ver caja y cerrar</Link>
                </>
              ) : opera ? <AbrirCaja puntoVentaId={p.id} /> : <p className="text-sm text-text-tertiary">Sin turno abierto.</p>}
            </div>
          );
        })}
        {!puntos.length && <p className="card text-sm">Configure al menos una <Link className="underline" href="/sucursales">sucursal con punto de venta</Link>.</p>}
      </section>

      <section className="card space-y-3">
        <h2 className="font-medium text-text-primary">Cortes anteriores</h2>
        <div className="overflow-x-auto">
          <table className="table">
            <thead><tr><th>Cierre</th><th>Punto de venta</th><th>Cerró</th><th className="text-right">Ventas</th><th className="text-right">Esperado</th><th className="text-right">Contado</th><th className="text-right">Diferencia</th></tr></thead>
            <tbody>
              {historial.data.map((t) => {
                const dif = t.corte?.diferencia ?? 0;
                return (
                  <tr key={t.id}>
                    <td className="whitespace-nowrap text-xs"><Link href={`/caja/${t.id}`} className="text-brand-600 hover:underline dark:text-brand-300">{fecha(t.cerrado_en)}</Link></td>
                    <td className="text-xs">{nombre[t.punto_venta_id] ?? "—"}</td>
                    <td>{t.cerrado_por?.nombre ?? "—"}</td>
                    <td className="text-right tabular-nums">{money(t.corte?.total_ventas)}</td>
                    <td className="text-right tabular-nums">{money(t.corte?.efectivo_esperado)}</td>
                    <td className="text-right tabular-nums">{money(t.efectivo_contado)}</td>
                    <td className={`text-right font-medium tabular-nums ${dif === 0 ? "text-green-700 dark:text-green-400" : "text-red-600 dark:text-red-400"}`}>{dif > 0 ? "+" : ""}{money(dif)}</td>
                  </tr>
                );
              })}
              {!historial.data.length && <tr><td colSpan={7} className="text-text-tertiary">Todavía no hay cortes.</td></tr>}
            </tbody>
          </table>
        </div>
        {historial.last_page > 1 && (
          <div className="flex justify-end gap-2 text-sm">
            {historial.current_page > 1 && <Link className="btn-ghost" href={`/caja?page=${historial.current_page - 1}`}>Anterior</Link>}
            <span className="self-center">Página {historial.current_page} de {historial.last_page}</span>
            {historial.current_page < historial.last_page && <Link className="btn-ghost" href={`/caja?page=${historial.current_page + 1}`}>Siguiente</Link>}
          </div>
        )}
      </section>
    </>
  );
}
