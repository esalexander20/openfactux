"use client";

import { useRouter } from "next/navigation";
import { useState } from "react";

/** The client's answer on the private link: accept and sign (name + document) or reject with a reason. */
export default function FirmaCliente({ token, hash, nombre }: { token: string; hash: string; nombre: string }) {
  const router = useRouter();
  const [modo, setModo] = useState<"aceptar" | "rechazar">("aceptar");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");

  async function enviar(e: React.FormEvent<HTMLFormElement>) {
    e.preventDefault();
    const f = Object.fromEntries(new FormData(e.currentTarget)) as Record<string, string>;
    if (modo === "aceptar" && !confirm("Al aceptar, firma electrónicamente esta cotización con su nombre y documento. ¿Continuar?")) return;
    setBusy(true); setError("");
    const body = modo === "aceptar" ? { nombre: f.nombre, documento: f.documento, acepto: f.acepto === "on", hash } : { motivo: f.motivo };
    const res = await fetch(`/api/cotizacion/${token}/${modo}`, { method: "POST", headers: { "Content-Type": "application/json", Accept: "application/json" }, body: JSON.stringify(body) });
    const data = await res.json().catch(() => null);
    if (res.ok) router.refresh();
    else {
      setError(data?.errors ? String(Object.values(data.errors)[0]) : data?.message ?? "No se pudo enviar su respuesta.");
      setBusy(false);
    }
  }

  return (
    <form onSubmit={enviar} className="space-y-3 rounded-2xl border border-card-border bg-card-background p-4 sm:p-5">
      <div className="flex gap-2" role="group" aria-label="Respuesta">
        <button type="button" aria-pressed={modo === "aceptar"} onClick={() => setModo("aceptar")} className={`h-11 flex-1 rounded-lg border text-sm font-medium ${modo === "aceptar" ? "border-green-600 bg-green-600 text-white" : "border-card-border"}`}>Aceptar y firmar</button>
        <button type="button" aria-pressed={modo === "rechazar"} onClick={() => setModo("rechazar")} className={`h-11 flex-1 rounded-lg border text-sm font-medium ${modo === "rechazar" ? "border-red-600 bg-red-600 text-white" : "border-card-border"}`}>Rechazar</button>
      </div>
      {modo === "aceptar" ? <>
        <div className="grid gap-3 sm:grid-cols-2">
          <label className="text-sm"><span className="label">Su nombre completo</span><input name="nombre" required minLength={3} maxLength={150} defaultValue={nombre} autoComplete="name" className="input h-11" /></label>
          <label className="text-sm"><span className="label">DUI, NIT o pasaporte</span><input name="documento" required minLength={5} maxLength={30} className="input h-11" /></label>
        </div>
        <label className="flex items-start gap-2 text-sm"><input type="checkbox" name="acepto" required className="mt-1 size-4" />
          <span>He revisado la cotización y acepto su contenido, precios y condiciones. Entiendo que mi aceptación queda registrada con fecha, hora y dirección IP como firma electrónica.</span></label>
        <button className="h-12 w-full rounded-lg bg-green-600 text-base font-semibold text-white disabled:opacity-50" disabled={busy}>{busy ? "Firmando…" : "Aceptar y firmar"}</button>
      </> : <>
        <label className="block text-sm"><span className="label">¿Por qué la rechaza? (lo verá quien se la envió)</span>
          <textarea name="motivo" required minLength={3} maxLength={500} rows={3} className="input" /></label>
        <button className="h-12 w-full rounded-lg bg-red-600 text-base font-semibold text-white disabled:opacity-50" disabled={busy}>{busy ? "Enviando…" : "Rechazar cotización"}</button>
      </>}
      {error && <p role="alert" className="text-sm text-red-600">{error}</p>}
    </form>
  );
}
