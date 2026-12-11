"use client";

import { Estado } from "@/components/DteTable";
import type { Contingencia } from "@/lib/api-server";
import type { CatItem } from "@/lib/catalogos";
import { api, type ApiError } from "@/lib/client";
import { TIPOS_DTE } from "@/lib/dte";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { useState } from "react";

type Punto = { id: string; label: string };

const fecha = (iso?: string | null) =>
  iso ? new Date(iso).toLocaleString("es-SV", { timeZone: "America/El_Salvador", dateStyle: "medium", timeStyle: "short" }) : "—";
/** Now in El Salvador (UTC−6, no DST) as "YYYY-MM-DDTHH:mm", for datetime-local inputs. */
const ahoraSV = () => new Date(Date.now() - 6 * 3600e3).toISOString().slice(0, 16);
/** datetime-local value (El Salvador time) → ISO with offset, so the server never reads it as UTC. */
const conZona = (v: FormDataEntryValue | null) => (typeof v === "string" && v ? `${v}:00-06:00` : null);

/** Message + field errors (validation object) or Hacienda/schema errors (list of {path, message}). */
function texto(e: unknown): string {
  const a = e as Omit<ApiError, "errors"> & { errors?: unknown };
  const det = Array.isArray(a.errors)
    ? (a.errors as { path: string; message: string }[]).map((x) => `${x.path}: ${x.message}`)
    : Object.values((a.errors ?? {}) as Record<string, string[]>).flat();
  return [a.message, ...det].filter((x, i, all) => x && all.indexOf(x) === i).join(" ");
}

const PASOS = ["Activa: emitiendo sin conexión", "Terminada: enviar evento (24 h)", "Evento aceptado: enviar documentos (72 h)", "Completada"];
const PASO: Record<Contingencia["estado"], number> = { ACTIVA: 0, CERRADA: 1, EVENTO_ACEPTADO: 2, COMPLETADA: 3 };
const caja = {
  aviso: "rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-500/40 dark:bg-amber-500/10 dark:text-amber-100",
  mal: "rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-700 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-300",
  bien: "rounded-lg border border-green-200 bg-green-50 p-3 text-sm text-green-800 dark:border-green-500/30 dark:bg-green-500/10 dark:text-green-200",
};

export default function ContingenciaPanel({ abiertas, historial, puntos, tipos, tiposDoc, puedeGestionar, local }: {
  abiertas: Contingencia[]; historial: Contingencia[]; puntos: Punto[]; tipos: CatItem[]; tiposDoc: CatItem[]; puedeGestionar: boolean; local: boolean;
}) {
  const libres = puntos.filter((p) => !abiertas.some((k) => k.estado === "ACTIVA" && k.punto_venta_id === p.id));

  return (
    <div className="space-y-6">
      {abiertas.map((k) => <Tarjeta key={k.id} k={k} tiposDoc={tiposDoc} puedeGestionar={puedeGestionar} />)}

      {puedeGestionar && libres.length > 0 && (abiertas.length ? (
        <details className="card">
          <summary className="cursor-pointer font-semibold text-text-primary">Activar contingencia en otro punto de venta</summary>
          <div className="mt-4"><Activar puntos={libres} tipos={tipos} local={local} /></div>
        </details>
      ) : (
        <section className="card space-y-4" aria-labelledby="activar">
          <h2 id="activar" className="text-base font-semibold text-text-primary">Activar contingencia</h2>
          <Activar puntos={libres} tipos={tipos} local={local} />
        </section>
      ))}
      {!puedeGestionar && !abiertas.length && <p className="card text-sm text-text-tertiary">No hay contingencias abiertas. Solo los roles Administrador y Emisor pueden activarlas.</p>}

      {historial.length > 0 && (
        <section className="card space-y-3" aria-labelledby="historial">
          <h2 id="historial" className="text-base font-semibold text-text-primary">Contingencias anteriores</h2>
          <div className="overflow-x-auto">
            <table className="w-full text-left text-sm">
              <thead className="text-xs text-text-tertiary"><tr><th className="py-2 pr-4 font-medium">Periodo</th><th className="pr-4 font-medium">Causa</th><th className="pr-4 font-medium">Punto de venta</th><th className="font-medium">Documentos</th></tr></thead>
              <tbody>{historial.map((k) => (
                <tr key={k.id} className="border-t border-card-border">
                  <td className="py-2 pr-4 whitespace-nowrap">{fecha(k.inicio)} – {fecha(k.fin)}</td>
                  <td className="pr-4">{k.tipo_texto}{k.simulado ? " · simulada" : ""}</td>
                  <td className="pr-4">{k.punto_venta ?? "—"}</td>
                  <td>{k.documentos_total}</td>
                </tr>
              ))}</tbody>
            </table>
          </div>
        </section>
      )}
    </div>
  );
}

