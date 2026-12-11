"use client";

import { api, ApiError } from "@/lib/client";
import { useRouter } from "next/navigation";
import { useState } from "react";

/** Emails the PDF + JSON to the client; the address defaults to the receptor's correo and can be changed. */
export default function EnviarCliente({ codigo, correo }: { codigo: string; correo: string | null }) {
  const router = useRouter();
  const [abierto, setAbierto] = useState(false);
  const [estado, setEstado] = useState<{ ok: boolean; texto: string } | null>(null);
  const [enviando, setEnviando] = useState(false);

  async function enviar(e: React.FormEvent<HTMLFormElement>) {
    e.preventDefault();
    setEnviando(true);
    setEstado(null);
    const valor = String(new FormData(e.currentTarget).get("correo") ?? "").trim();
    try {
      const r = await api<{ message: string }>(`dtes/${encodeURIComponent(codigo)}/enviar`, "POST", { correo: valor || null });
      setEstado({ ok: true, texto: r.message });
      router.refresh();
    } catch (err) {
      const a = err as ApiError;
      setEstado({ ok: false, texto: a.errors?.correo?.[0] ?? a.message });
    } finally {
      setEnviando(false);
    }
  }

  if (!abierto) return <button type="button" className="btn-ghost h-10" onClick={() => setAbierto(true)}>Enviar al cliente</button>;

  return (
    <form onSubmit={enviar} className="flex w-full flex-wrap items-center gap-2 sm:w-auto">
      <label className="sr-only" htmlFor="correo-cliente">Correo del cliente</label>
      <input id="correo-cliente" name="correo" type="email" required defaultValue={correo ?? ""} placeholder="correo@cliente.com"
        className="input h-10 min-w-0 flex-1 sm:w-64" autoFocus />
      <button className="btn h-10" disabled={enviando}>{enviando ? "Enviando…" : "Enviar PDF y JSON"}</button>
      <button type="button" className="btn-ghost h-10" onClick={() => { setAbierto(false); setEstado(null); }}>Cancelar</button>
      {estado && <p role="status" className={`w-full text-sm ${estado.ok ? "text-green-700 dark:text-green-400" : "text-red-600 dark:text-red-400"}`}>{estado.texto}</p>}
    </form>
  );
}
