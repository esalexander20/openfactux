import { Cerrar, Imprimir, Movimiento } from "@/components/caja/CajaAcciones";
import { apiGet, Me, Sucursal } from "@/lib/api-server";
import { getCatalogos } from "@/lib/catalogos";
import { TIPOS_DTE } from "@/lib/dte";
import { puedeEmitir } from "@/lib/roles";
import Link from "next/link";
import { notFound } from "next/navigation";

export const metadata = { title: "Corte de caja" };

type Persona = { user_id: string; nombre: string };
type Resumen = {
  ventas_por_pago: Record<string, number>; total_ventas: number; compras_por_pago: Record<string, number>; total_compras: number;
  monto_inicial: number; entradas: number; salidas: number; efectivo_esperado: number; documentos: number; invalidados: number;
  efectivo_contado?: number; diferencia?: number;
  detalle: { codigo_generacion: string; numero_control: string; tipo_dte: string; estado: string; total: number; cuenta: boolean; pago: string | null; fecha: string }[];
};
type Turno = {
  id: string; punto_venta_id: string; estado: "ABIERTO" | "CERRADO"; abierto_por: Persona; abierto_en: string; monto_inicial: number;
  movimientos: { tipo: "entrada" | "salida"; monto: number; motivo: string; usuario: string; fecha: string }[];
  cerrado_por?: Persona; cerrado_en?: string; observaciones?: string | null; resumen: Resumen;
};
const money = (n?: number) => (n ?? 0).toLocaleString("es-SV", { style: "currency", currency: "USD" });
const fecha = (iso?: string) => (iso ? new Date(iso).toLocaleString("es-SV", { timeZone: "America/El_Salvador", day: "2-digit", month: "short", year: "numeric", hour: "2-digit", minute: "2-digit" }) : "—");

