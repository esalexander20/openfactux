import DteTable, { Estado } from "@/components/DteTable";
import EmptyState from "@/components/EmptyState";
import { Card } from "@/components/tailgrids/core/card";
import { apiGet, DteRow, Me, Page, Resumen, Sucursal } from "@/lib/api-server";
import { TIPOS_DTE } from "@/lib/dte";
import { puedeEmitir } from "@/lib/roles";
import Link from "next/link";

const usd = (n: number) => n.toLocaleString("es-SV", { style: "currency", currency: "USD" });
const mesActual = () => new Date().toLocaleDateString("es-SV", { month: "long", year: "numeric", timeZone: "America/El_Salvador" });

function Stat({ label, value, tone = "text-text-primary", hint }: { label: string; value: React.ReactNode; tone?: string; hint?: string }) {
  return (
    <Card className="p-5">
      <p className="text-sm text-text-tertiary">{label}</p>
      <p className={`mt-2 text-3xl font-semibold ${tone}`}>{value}</p>
      {hint && <p className="mt-1 text-xs text-text-tertiary">{hint}</p>}
    </Card>
  );
}

export default async function Dashboard() {
  const [me, r, recientes] = await Promise.all([apiGet<Me>("me"), apiGet<Resumen>("dtes/resumen"), apiGet<Page<DteRow>>("dtes")]);
  const freelance = me.company?.clasificacion === "freelance";
  const sucursales = freelance ? [] : await apiGet<Sucursal[]>("sucursales");
  const nombreSucursal = Object.fromEntries(sucursales.map((s) => [s.id, `${s.codEstableMH} · ${s.nombre}`]));
  const reemitibles = recientes.data.filter((d) => ["01", "03"].includes(d.tipo_dte) && d.estado === "PROCESADO").slice(0, 5);

  return (
    <>
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h1 className="h1">Hola, {me.name.split(" ")[0]}</h1>
          <p className="text-sm text-text-tertiary">Resumen de {mesActual()}</p>
        </div>
        {puedeEmitir(me.role) && <Link href="/emitir" className="btn">Emitir DTE</Link>}
      </div>

      <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <Stat label="Facturado este mes" value={usd(r.mes.facturado)} hint="Documentos aceptados por Hacienda" />
        <Stat label="Documentos con sello" value={r.mes.documentos} tone="text-green-600 dark:text-green-400" />
        {freelance
          ? <Stat label="Clientes guardados" value={r.clientes_activos} />
          : <Stat label="Rechazados" value={r.mes.rechazados} tone="text-red-600 dark:text-red-400" />}
        <Stat label="Pendientes de respuesta" value={r.mes.pendientes} tone="text-amber-600 dark:text-amber-400" />
      </div>

      {freelance ? (
        <div className="grid gap-6 lg:grid-cols-5">
          <Card className="p-5 lg:col-span-3">
            <h2 className="mb-1 text-lg font-semibold text-text-primary">Emitir de nuevo</h2>
            <p className="mb-4 text-sm text-text-tertiary">Repita una factura anterior: mismo cliente y detalle, solo ajuste el periodo.</p>
            {reemitibles.length === 0 ? (
              <EmptyState titulo="Aún no hay facturas" texto="Cuando Hacienda acepte su primera factura, aparecerá aquí para repetirla con un clic.">
                <Link href="/emitir" className="btn">Emitir mi primera factura</Link>
              </EmptyState>
            ) : (
              <ul className="divide-y divide-card-border">
                {reemitibles.map((d) => (
                  <li key={d.codigo_generacion} className="flex flex-wrap items-center justify-between gap-2 py-3">
                    <div>
                      <p className="text-sm font-medium text-text-primary">{TIPOS_DTE[d.tipo_dte]} · <span className="font-mono text-xs">{d.numero_control}</span></p>
                      <p className="text-xs text-text-tertiary">{new Date(d.fh_procesamiento ?? d.created_at).toLocaleDateString("es-SV")} <Estado estado={d.estado} /></p>
                    </div>
                    <Link href={`/emitir?desde=${encodeURIComponent(d.codigo_generacion)}`} className="btn-ghost">Emitir de nuevo</Link>
                  </li>
                ))}
              </ul>
            )}
          </Card>
          <Card className="p-5 lg:col-span-2">
            <div className="mb-4 flex items-center justify-between">
              <h2 className="text-lg font-semibold text-text-primary">Clientes frecuentes</h2>
              <Link href="/clientes" className="text-sm font-medium text-brand-500 hover:underline">Ver todos</Link>
            </div>
            {r.top_clientes.length === 0 ? <p className="text-sm text-text-tertiary">Sus clientes aparecerán aquí.</p> : (
              <ul className="space-y-3">
                {(r.top_clientes as (Resumen["top_clientes"][number] & { id: string })[]).map((c) => (
                  <li key={c.id} className="flex items-center justify-between gap-2">
                    <span className="truncate text-sm text-text-primary">{c.nombre} <span className="text-xs text-text-tertiary">· {c.usos} facturas</span></span>
                    <Link href={`/emitir?cliente=${c.id}`} className="text-sm font-medium text-brand-500 hover:underline">Facturar</Link>
                  </li>
                ))}
              </ul>
            )}
          </Card>
        </div>
      ) : (
        <div className="grid gap-6 lg:grid-cols-5">
          <Card className="p-5 lg:col-span-3">
            <div className="mb-4 flex items-center justify-between">
              <h2 className="text-lg font-semibold text-text-primary">Últimos documentos</h2>
              <Link href="/dtes" className="text-sm font-medium text-brand-500 hover:underline">Ver todos</Link>
            </div>
            <DteTable rows={recientes.data.slice(0, 8)} />
          </Card>
          <Card className="p-5 lg:col-span-2">
            <h2 className="mb-4 text-lg font-semibold text-text-primary">Facturado por sucursal</h2>
            {r.por_sucursal.length === 0 ? <p className="text-sm text-text-tertiary">Sin documentos con sello este mes.</p> : (
              <table className="table">
                <thead><tr><th>Sucursal</th><th className="text-right">Docs</th><th className="text-right">Total</th></tr></thead>
                <tbody>
                  {r.por_sucursal.map((s) => (
                    <tr key={s.sucursal_id}><td>{nombreSucursal[s.sucursal_id] ?? s.sucursal_id}</td><td className="text-right">{s.documentos}</td><td className="text-right font-mono">{usd(s.facturado)}</td></tr>
                  ))}
                </tbody>
              </table>
            )}
          </Card>
        </div>
      )}
    </>
  );
}
