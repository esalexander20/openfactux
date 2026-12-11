"use client";

import { api, ApiError } from "@/lib/client";
import { useRouter } from "next/navigation";
import { useState } from "react";

const money = (n: number) => n.toLocaleString("es-SV", { style: "currency", currency: "USD" });

/** Shared submit: POST, then refresh the server page (or run `despues`); keeps the error message. */
function useEnviar() {
  const router = useRouter();
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  async function enviar<T>(path: string, body: unknown, despues?: (r: T) => void) {
    setBusy(true); setError("");
    try {
      const r = await api<T>(path, "POST", body);
      if (despues) despues(r);
      router.refresh();
    } catch (e) {
      const a = e as ApiError;
      setError(Object.values(a.errors ?? {})[0]?.[0] ?? a.message);
    } finally {
      setBusy(false);
    }
  }
  return { busy, error, enviar, router };
}

const Aviso = ({ texto }: { texto: string }) => (texto ? <p role="alert" className="w-full text-sm text-red-600 dark:text-red-400">{texto}</p> : null);

export function AbrirCaja({ puntoVentaId }: { puntoVentaId: string }) {
  const { busy, error, enviar, router } = useEnviar();
  return (
    <form className="flex flex-wrap items-end gap-2" onSubmit={(e) => {
      e.preventDefault();
      const monto = Number(new FormData(e.currentTarget).get("monto_inicial"));
      enviar<{ id: string }>("turnos", { punto_venta_id: puntoVentaId, monto_inicial: monto }, (r) => router.push(`/caja/${r.id}`));
    }}>
      <label className="w-44 text-sm"><span className="label">Efectivo inicial</span>
        <input name="monto_inicial" type="number" step="0.01" min="0" required inputMode="decimal" defaultValue="0.00" className="input h-10" /></label>
      <button className="btn h-10" disabled={busy}>{busy ? "Abriendo…" : "Abrir caja"}</button>
      <Aviso texto={error} />
    </form>
  );
}

export function Movimiento({ turnoId }: { turnoId: string }) {
  const { busy, error, enviar } = useEnviar();
  const [tipo, setTipo] = useState<"entrada" | "salida">("salida");
  return (
    <form className="flex flex-wrap items-end gap-2" onSubmit={(e) => {
      e.preventDefault();
      const form = e.currentTarget;
      const f = new FormData(form);
      enviar(`turnos/${turnoId}/movimientos`, { tipo, monto: Number(f.get("monto")), motivo: String(f.get("motivo") ?? "").trim() }, () => form.reset());
    }}>
      <div className="flex rounded-lg border border-card-border p-0.5" role="group" aria-label="Tipo de movimiento">
        {(["salida", "entrada"] as const).map((t) => (
          <button key={t} type="button" aria-pressed={tipo === t} onClick={() => setTipo(t)}
            className={`h-9 rounded-md px-3 text-sm ${tipo === t ? "bg-brand-500 text-white" : "text-text-secondary"}`}>{t === "salida" ? "Salida" : "Entrada"}</button>
        ))}
      </div>
      <label className="w-32 text-sm"><span className="label">Monto</span>
        <input name="monto" type="number" step="0.01" min="0.01" required inputMode="decimal" className="input h-10" /></label>
      <label className="min-w-40 flex-1 text-sm"><span className="label">Motivo</span>
        <input name="motivo" required maxLength={200} placeholder={tipo === "salida" ? "Pago a proveedor de agua" : "Fondo de cambio"} className="input h-10" /></label>
      <button className="btn-ghost h-10" disabled={busy}>Registrar</button>
      <Aviso texto={error} />
    </form>
  );
}

export function Cerrar({ turnoId, esperado }: { turnoId: string; esperado: number }) {
  const { busy, error, enviar } = useEnviar();
  const [contado, setContado] = useState("");
  const dif = contado === "" ? null : Math.round((Number(contado) - esperado) * 100) / 100;
  return (
    <form className="space-y-3" onSubmit={(e) => {
      e.preventDefault();
      if (!confirm("¿Cerrar la caja? El corte queda fijo y no se puede reabrir.")) return;
      const obs = String(new FormData(e.currentTarget).get("observaciones") ?? "").trim();
      enviar(`turnos/${turnoId}/cerrar`, { efectivo_contado: Number(contado), observaciones: obs || null });
    }}>
      <div className="flex flex-wrap items-end gap-3">
        <label className="w-44 text-sm"><span className="label">Efectivo contado</span>
          <input type="number" step="0.01" min="0" required inputMode="decimal" value={contado} onChange={(e) => setContado(e.target.value)} className="input h-10" /></label>
        <p className="pb-2 text-sm">Esperado: <b className="tabular-nums">{money(esperado)}</b>
          {dif !== null && <> · Diferencia: <b className={`tabular-nums ${dif === 0 ? "text-green-700 dark:text-green-400" : "text-red-600 dark:text-red-400"}`}>{dif > 0 ? "+" : ""}{money(dif)}</b>
            {dif !== 0 && <span className="text-text-tertiary"> ({dif > 0 ? "sobrante" : "faltante"})</span>}</>}
        </p>
      </div>
      <label className="block text-sm"><span className="label">Observaciones (opcional)</span>
        <input name="observaciones" maxLength={500} className="input h-10" placeholder="Explique cualquier diferencia" /></label>
      <button className="btn h-11" disabled={busy}>{busy ? "Cerrando…" : "Cerrar caja y hacer el corte"}</button>
      <Aviso texto={error} />
    </form>
  );
}

export function Imprimir() {
  return <button type="button" className="btn-ghost h-10 print:hidden" onClick={() => window.print()}>Imprimir corte</button>;
}
