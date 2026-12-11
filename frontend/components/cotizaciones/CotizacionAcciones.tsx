"use client";

import type { Cotizacion } from "@/lib/api-server";
import { api, ApiError } from "@/lib/client";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { useState } from "react";

/** The buttons that make sense for the quote's state and the user's role. */
export default function CotizacionAcciones({ q, rol }: { q: Cotizacion; rol: string }) {
  const router = useRouter();
  const [busy, setBusy] = useState("");
  const [error, setError] = useState("");
  const [enlace, setEnlace] = useState<{ url: string; correo: boolean | null } | null>(null);
  const [panel, setPanel] = useState<"" | "registrar" | "devolver" | "anular">("");
  const admin = rol === "admin";
  const emite = admin || rol === "emisor";
  const e = q.estado_visible;

  async function accion(path: string, body?: unknown, despues?: (r: Cotizacion & { enlace?: string; correo_enviado?: boolean }) => void) {
    setBusy(path); setError("");
    try {
      const r = await api<Cotizacion & { enlace?: string; correo_enviado?: boolean }>(`cotizaciones/${q.id}/${path}`, "POST", body);
      setPanel("");
      if (despues) despues(r);
      router.refresh();
    } catch (err) {
      const a = err as ApiError;
      setError(a.errors ? Object.values(a.errors)[0][0] : a.message);
    } finally {
      setBusy("");
    }
  }
  const datos = (ev: React.FormEvent<HTMLFormElement>) => { ev.preventDefault(); return Object.fromEntries(new FormData(ev.currentTarget)) as Record<string, string>; };
  const tipoFactura = q.cliente.tipo === "contribuyente" ? "03" : q.cliente.tipo === "extranjero" ? "11" : "01";
  const enviarTexto = q.cliente.correo ? `Sellar y enviar a ${q.cliente.correo}` : "Sellar y obtener enlace";

  return (
    <div className="space-y-3">
      <div className="flex flex-wrap gap-2">
        <a href={`/api/proxy/cotizaciones/${q.id}/pdf`} target="_blank" rel="noopener" className="btn-ghost h-10">Ver PDF</a>
        {emite && e === "BORRADOR" && !admin && <button className="btn h-10" disabled={!!busy} onClick={() => accion("solicitar")}>Pedir aprobación</button>}
        {admin && ["BORRADOR", "POR_APROBAR"].includes(e) && <button className="btn-ghost h-10" disabled={!!busy} onClick={() => accion("aprobar")}>Aprobar</button>}
        {emite && (e === "APROBADA" || (admin && ["BORRADOR", "POR_APROBAR"].includes(e))) && (
          <button className="btn h-10" disabled={!!busy} onClick={() => confirm("Al enviarla se sella con su certificado y ya no se podrá editar (solo crear una nueva versión). ¿Continuar?")
            && accion("enviar", undefined, (r) => setEnlace({ url: r.enlace ?? "", correo: r.correo_enviado ?? null }))}>{busy === "enviar" ? "Sellando…" : enviarTexto}</button>
        )}
        {admin && ["POR_APROBAR", "APROBADA"].includes(e) && <button className="btn-ghost h-10" onClick={() => setPanel("devolver")}>Devolver para corregir</button>}
        {emite && e === "ENVIADA" && <>
          <button className="btn-ghost h-10" disabled={!!busy} onClick={() => accion("enlace", undefined, (r) => setEnlace({ url: r.enlace ?? "", correo: null }))}>Nuevo enlace para el cliente</button>
          <button className="btn-ghost h-10" onClick={() => setPanel("registrar")}>Registrar aprobación del cliente</button>
        </>}
        {emite && e === "ACEPTADA" && q.pendiente > 0 && <>
          <Link href={`/emitir?cotizacion=${q.id}&tipo=${tipoFactura}&parte=pendiente`} className="btn h-10">Facturar {q.facturado > 0 ? "el saldo" : "todo"}</Link>
          {q.facturado === 0 && <Link href={`/emitir?cotizacion=${q.id}&tipo=${tipoFactura}&parte=50`} className="btn-ghost h-10">Facturar anticipo 50%</Link>}
        </>}
        {emite && ["APROBADA", "ENVIADA", "VENCIDA", "ACEPTADA", "RECHAZADA"].includes(e) && !q.facturas.length && (
          <button className="btn-ghost h-10" disabled={!!busy} onClick={() => accion("nueva-version", undefined, (r) => router.push(`/cotizaciones/${r.id}`))}>Nueva versión</button>
        )}
        {admin && !q.facturas.length && !["ANULADA", "REEMPLAZADA", "FACTURADA"].includes(e) && <button className="btn-ghost h-10 text-red-600" onClick={() => setPanel("anular")}>Anular</button>}
      </div>
      {emite && e === "ACEPTADA" && q.pendiente > 0 && (
        <p className="text-xs text-text-tertiary">
          Se facturará como {tipoFactura === "03" ? "Crédito Fiscal" : tipoFactura === "11" ? "Factura de exportación" : "Factura"} según el cliente; puede cambiar el tipo en el formulario. {" "}
          {["01", "03", "11"].filter((t) => t !== tipoFactura).map((t) => (
            <Link key={t} href={`/emitir?cotizacion=${q.id}&tipo=${t}&parte=pendiente`} className="mr-2 underline">Usar {t === "03" ? "Crédito Fiscal" : t === "11" ? "Exportación" : "Factura"}</Link>
          ))}
        </p>
      )}

      {enlace && (
        <div role="status" className="space-y-2 rounded-lg border border-green-300 bg-green-50 p-3 text-sm text-green-900 dark:border-green-500/40 dark:bg-green-500/10 dark:text-green-200">
          <p>{enlace.correo ? "Enviada por correo al cliente. " : enlace.correo === false ? "No se envió correo (el cliente no tiene correo o el servidor no tiene correo configurado). " : ""}Este es el enlace personal para que el cliente revise y firme; cópielo ahora (por seguridad no se vuelve a mostrar):</p>
          <div className="flex gap-2">
            <input readOnly value={enlace.url} className="input h-10 flex-1 font-mono text-xs" onFocus={(ev) => ev.currentTarget.select()} aria-label="Enlace para el cliente" />
            <button type="button" className="btn-ghost h-10" onClick={() => navigator.clipboard?.writeText(enlace.url)}>Copiar</button>
            <a className="btn-ghost h-10" target="_blank" rel="noopener" href={`https://wa.me/?text=${encodeURIComponent(`Cotización ${q.numero}: ${enlace.url}`)}`}>WhatsApp</a>
          </div>
        </div>
      )}

      {panel === "registrar" && (
        <form className="card space-y-2" onSubmit={(ev) => accion("registrar-aceptacion", datos(ev))}>
          <p className="text-sm text-text-secondary">Use esto si el cliente aprobó por otro medio (correo, WhatsApp, papel firmado). Queda registrado con su nombre en la bitácora.</p>
          <div className="grid gap-2 sm:grid-cols-2">
            <label className="text-sm"><span className="label">Quién aprobó</span><input name="nombre" required maxLength={150} className="input" defaultValue={q.cliente.nombre} /></label>
            <label className="text-sm"><span className="label">Documento (opcional)</span><input name="documento" maxLength={30} className="input" /></label>
          </div>
          <label className="block text-sm"><span className="label">Cómo y cuándo lo aprobó</span><input name="nota" required minLength={5} maxLength={500} className="input" placeholder="Aprobó por correo el 8 de diciembre" /></label>
          <button className="btn h-10" disabled={!!busy}>Registrar aprobación</button>
        </form>
      )}
      {panel === "devolver" && (
        <form className="card space-y-2" onSubmit={(ev) => accion("devolver", datos(ev))}>
          <label className="block text-sm"><span className="label">Qué hay que corregir</span><input name="comentario" required maxLength={500} className="input" /></label>
          <button className="btn h-10" disabled={!!busy}>Devolver</button>
        </form>
      )}
      {panel === "anular" && (
        <form className="card space-y-2" onSubmit={(ev) => accion("anular", datos(ev))}>
          <label className="block text-sm"><span className="label">Motivo de la anulación</span><input name="motivo" required maxLength={300} className="input" /></label>
          <button className="btn h-10 bg-red-600 hover:bg-red-700" disabled={!!busy}>Anular cotización</button>
        </form>
      )}
      {error && <p role="alert" className="text-sm text-red-600 dark:text-red-400">{error}</p>}
    </div>
  );
}
