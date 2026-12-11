import { Estado } from "@/components/DteTable";
import EnviarCliente from "@/components/dtes/EnviarCliente";
import InvalidarDialog, { type Sugerencias } from "@/components/dtes/InvalidarDialog";
import { getCatalogos } from "@/lib/catalogos";
import { Card } from "@/components/tailgrids/core/card";
import { apiGet, Me } from "@/lib/api-server";
import { TIPOS_DTE } from "@/lib/dte";
import { puedeEmitir } from "@/lib/roles";
import Link from "next/link";
import { notFound } from "next/navigation";

type Detail = {
  codigo_generacion: string; numero_control: string; tipo_dte: string; version?: number; ambiente?: string; estado: string;
  fh_procesamiento: string; sello_recibido?: string | null; sello_recepcion?: string | null;
  codigo_msg?: string | null; descripcion_msg?: string | null; observaciones: string[] | null;
  documento: Record<string, any> | null; // eslint-disable-line @typescript-eslint/no-explicit-any
  invalidado?: boolean; invalidado_en?: string | null; demo?: boolean; simulado?: boolean; firma_simulada?: boolean; contingencia_id?: string | null; cotizacion_id?: string | null;
  entregable?: boolean; envios?: { correo: string; fecha: string }[];
  invalidacion: {
    permitida: boolean; vence: string | null; vencido: boolean; motivo_bloqueo: string | null; sugerencias: Sugerencias;
    evento: { codigo_generacion: string; estado: string; sello_recibido: string | null; fh_procesamiento: string | null; evento_json: { motivo?: { motivoAnulacion?: string | null } } } | null;
  };
};

const fecha = (iso: string, hora = false) => new Date(iso).toLocaleString("es-SV", {
  timeZone: "America/El_Salvador", day: "2-digit", month: "long", year: "numeric", ...(hora ? { hour: "2-digit", minute: "2-digit" } : {}),
});

export async function generateMetadata({ params }: { params: Promise<{ codigo: string }> }) {
  return { title: `Documento ${(await params).codigo.slice(0, 8)}` };
}

