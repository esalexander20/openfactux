"use client";

import { Badge } from "@/components/tailgrids/core/badge";
import { Card } from "@/components/tailgrids/core/card";
import { api, ApiError } from "@/lib/client";
import { useRouter } from "next/navigation";
import { useState } from "react";

export type EstadoCertificado = {
  estado: "pendiente" | "verificado" | "error"; mensaje: string | null; nit: string | null; huella: string | null;
  vence: string | null; subido_en: string | null; verificado_en: string | null; carga_disponible: boolean;
};

const fecha = (iso: string) => new Date(iso).toLocaleDateString("es-SV", { timeZone: "America/El_Salvador", day: "2-digit", month: "long", year: "numeric" });
const BADGE = { verificado: ["success", "Verificado"], error: ["error", "Con problema"], pendiente: ["warning", "Pendiente"] } as const;

/** Upload Hacienda's signing certificate (.crt): validated against the company NIT and password, then test-signed. */
export default function CertificadoCard({ inicial, nit, tienePassword }: { inicial: EstadoCertificado; nit: string; tienePassword: boolean }) {
  const router = useRouter();
  const [estado, setEstado] = useState(inicial);
  const [archivo, setArchivo] = useState<File | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function ejecutar(fn: () => Promise<EstadoCertificado>) {
    setBusy(true);
    setError(null);
    try {
      setEstado(await fn());
      setArchivo(null);
      router.refresh();
    } catch (e) {
      const a = e as ApiError;
      const d = a.data as Partial<EstadoCertificado> | undefined;
      if (d?.estado) { setEstado(d as EstadoCertificado); router.refresh(); } // installed, but the test signature failed
      else setError([a.message, ...Object.values(a.errors ?? {}).flat()].filter((x, i, all) => x && all.indexOf(x) === i).join(" "));
    } finally {
      setBusy(false);
    }
  }

  async function subir(e: React.FormEvent<HTMLFormElement>) {
    e.preventDefault();
    if (!archivo) return;
    if (archivo.size > 65536) return setError("El archivo es demasiado grande para ser un certificado de Hacienda.");
    const password = (new FormData(e.currentTarget).get("password_pri") as string) || null;
    const contenido = await archivo.text();
    await ejecutar(() => api<EstadoCertificado>("company/certificado", "POST", { contenido, password_pri: password }));
  }

  const [color, texto] = BADGE[estado.estado];
  return (
    <section id="certificado" className="scroll-mt-6"><Card className="space-y-4 p-5">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <div>
          <h2 className="text-lg font-semibold text-text-primary">Certificado de firma</h2>
          <p className="text-sm text-text-tertiary">Hacienda exige firmar cada documento con el certificado de su NIT ({nit || "—"}).</p>
        </div>
        <Badge size="sm" color={color} className="px-2.5">{texto}</Badge>
      </div>

      {estado.estado === "verificado" && (
        <p className="text-sm text-text-secondary">
          ✓ Certificado instalado y probado con una firma de prueba{estado.verificado_en ? ` el ${fecha(estado.verificado_en)}` : ""}.
          {estado.vence && <> Vence el <b>{fecha(estado.vence)}</b>.</>}
          {estado.huella && <> Huella <code className="text-xs">{estado.huella}</code>.</>}
        </p>
      )}
      {estado.estado !== "verificado" && estado.mensaje && (
        <p className={`rounded-lg border p-3 text-sm ${estado.estado === "error" ? "border-red-200 bg-red-50 text-red-700 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-300" : "border-amber-300 bg-amber-50 text-amber-900 dark:border-amber-500/40 dark:bg-amber-500/10 dark:text-amber-100"}`}>
          {estado.mensaje}
        </p>
      )}

      {!estado.carga_disponible ? (
        <p className="text-sm text-text-tertiary">La carga de certificados no está habilitada en este servidor. Contacte al administrador de openfactux.</p>
      ) : (
        <form onSubmit={subir} className="space-y-3">
          <label className={`flex cursor-pointer flex-col items-center justify-center gap-1 rounded-xl border-2 border-dashed p-6 text-center text-sm ${archivo ? "border-brand-500 bg-brand-500/5" : "border-card-border hover:border-brand-500"}`}
            onDragOver={(e) => e.preventDefault()}
            onDrop={(e) => { e.preventDefault(); setArchivo(e.dataTransfer.files[0] ?? null); setError(null); }}>
            <input type="file" accept=".crt,.xml" className="sr-only" onChange={(e) => { setArchivo(e.target.files?.[0] ?? null); setError(null); }} />
            <span className="font-medium text-text-primary">{archivo ? archivo.name : "Arrastre aquí su archivo .crt o haga clic para elegirlo"}</span>
            <span className="text-xs text-text-tertiary">Descárguelo del portal de Hacienda (admin.factura.gob.sv) con su NIT. Se valida contra su NIT y nunca se comparte.</span>
          </label>
          <label className="block max-w-sm"><span className="label">Contraseña de la llave privada{tienePassword ? " (opcional: ya está guardada)" : ""}</span>
            <input name="password_pri" type="password" autoComplete="off" maxLength={255} required={!tienePassword} className="input" /></label>
          {error && <p role="alert" className="text-sm text-red-600 dark:text-red-400">{error}</p>}
          <div className="flex flex-wrap gap-2">
            <button className="btn" disabled={busy || !archivo}>{busy ? "Verificando…" : "Subir y verificar"}</button>
            {estado.estado !== "pendiente" && (
              <button type="button" className="btn-ghost" disabled={busy}
                onClick={() => ejecutar(() => api<EstadoCertificado>("company/certificado/verificar", "POST"))}>Volver a verificar</button>
            )}
          </div>
        </form>
      )}
    </Card></section>
  );
}