export default async function TurnoPage({ params }: { params: Promise<{ id: string }> }) {
  const { id } = await params;
  if (!/^[a-f0-9]{24}$/.test(id)) notFound();
  const [t, me, sucursales, cat] = await Promise.all([apiGet<Turno>(`turnos/${id}`), apiGet<Me>("me"), apiGet<Sucursal[]>("sucursales"), getCatalogos("CAT-017")]);
  const pago = (c: string) => (c === "credito" ? "Al crédito / sin forma de pago" : cat["CAT-017"].items.find((i) => i.codigo === c)?.valor ?? c);
  const s = sucursales.find((x) => (x.puntos_venta ?? []).some((p) => p.id === t.punto_venta_id));
  const pv = s?.puntos_venta?.find((p) => p.id === t.punto_venta_id);
  const r = t.resumen;
  const abierta = t.estado === "ABIERTO";
  const filas = (o: Record<string, number>) => Object.entries(o ?? {}).sort(([a], [b]) => a.localeCompare(b));
  const dif = r.diferencia ?? 0;

  return (
    <>
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <Link href="/caja" className="text-sm text-text-tertiary hover:text-text-primary print:hidden">← Caja</Link>
          <h1 className="h1 mt-1">{abierta ? "Caja abierta" : "Corte de caja"}</h1>
          <p className="text-sm text-text-secondary">{s && pv ? `${s.codEstableMH}${pv.codPuntoVentaMH} · ${s.nombre} / ${pv.nombre}` : ""}</p>
          <p className="text-sm text-text-tertiary">Abrió {t.abierto_por.nombre} · {fecha(t.abierto_en)}{t.cerrado_en ? ` — Cerró ${t.cerrado_por?.nombre} · ${fecha(t.cerrado_en)}` : ""}</p>
        </div>
        {!abierta && <Imprimir />}
      </div>

      <div className="grid gap-4 lg:grid-cols-2">
        <section className="card space-y-2">
          <h2 className="font-medium text-text-primary">Ventas por forma de pago</h2>
          <table className="w-full text-sm"><tbody>
            {filas(r.ventas_por_pago).map(([c, v]) => <tr key={c}><td className="py-1">{pago(c)}</td><td className="text-right tabular-nums">{money(v)}</td></tr>)}
            {!filas(r.ventas_por_pago).length && <tr><td className="py-1 text-text-tertiary">Sin ventas todavía.</td></tr>}
            <tr className="border-t border-card-border font-semibold"><td className="py-1">Total vendido ({r.documentos} documentos)</td><td className="text-right tabular-nums">{money(r.total_ventas)}</td></tr>
          </tbody></table>
          {r.total_compras > 0 && <p className="text-sm text-text-secondary">Compras a sujetos excluidos: {filas(r.compras_por_pago).map(([c, v]) => `${pago(c)} ${money(v)}`).join(" · ")}</p>}
          {r.invalidados > 0 && <p className="text-xs text-text-tertiary">{r.invalidados} documento(s) invalidado(s) no se cuentan.</p>}
        </section>

        <section className="card space-y-2">
          <h2 className="font-medium text-text-primary">Efectivo</h2>
          <table className="w-full text-sm"><tbody>
            <tr><td className="py-1">Efectivo inicial</td><td className="text-right tabular-nums">{money(r.monto_inicial)}</td></tr>
            <tr><td className="py-1">+ Ventas en efectivo</td><td className="text-right tabular-nums">{money(r.ventas_por_pago?.["01"])}</td></tr>
            <tr><td className="py-1">+ Entradas</td><td className="text-right tabular-nums">{money(r.entradas)}</td></tr>
            <tr><td className="py-1">− Salidas</td><td className="text-right tabular-nums">{money(r.salidas)}</td></tr>
            {(r.compras_por_pago?.["01"] ?? 0) > 0 && <tr><td className="py-1">− Compras pagadas en efectivo</td><td className="text-right tabular-nums">{money(r.compras_por_pago["01"])}</td></tr>}
            <tr className="border-t border-card-border font-semibold"><td className="py-1">Efectivo esperado</td><td className="text-right tabular-nums">{money(r.efectivo_esperado)}</td></tr>
            {!abierta && <>
              <tr><td className="py-1">Efectivo contado</td><td className="text-right tabular-nums">{money(r.efectivo_contado)}</td></tr>
              <tr className={`font-semibold ${dif === 0 ? "text-green-700 dark:text-green-400" : "text-red-600 dark:text-red-400"}`}>
                <td className="py-1">Diferencia {dif > 0 ? "(sobrante)" : dif < 0 ? "(faltante)" : ""}</td>
                <td className="text-right tabular-nums">{dif > 0 ? "+" : ""}{money(dif)}</td></tr>
            </>}
          </tbody></table>
          {t.observaciones && <p className="text-sm text-text-secondary">Observaciones: {t.observaciones}</p>}
        </section>
      </div>

      {abierta && puedeEmitir(me.role) && (
        <div className="grid gap-4 lg:grid-cols-2 print:hidden">
          <section className="card space-y-3"><h2 className="font-medium text-text-primary">Entrada o salida de efectivo</h2><Movimiento turnoId={t.id} /></section>
          <section className="card space-y-3"><h2 className="font-medium text-text-primary">Cerrar caja</h2><Cerrar turnoId={t.id} esperado={r.efectivo_esperado} /></section>
        </div>
      )}

      {t.movimientos.length > 0 && (
        <section className="card space-y-2">
          <h2 className="font-medium text-text-primary">Movimientos de efectivo</h2>
          <div className="overflow-x-auto"><table className="table"><tbody>
            {t.movimientos.map((m, i) => (
              <tr key={i}><td className="whitespace-nowrap text-xs">{fecha(m.fecha)}</td><td>{m.tipo === "entrada" ? "Entrada" : "Salida"}</td><td>{m.motivo}</td>
                <td className="text-xs text-text-tertiary">{m.usuario}</td><td className="text-right tabular-nums">{m.tipo === "salida" ? "−" : "+"}{money(m.monto)}</td></tr>
            ))}
          </tbody></table></div>
        </section>
      )}

      <section className="card space-y-2">
        <h2 className="font-medium text-text-primary">Documentos del turno</h2>
        <div className="overflow-x-auto">
          <table className="table">
            <thead><tr><th>Hora</th><th>Documento</th><th>Forma de pago</th><th>Estado</th><th className="text-right">Total</th></tr></thead>
            <tbody>
              {r.detalle.map((d) => (
                <tr key={d.codigo_generacion} className={d.cuenta ? "" : "text-text-tertiary line-through"}>
                  <td className="whitespace-nowrap text-xs">{fecha(d.fecha)}</td>
                  <td><Link href={`/dtes/${encodeURIComponent(d.codigo_generacion)}`} className="hover:underline">{TIPOS_DTE[d.tipo_dte] ?? d.tipo_dte}</Link>
                    <span className="block font-mono text-xs break-all">{d.numero_control}</span></td>
                  <td className="text-sm">{d.pago ? pago(d.pago) : "—"}</td>
                  <td className="text-xs">{d.estado}</td>
                  <td className="text-right tabular-nums">{money(d.total)}</td>
                </tr>
              ))}
              {!r.detalle.length && <tr><td colSpan={5} className="text-text-tertiary">Sin documentos en este turno.</td></tr>}
            </tbody>
          </table>
        </div>
      </section>
    </>
  );
}