export default async function DteDetail({ params }: { params: Promise<{ codigo: string }> }) {
  const { codigo } = await params;
  if (!/^[A-Za-z0-9-]{1,64}$/.test(codigo)) notFound();
  const [d, me, cat] = await Promise.all([apiGet<Detail>(`dtes/${encodeURIComponent(codigo)}`), apiGet<Me>("me"), getCatalogos("CAT-022")]);
  const inv = d.invalidacion;
  const sello = d.sello_recibido ?? d.sello_recepcion;
  const pdf = `/api/proxy/dtes/${encodeURIComponent(d.codigo_generacion)}/pdf`;
  const emite = puedeEmitir(me.role);
  const procesado = d.estado === "PROCESADO" && !d.invalidado;
  const enContingencia = d.estado === "CONTINGENCIA" || d.estado === "ENVIADO_LOTE";
  const receptor = d.documento?.receptor ?? d.documento?.sujetoExcluido;
  const ultimoEnvio = d.envios?.at(-1);
  const total = d.documento?.resumen?.totalPagar;

  const filas: [string, React.ReactNode][] = [
    ["Estado", <Estado key="e" estado={d.invalidado ? "INVALIDADO" : d.estado} />],
    ["Tipo", `${TIPOS_DTE[d.tipo_dte] ?? d.tipo_dte}${d.version ? ` · versión ${d.version}` : ""}`],
    ["Ambiente", d.simulado ? `11 · Local simulado (no enviado a Hacienda)${d.firma_simulada ? " · firma simulada" : ""}` : d.ambiente === "01" ? "01 · Producción" : "00 · Pruebas"],
    ["Receptor", receptor?.nombre ?? "—"],
    ["Total", typeof total === "number" ? total.toLocaleString("es-SV", { style: "currency", currency: "USD" }) : "—"],
    ["Procesado", d.fh_procesamiento ? new Date(d.fh_procesamiento).toLocaleString("es-SV", { timeZone: "America/El_Salvador" }) : "—"],
    ["Código de generación", <span key="c" className="font-mono text-xs break-all">{d.codigo_generacion}</span>],
    ["Número de control", <span key="n" className="font-mono text-xs break-all">{d.numero_control}</span>],
    ["Sello de recepción", sello ? <span key="s" className="font-mono text-xs break-all">{sello}</span>
      : enContingencia ? <span key="s" className="text-amber-700 dark:text-amber-300">Pendiente: Hacienda lo asigna al transmitir la contingencia</span>
      : <span key="s" className="text-amber-700 dark:text-amber-300">Sin sello: el documento no tiene validez</span>],
    ...(d.cotizacion_id ? [["Cotización", <Link key="q" href={`/cotizaciones/${d.cotizacion_id}`} className="text-brand-600 hover:underline dark:text-brand-300">Facturación de una cotización · ver cotización</Link>] as [string, React.ReactNode]] : []),
    ...(d.contingencia_id ? [["Contingencia", <Link key="k" href="/contingencia" className="text-brand-500 hover:underline">Emitido en contingencia (modelo diferido) · ver contingencia</Link>] as [string, React.ReactNode]] : []),
    ...(ultimoEnvio ? [["Enviado al cliente", `${ultimoEnvio.correo} · ${fecha(ultimoEnvio.fecha, true)}${(d.envios?.length ?? 0) > 1 ? ` (${d.envios?.length} envíos)` : ""}`] as [string, React.ReactNode]] : []),
    ["Mensaje de Hacienda", d.codigo_msg ? `${d.codigo_msg} · ${d.descripcion_msg ?? ""}` : d.descripcion_msg ?? "—"],
  ];

  return (
    <>
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div className="min-w-0">
          <Link href="/dtes" className="text-sm text-text-tertiary hover:text-text-primary">← Documentos</Link>
          <h1 className="h1 mt-1 break-all">{TIPOS_DTE[d.tipo_dte] ?? "Documento"} <span className="font-mono text-base font-normal text-text-tertiary">{d.numero_control}</span></h1>
        </div>
        <div className="flex flex-wrap gap-2">
          {d.documento && <a href={pdf} download={`${d.codigo_generacion}.pdf`} className="btn-ghost h-10">Descargar PDF</a>}
          {d.entregable && (
            <a href={`/api/proxy/dtes/${encodeURIComponent(d.codigo_generacion)}/json`} download={`${d.codigo_generacion}.json`} className="btn-ghost h-10"
              title="Documento firmado con su sello de recepción: entréguelo al cliente junto con el PDF">Descargar JSON</a>
          )}
          {emite && d.entregable && <EnviarCliente codigo={d.codigo_generacion} correo={receptor?.correo ?? null} />}
          {emite && procesado && ["01", "03", "11", "14"].includes(d.tipo_dte) && (
            <Link href={`/emitir?desde=${encodeURIComponent(d.codigo_generacion)}`} className="btn-ghost h-10">Emitir de nuevo</Link>
          )}
          {emite && procesado && d.tipo_dte === "03" && (
            <>
              <Link href={`/emitir?nota=05&desde=${encodeURIComponent(d.codigo_generacion)}`} className="btn-ghost h-10">Nota de crédito</Link>
              <Link href={`/emitir?nota=06&desde=${encodeURIComponent(d.codigo_generacion)}`} className="btn-ghost h-10">Nota de débito</Link>
            </>
          )}
          {emite && inv.permitida && (
            <InvalidarDialog codigo={d.codigo_generacion} tipoDte={d.tipo_dte} numeroControl={d.numero_control} vence={inv.vence}
              sugerencias={inv.sugerencias} tiposDoc={cat["CAT-022"]?.items ?? []} />
          )}
        </div>
      </div>

      {d.invalidado && (
        <div role="status" className="rounded-xl border border-red-300 bg-red-50 p-4 text-sm text-red-900 dark:border-red-500/40 dark:bg-red-500/10 dark:text-red-100">
          <p className="font-semibold">Documento invalidado ante Hacienda{d.invalidado_en ? ` el ${fecha(d.invalidado_en, true)}` : ""}. Ya no tiene validez fiscal.</p>
          {inv.evento?.sello_recibido && <p className="mt-1">Sello del evento: <span className="font-mono text-xs break-all">{inv.evento.sello_recibido}</span></p>}
          {inv.evento?.evento_json?.motivo?.motivoAnulacion && <p className="mt-1">Motivo: {inv.evento.evento_json.motivo.motivoAnulacion}</p>}
        </div>
      )}

      {emite && procesado && inv.permitida && inv.vence && (
        <p className="text-sm text-text-tertiary">Puede invalidarse hasta el <b className="text-text-primary">{fecha(inv.vence)}</b>{d.demo ? " · documento de demostración: no se puede enviar a Hacienda" : ""}.</p>
      )}

      {emite && procesado && inv.vencido && (
        <div role="status" className="rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-500/40 dark:bg-amber-500/10 dark:text-amber-100">
          <p className="font-semibold">El plazo para invalidar venció{inv.vence ? ` el ${fecha(inv.vence)}` : ""}.</p>
          {d.tipo_dte === "03" ? (
            <>
              <p className="mt-1">Para anular total o parcialmente esta venta emita una <b>Nota de crédito</b> relacionada a este crédito fiscal.</p>
              <Link href={`/emitir?nota=05&total=1&desde=${encodeURIComponent(d.codigo_generacion)}`} className="btn mt-3">Emitir nota de crédito</Link>
            </>
          ) : (
            <p className="mt-1">
              El documento conserva su validez. Hacienda solo permite notas de crédito sobre un Comprobante de Crédito Fiscal,
              por lo que este tipo de documento ya no se puede anular desde la aplicación. Consulte a su contador el ajuste que corresponda.
            </p>
          )}
        </div>
      )}

      {emite && procesado && !inv.permitida && !inv.vencido && inv.motivo_bloqueo && (
        <p className="text-sm text-text-tertiary">No se puede invalidar: {inv.motivo_bloqueo}</p>
      )}

      {d.estado === "PENDIENTE" && (
        <p role="status" className="rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-500/40 dark:bg-amber-500/10 dark:text-amber-100">
          Hacienda no respondió. El documento firmado se conservó con el mismo código de generación; no lo emita de nuevo.
          {emite && <> Si la falla continúa (Hacienda o su internet), <Link href="/contingencia" className="font-semibold underline">active la contingencia</Link> para seguir emitiendo.</>}
        </p>
      )}

      {enContingencia && (
        <p role="status" className="rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-500/40 dark:bg-amber-500/10 dark:text-amber-100">
          {d.estado === "CONTINGENCIA"
            ? "Emitido en contingencia: está firmado y puede entregarlo al cliente. Se enviará a Hacienda cuando termine la contingencia y su evento sea aceptado; entonces recibirá el sello."
            : "Enviado a Hacienda en un lote de contingencia: esperando su respuesta. Actualice el estado desde Contingencia."}{" "}
          <Link href="/contingencia" className="font-semibold underline">Ver contingencia</Link>
        </p>
      )}

      <div className="grid gap-6 xl:grid-cols-[minmax(0,1fr)_22rem]">
        <Card className="overflow-hidden p-0">
          {d.documento ? (
            <iframe src={pdf} title={`Representación gráfica del documento ${d.numero_control}`} className="h-[78vh] min-h-[32rem] w-full bg-white" />
          ) : (
            <p className="p-6 text-sm text-text-tertiary">Este documento no tiene contenido para mostrar.</p>
          )}
        </Card>

        <div className="space-y-6">
          <Card className="p-5">
            <dl className="space-y-3">
              {filas.map(([k, v]) => (
                <div key={k}><dt className="label">{k}</dt><dd className="text-sm text-text-primary">{v}</dd></div>
              ))}
            </dl>
          </Card>
          {!!d.observaciones?.length && (
            <Card className="p-5">
              <p className="mb-2 font-medium text-text-primary">Observaciones de Hacienda</p>
              <ul className="list-disc space-y-1 pl-5 text-sm text-text-secondary">{d.observaciones.map((o) => <li key={o}>{o}</li>)}</ul>
            </Card>
          )}
        </div>
      </div>

      {d.documento && (
        <details className="card">
          <summary className="cursor-pointer text-sm font-medium text-text-primary">Datos técnicos (JSON del DTE)</summary>
          <pre className="mt-3 max-h-[32rem] overflow-auto rounded-lg bg-slate-900 p-4 text-xs text-slate-100">{JSON.stringify(d.documento, null, 2)}</pre>
        </details>
      )}
    </>
  );
}
