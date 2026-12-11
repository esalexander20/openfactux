"use client";

import ConfigPendiente from "@/components/ConfigPendiente";
import { Dialog, DialogHeader, DialogTitle } from "@/components/tailgrids/core/dialog";
import { Backdrop } from "@/components/tailgrids/core/overlay";
import { api, apiGetClient, ApiError, formToObject } from "@/lib/client";
import { useRouter } from "next/navigation";
import { useState } from "react";

export type Sugerencias = {
  nombreResponsable: string; tipDocResponsable: string; numDocResponsable: string;
  nombreSolicita: string | null; tipDocSolicita: string | null; numDocSolicita: string | null;
};
type Opcion = { codigo: string; valor: string };
type Candidato = { codigo_generacion: string; numero_control: string; invalidado?: boolean };
type Problema = { path: string; message: string };
type Respuesta = { tipo?: string; faltantes?: string[]; ambiente?: string; errors?: unknown; codigo_msg?: string; observaciones?: string[] };

const CAUSAS = [
  { tipo: "1", titulo: "Error en el documento", ayuda: "Se emitió con datos incorrectos. Requiere el documento corregido que lo reemplaza." },
  { tipo: "2", titulo: "Rescindir la operación", ayuda: "La venta no se realizó o se anuló completa. No requiere reemplazo." },
  { tipo: "3", titulo: "Otro motivo", ayuda: "Describa y justifique el motivo." },
] as const;

const fecha = (iso: string) => new Date(iso).toLocaleDateString("es-SV", { timeZone: "America/El_Salvador", day: "2-digit", month: "long", year: "numeric" });