function Activar({ puntos, tipos, local }: { puntos: Punto[]; tipos: CatItem[]; local: boolean }) {
  const router = useRouter();
  const [tipo, setTipo] = useState("3");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");

  async function enviar(e: React.FormEvent<HTMLFormElement>) {
    e.preventDefault();
    const f = new FormData(e.currentTarget);
    setBusy(true);
    setError("");
    try {
      await api("contingencias", "POST", {
        punto_venta_id: f.get("punto_venta_id"), tipo: Number(tipo),
        motivo: String(f.get("motivo") ?? "").trim() || null, inicio: conZona(f.get("inicio")),
      });
      router.refresh();
    } catch (err) {
      setError(texto(err));
    } finally {
      setBusy(false);
    }
  }

  return (
    <form onSubmit={enviar} className="space-y-4">
      {local && <p className="rounded-lg border border-violet-200 bg-violet-50 p-3 text-sm text-violet-900 dark:border-violet-500/30 dark:bg-violet-500/10 dark:text-violet-200">Modo local (11): la contingencia también es simulada; nada irá a Hacienda.</p>}
      {puntos.length === 1 ? (
        <p className="text-sm text-text-secondary"><input type="hidden" name="punto_venta_id" value={puntos[0].id} />Punto de venta: <b>{puntos[0].label}</b></p>
      ) : (
        <label className="block max-w-md"><span className="label">Punto de venta</span>
          <select name="punto_venta_id" required className="input">{puntos.map((p) => <option key={p.id} value={p.id}>{p.label}</option>)}</select></label>
      )}
      <fieldset>
        <legend className="label">¿Qué falló?</legend>
        <div className="grid gap-2 sm:grid-cols-2">
          {tipos.map((t) => (
            <label key={t.codigo} className={`flex cursor-pointer gap-2 rounded-lg border p-3 text-sm ${tipo === t.codigo ? "border-brand-500 bg-brand-500/5" : "border-card-border"}`}>
              <input type="radio" name="tipo" value={t.codigo} checked={tipo === t.codigo} onChange={() => setTipo(t.codigo)} className="mt-0.5" />
              <span className="text-text-primary">{t.valor.replace(/\s*\(deber.*$/, "")}</span>
            </label>
          ))}
        </div>
      </fieldset>
      <div className="grid gap-3 sm:grid-cols-2">
        <label className="block"><span className="label">Motivo {tipo === "5" ? "" : "(opcional)"}</span>
          <textarea name="motivo" className="input min-h-11" rows={2} maxLength={500} required={tipo === "5"} placeholder="Ej.: corte de energía en el local" /></label>
        <label className="block"><span className="label">Inicio de la falla (opcional)</span>
          <input type="datetime-local" name="inicio" className="input" max={ahoraSV()} />
          <span className="mt-1 block text-xs text-text-tertiary">Por defecto, ahora. Indique la hora real si la falla empezó antes.</span></label>
      </div>
      {error && <p role="alert" className={caja.mal}>{error}</p>}
      <button className="btn h-11" disabled={busy}>{busy ? "Activando…" : "Activar contingencia"}</button>
    </form>
  );
}

function Tarjeta({ k, tiposDoc, puedeGestionar }: { k: Contingencia; tiposDoc: CatItem[]; puedeGestionar: boolean }) {
  const router = useRouter();
  const [busy, setBusy] = useState("");
  const [error, setError] = useState("");
  const [aviso, setAviso] = useState("");
  const docs = k.documentos ?? [];
  const cuenta = (e: string) => k.documentos_por_estado?.[e] ?? 0;
  const r = k.responsable_sugerido;

  async function accion(nombre: string, path: string, body?: unknown, alTerminar?: (res: Record<string, unknown>) => string) {
    setBusy(nombre);
    setError("");
    setAviso("");
    try {
      const res = await api<Record<string, unknown>>(`contingencias/${k.id}/${path}`, "POST", body ?? {});
      if (alTerminar) setAviso(alTerminar(res));
      router.refresh();
    } catch (err) {
      setError(texto(err));
      router.refresh(); // e.g. a rejected event is stored and shown
    } finally {
      setBusy("");
    }
  }

  function responsable(form: HTMLFormElement) {
    const f = new FormData(form);
    return { nombreResponsable: f.get("nombreResponsable"), tipoDocResponsable: f.get("tipoDocResponsable"), numeroDocResponsable: f.get("numeroDocResponsable") };
  }

  return (
    <section className="card space-y-4" aria-labelledby={`k-${k.id}`}>
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div className="min-w-0">
          <h2 id={`k-${k.id}`} className="text-base font-semibold text-text-primary">Contingencia · {k.punto_venta ?? "punto de venta"}</h2>
          <p className="text-sm text-text-secondary">{k.tipo_texto}{k.motivo ? ` — ${k.motivo}` : ""}</p>
          <p className="text-xs text-text-tertiary">Desde {fecha(k.inicio)}{k.fin ? ` hasta ${fecha(k.fin)}` : " · sigue activa"}</p>
        </div>
        {k.simulado && <span className="rounded-full bg-violet-100 px-3 py-1 text-xs font-semibold text-violet-900 dark:bg-violet-500/20 dark:text-violet-200">SIMULADA (LOCAL)</span>}
      </div>

      <ol className="grid gap-2 text-xs sm:grid-cols-4" aria-label="Pasos de la contingencia">
        {PASOS.map((p, i) => (
          <li key={p} aria-current={i === PASO[k.estado] ? "step" : undefined}
            className={`rounded-lg border px-3 py-2 ${i === PASO[k.estado] ? "border-brand-500 bg-brand-500/5 font-semibold text-text-primary" : i < PASO[k.estado] ? "border-card-border text-text-secondary" : "border-dashed border-card-border text-text-tertiary"}`}>
            {i < PASO[k.estado] ? "✓ " : `${i + 1}. `}{p}
          </li>
        ))}
      </ol>

      {k.plazos.informe_tecnico && (
        <p className={caja.aviso}>Duró más de 3 días: la normativa exige presentar un <b>Informe Técnico de Contingencia</b> a la DGII antes de enviar el evento.</p>
      )}

      {k.estado === "ACTIVA" && (
        <div className="space-y-3">
          <p className="text-sm text-text-secondary">
            <b>{docs.length}</b> {docs.length === 1 ? "documento emitido" : "documentos emitidos"} en esta contingencia. Siga emitiendo normalmente desde{" "}
            <Link href="/emitir" className="font-semibold text-brand-500 hover:underline">Emitir DTE</Link>: se firman y se guardan.
          </p>
          {puedeGestionar && (
            <form className="flex flex-wrap items-end gap-3" onSubmit={(e) => { e.preventDefault(); accion("cerrar", "cerrar", { fin: conZona(new FormData(e.currentTarget).get("fin")) }); }}>
              <label className="block"><span className="label">Fin de la falla (opcional)</span>
                <input type="datetime-local" name="fin" className="input" max={ahoraSV()} /></label>
              <button className="btn h-11" disabled={!!busy}>{busy === "cerrar" ? "Terminando…" : "Terminar contingencia (volvió el servicio)"}</button>
            </form>
          )}
        </div>
      )}

      {k.estado === "CERRADA" && (
        <div className="space-y-3">
          <p className={k.plazos.evento_vencido ? caja.mal : caja.aviso}>
            {k.plazos.evento_vencido
              ? <>El plazo para enviar el evento venció el <b>{fecha(k.plazos.evento_vence)}</b>. Envíelo cuanto antes.</>
              : <>Envíe el evento de contingencia antes del <b>{fecha(k.plazos.evento_vence)}</b> (24 horas después del fin).</>}
          </p>
          {k.evento?.estado === "RECHAZADO" && (
            <div className={caja.mal}>
              <p className="font-medium">Hacienda rechazó el evento{k.evento.mensaje ? `: ${k.evento.mensaje}` : "."} Corrija y envíelo de nuevo.</p>
              {!!k.evento.observaciones?.length && <ul className="mt-1 list-disc pl-5">{k.evento.observaciones.map((o) => <li key={o}>{o}</li>)}</ul>}
            </div>
          )}
          {k.evento?.estado === "PENDIENTE" && <p className={caja.aviso}>El último intento no llegó a Hacienda: {k.evento.mensaje}</p>}
          {puedeGestionar && (
            <form className="space-y-3" onSubmit={(e) => {
              e.preventDefault();
              const validar = ((e.nativeEvent as SubmitEvent).submitter as HTMLButtonElement)?.value === "validar";
              accion(validar ? "validar" : "evento", validar ? "evento?validar=1" : "evento", responsable(e.currentTarget),
                (res) => (validar ? `El evento cumple el esquema de Hacienda (${(res.evento as { detalleDTE?: unknown[] })?.detalleDTE?.length ?? 0} documentos). No se ha enviado nada.` : "Evento aceptado por Hacienda."));
            }}>
              <p className="text-sm text-text-secondary">Responsable del evento (quien informa la contingencia a Hacienda):</p>
              <div className="grid gap-3 sm:grid-cols-3">
                <label className="block"><span className="label">Nombre</span>
                  <input name="nombreResponsable" className="input" required maxLength={100} defaultValue={r?.nombreResponsable} /></label>
                <label className="block"><span className="label">Tipo de documento</span>
                  <select name="tipoDocResponsable" className="input" defaultValue={r?.tipoDocResponsable ?? "36"}>{tiposDoc.map((t) => <option key={t.codigo} value={t.codigo}>{t.codigo} · {t.valor}</option>)}</select></label>
                <label className="block"><span className="label">Número de documento</span>
                  <input name="numeroDocResponsable" className="input" required maxLength={25} defaultValue={r?.numeroDocResponsable} /></label>
              </div>
              <div className="flex flex-wrap gap-2">
                <button className="btn h-11" name="accion" value="enviar" disabled={!!busy}>{busy === "evento" ? "Firmando y enviando…" : "Enviar evento a Hacienda"}</button>
                <button className="btn-ghost h-11" name="accion" value="validar" disabled={!!busy}>{busy === "validar" ? "Validando…" : "Solo validar"}</button>
              </div>
            </form>
          )}
        </div>
      )}

      {k.estado === "EVENTO_ACEPTADO" && (
        <div className="space-y-3">
          <p className={caja.bien}>Evento aceptado por Hacienda · sello <span className="font-mono text-xs break-all">{k.evento?.sello}</span></p>
          <p className={k.plazos.documentos_vencido ? caja.mal : caja.aviso}>
            {k.plazos.documentos_vencido
              ? <>El plazo para enviar los documentos venció el <b>{fecha(k.plazos.documentos_vence)}</b>. Envíelos cuanto antes.</>
              : <>Envíe los documentos antes del <b>{fecha(k.plazos.documentos_vence)}</b> (72 horas desde el sello del evento).</>}
          </p>
          {puedeGestionar && (
            <button className="btn h-11" disabled={!!busy} onClick={() => accion("transmitir", "transmitir", undefined, (res) => {
              const x = res.resultado as { enviados: number; respondidos: number; avisos: string[] };
              return [`${x.enviados} enviados, ${x.respondidos} con respuesta de Hacienda.`, ...x.avisos].join(" ");
            })}>
              {busy === "transmitir" ? "Enviando…" : cuenta("CONTINGENCIA") ? `Enviar ${cuenta("CONTINGENCIA")} documentos a Hacienda` : "Consultar la respuesta de Hacienda"}
            </button>
          )}
        </div>
      )}

      {aviso && <p role="status" className={caja.bien}>{aviso}</p>}
      {error && <p role="alert" className={caja.mal}>{error}</p>}

      {docs.length > 0 && (
        <details open={k.estado !== "ACTIVA"}>
          <summary className="cursor-pointer text-sm font-medium text-brand-500 hover:underline">Documentos de la contingencia ({docs.length})</summary>
          <div className="mt-3 overflow-x-auto">
            <table className="w-full text-left text-sm">
              <thead className="text-xs text-text-tertiary"><tr><th className="py-2 pr-4 font-medium">Número de control</th><th className="pr-4 font-medium">Tipo</th><th className="pr-4 font-medium">Estado</th><th className="font-medium">Respuesta</th></tr></thead>
              <tbody>{docs.map((d) => (
                <tr key={d.codigo_generacion} className="border-t border-card-border align-top">
                  <td className="py-2 pr-4"><Link href={`/dtes/${encodeURIComponent(d.codigo_generacion)}`} className="font-mono text-xs text-brand-500 hover:underline">{d.numero_control}</Link></td>
                  <td className="pr-4">{TIPOS_DTE[d.tipo_dte] ?? d.tipo_dte}</td>
                  <td className="pr-4"><Estado estado={d.estado} /></td>
                  <td className="text-xs text-text-secondary">{d.sello_recibido ? <span className="font-mono break-all">{d.sello_recibido}</span> : d.estado === "RECHAZADO" ? (d.observaciones ?? []).join(" ") || d.descripcion_msg : "—"}</td>
                </tr>
              ))}</tbody>
            </table>
          </div>
        </details>
      )}
    </section>
  );
}