/** Evento de invalidación: Validar (nothing sent) → confirm → Invalidar ante Hacienda. */
export default function InvalidarDialog({ codigo, tipoDte, numeroControl, vence, sugerencias, tiposDoc }: {
  codigo: string; tipoDte: string; numeroControl: string; vence: string | null; sugerencias: Sugerencias; tiposDoc: Opcion[];
}) {
  const router = useRouter();
  const [abierto, setAbierto] = useState(false);
  const [causa, setCausa] = useState<"1" | "2" | "3">("2");
  const [candidatos, setCandidatos] = useState<Candidato[] | null>(null);
  const [validado, setValidado] = useState(false);
  const [confirmado, setConfirmado] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<{ message: string; lista: Problema[]; data?: Respuesta; campos?: string } | null>(null);

  async function abrir() {
    setAbierto(true);
    if (candidatos === null) {
      const r = await apiGetClient<{ data: Candidato[] }>(`dtes?tipo_dte=${tipoDte}&estado=PROCESADO`).catch(() => ({ data: [] }));
      setCandidatos(r.data.filter((d) => d.codigo_generacion !== codigo && !d.invalidado));
    }
  }

  const cuerpo = (form: HTMLFormElement) => {
    const o = formToObject(form);
    delete o.causa_ui;
    return { ...o, tipoAnulacion: Number(causa), codigoGeneracionR: causa === "1" ? o.codigoGeneracionR : null };
  };
  const cambio = () => { setValidado(false); setConfirmado(false); setError(null); };

  async function enviar(e: React.FormEvent<HTMLFormElement>) {
    e.preventDefault();
    const form = e.currentTarget;
    setBusy(true);
    setError(null);
    try {
      if (!validado) {
        const r = await api<{ valid: boolean; errors: Problema[] }>(`dtes/${codigo}/invalidar/validate`, "POST", cuerpo(form));
        if (r.valid) setValidado(true);
        else setError({ message: "El evento no cumple las reglas de Hacienda:", lista: r.errors });
      } else {
        await api(`dtes/${codigo}/invalidar`, "POST", cuerpo(form));
        setAbierto(false);
        router.refresh();
      }
    } catch (err) {
      const a = err as ApiError;
      const data = a.data as Respuesta | undefined;
      setError({
        message: a.message, data,
        lista: Array.isArray(data?.errors) ? (data.errors as Problema[]) : [],
        campos: a.errors && !Array.isArray(a.errors) ? Object.values(a.errors).flat().join(" ") : undefined,
      });
    } finally {
      setBusy(false);
    }
  }

  const campo = (name: keyof Sugerencias, label: string, max: number) => (
    <label className="block"><span className="label">{label}</span>
      <input name={name} required maxLength={max} defaultValue={sugerencias[name] ?? ""} className="input" onChange={cambio} /></label>
  );
  const tipoDoc = (name: "tipDocResponsable" | "tipDocSolicita") => (
    <label className="block"><span className="label">Tipo de doc.</span>
      <select name={name} required defaultValue={sugerencias[name] ?? "13"} className="input" onChange={cambio}>
        {tiposDoc.map((t) => <option key={t.codigo} value={t.codigo}>{t.codigo} · {t.valor}</option>)}
      </select></label>
  );

  return (
    <>
      <button type="button" className="btn-ghost h-10 text-red-600 dark:text-red-400" onClick={abrir}>Invalidar</button>
      <Backdrop isOpen={abierto} onOpenChange={setAbierto}>
        <Dialog aria-label="Invalidar documento" className="max-h-[92vh] max-w-2xl overflow-y-auto">
          <DialogHeader>
            <DialogTitle>Invalidar documento</DialogTitle>
            <p className="text-sm text-text-tertiary">
              <span className="font-mono">{numeroControl}</span>{vence && <> · plazo hasta el <b>{fecha(vence)}</b></>}
            </p>
          </DialogHeader>

          <form onSubmit={enviar} className="mt-4 space-y-5">
            <fieldset>
              <legend className="label">Motivo (catálogo CAT-024)</legend>
              <div className="grid gap-2 sm:grid-cols-3">
                {CAUSAS.map((c) => (
                  <label key={c.tipo} className={`cursor-pointer rounded-xl border p-3 ${causa === c.tipo ? "border-brand-500 bg-brand-500/5" : "border-card-border"}`}>
                    <input type="radio" name="causa_ui" value={c.tipo} checked={causa === c.tipo} onChange={() => { setCausa(c.tipo); cambio(); }} className="sr-only" />
                    <span className="block text-sm font-medium text-text-primary">{c.titulo}</span>
                    <span className="block text-xs text-text-tertiary">{c.ayuda}</span>
                  </label>
                ))}
              </div>
            </fieldset>

            {causa === "1" && (
              <div className="rounded-xl border border-card-border p-4">
                <label className="block"><span className="label">Documento que lo reemplaza</span>
                  <select name="codigoGeneracionR" required className="input" defaultValue="" onChange={cambio}>
                    <option value="" disabled>{candidatos === null ? "Cargando…" : candidatos.length ? "Seleccione el documento corregido…" : "No hay documentos del mismo tipo"}</option>
                    {candidatos?.map((c) => <option key={c.codigo_generacion} value={c.codigo_generacion}>{c.numero_control}</option>)}
                  </select></label>
                <p className="mt-2 text-xs text-text-tertiary">
                  Primero emita el documento corregido y luego vuelva aquí.{" "}
                  <a className="font-medium text-brand-500 underline" href={`/emitir?desde=${encodeURIComponent(codigo)}`}>Emitir documento corregido</a>
                </p>
              </div>
            )}

            <label className="block"><span className="label">Descripción del motivo{causa === "3" ? "" : " (opcional)"}</span>
              <textarea name="motivoAnulacion" rows={2} maxLength={200} required={causa === "3"} className="input" onChange={cambio} /></label>

            <div className="grid gap-4 sm:grid-cols-2">
              <fieldset className="space-y-3 rounded-xl border border-card-border p-4">
                <legend className="px-1 text-sm font-medium text-text-primary">Responsable (quien invalida)</legend>
                {campo("nombreResponsable", "Nombre", 100)}
                <div className="form-grid grid-cols-[minmax(0,2fr)_minmax(0,3fr)]">{tipoDoc("tipDocResponsable")}{campo("numDocResponsable", "Número", 20)}</div>
              </fieldset>
              <fieldset className="space-y-3 rounded-xl border border-card-border p-4">
                <legend className="px-1 text-sm font-medium text-text-primary">Solicitante (cliente)</legend>
                {campo("nombreSolicita", "Nombre", 100)}
                <div className="form-grid grid-cols-[minmax(0,2fr)_minmax(0,3fr)]">{tipoDoc("tipDocSolicita")}{campo("numDocSolicita", "Número", 20)}</div>
              </fieldset>
            </div>

            {error?.data?.tipo === "configuracion" ? (
              <ConfigPendiente faltantes={error.data.faltantes} mensaje={error.data.faltantes ? undefined : error.message} ambiente={error.data.ambiente} />
            ) : error && (
              <div role="alert" className="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-700 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-300">
                <p>{error.data?.codigo_msg ? `Hacienda ${error.data.codigo_msg}: ` : ""}{error.message} {error.campos}</p>
                {!!error.lista.length && <ul className="mt-1 list-disc pl-5">{error.lista.map((x) => <li key={x.path + x.message}><code>{x.path}</code> {x.message}</li>)}</ul>}
                {!!error.data?.observaciones?.length && <ul className="mt-1 list-disc pl-5">{error.data.observaciones.map((o) => <li key={o}>{o}</li>)}</ul>}
              </div>
            )}

            {validado && (
              <div role="status" className="space-y-2 rounded-lg border border-green-200 bg-green-50 p-3 text-sm text-green-800 dark:border-green-500/30 dark:bg-green-500/10 dark:text-green-200">
                <p>✓ El evento cumple el esquema oficial de Hacienda. Todavía no se ha enviado nada.</p>
                <label className="flex items-start gap-2 font-medium">
                  <input type="checkbox" checked={confirmado} onChange={(e) => setConfirmado(e.target.checked)} className="mt-0.5" />
                  Entiendo que la invalidación es definitiva: el documento pierde su validez y no se puede revertir.
                </label>
              </div>
            )}

            <div className="flex flex-wrap justify-end gap-2">
              <button type="button" className="btn-ghost" onClick={() => setAbierto(false)}>Cancelar</button>
              {!validado
                ? <button className="btn" disabled={busy}>{busy ? "Validando…" : "Validar"}</button>
                : <button className="btn !bg-red-600 hover:!bg-red-700" disabled={busy || !confirmado}>{busy ? "Enviando…" : "Invalidar ante Hacienda"}</button>}
            </div>
          </form>
        </Dialog>
      </Backdrop>
    </>
  );
}
