"use client";

import { api, ApiError } from "@/lib/client";
import { useRouter } from "next/navigation";
import { useState } from "react";

const TIPOS = [
  { tipo: "entrada", titulo: "Entrada", ayuda: "Compra o mercadería que llega", etiqueta: "Cantidad que entra" },
  { tipo: "salida", titulo: "Salida", ayuda: "Pérdida, daño o uso propio", etiqueta: "Cantidad que sale" },
  { tipo: "ajuste", titulo: "Ajuste", ayuda: "Conteo físico: escriba lo que hay", etiqueta: "Existencia contada" },
] as const;

/** Manual stock movement for one sucursal; the server keeps the kardex. */
export function MovimientoStock({ itemId, sucursales }: { itemId: string; sucursales: { id: string; nombre: string }[] }) {
  const router = useRouter();
  const [tipo, setTipo] = useState<(typeof TIPOS)[number]["tipo"]>("entrada");
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useState<{ ok: boolean; texto: string } | null>(null);
  const t = TIPOS.find((x) => x.tipo === tipo)!;

  async function enviar(e: React.FormEvent<HTMLFormElement>) {
    e.preventDefault();
    const form = e.currentTarget;
    const f = new FormData(form);
    setBusy(true); setMsg(null);
    try {
      const r = await api<{ saldo: number }>(`inventario/${itemId}/movimientos`, "POST", {
        tipo, sucursal_id: String(f.get("sucursal_id")), cantidad: Number(f.get("cantidad")), motivo: String(f.get("motivo") ?? "").trim(),
      });
      setMsg({ ok: true, texto: `Listo: existencia ${r.saldo}` });
      form.reset();
      router.refresh();
    } catch (err) {
      const a = err as ApiError;
      setMsg({ ok: false, texto: Object.values(a.errors ?? {})[0]?.[0] ?? a.message });
    } finally {
      setBusy(false);
    }
  }

  return (
    <form onSubmit={enviar} className="space-y-3">
      <div className="grid grid-cols-3 gap-2" role="group" aria-label="Tipo de movimiento">
        {TIPOS.map((x) => (
          <button key={x.tipo} type="button" aria-pressed={tipo === x.tipo} onClick={() => setTipo(x.tipo)}
            className={`rounded-lg border p-2 text-left ${tipo === x.tipo ? "border-brand-500 bg-brand-500/5 ring-2 ring-brand-500/30" : "border-card-border"}`}>
            <span className="block text-sm font-medium text-text-primary">{x.titulo}</span>
            <span className="block text-xs text-text-tertiary">{x.ayuda}</span>
          </button>
        ))}
      </div>
      <div className="flex flex-wrap items-end gap-2">
        {sucursales.length > 1 ? (
          <label className="text-sm"><span className="label">Sucursal</span>
            <select name="sucursal_id" className="input h-10">{sucursales.map((s) => <option key={s.id} value={s.id}>{s.nombre}</option>)}</select></label>
        ) : <input type="hidden" name="sucursal_id" value={sucursales[0]?.id ?? ""} />}
        <label className="w-36 text-sm"><span className="label">{t.etiqueta}</span>
          <input name="cantidad" type="number" step="any" min={tipo === "ajuste" ? "0" : "0.0001"} required inputMode="decimal" className="input h-10" /></label>
        <label className="min-w-40 flex-1 text-sm"><span className="label">Motivo</span>
          <input name="motivo" required maxLength={200} className="input h-10" placeholder={tipo === "entrada" ? "Compra a proveedor, factura 123" : tipo === "salida" ? "Producto dañado" : "Conteo de fin de mes"} /></label>
        <button className="btn h-10" disabled={busy}>{busy ? "Guardando…" : "Registrar"}</button>
      </div>
      {msg && <p role={msg.ok ? "status" : "alert"} className={`text-sm ${msg.ok ? "text-green-700 dark:text-green-400" : "text-red-600 dark:text-red-400"}`}>{msg.texto}</p>}
    </form>
  );
}

/** Resizes the photo in the browser (max 800 px, JPEG) so it fits the 1 MB proxy limit; the server re-encodes it again. */
async function reducir(file: File): Promise<string> {
  const bmp = await createImageBitmap(file);
  const escala = Math.min(1, 800 / Math.max(bmp.width, bmp.height));
  const canvas = document.createElement("canvas");
  canvas.width = Math.round(bmp.width * escala);
  canvas.height = Math.round(bmp.height * escala);
  const ctx = canvas.getContext("2d")!;
  ctx.fillStyle = "#fff";
  ctx.fillRect(0, 0, canvas.width, canvas.height);
  ctx.drawImage(bmp, 0, 0, canvas.width, canvas.height);
  return canvas.toDataURL("image/jpeg", 0.85);
}

export function FotoProducto({ itemId, tieneFoto, editable, descripcion }: { itemId: string; tieneFoto: boolean; editable: boolean; descripcion: string }) {
  const router = useRouter();
  const [version, setVersion] = useState(0); // busts the browser cache after a change
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");

  async function subir(e: React.ChangeEvent<HTMLInputElement>) {
    const file = e.target.files?.[0];
    e.target.value = "";
    if (!file) return;
    setBusy(true); setError("");
    try {
      await api(`items/${itemId}/foto`, "PUT", { imagen: await reducir(file) });
      setVersion((v) => v + 1);
      router.refresh();
    } catch (err) {
      setError((err as ApiError).message ?? "No se pudo leer la imagen.");
    } finally {
      setBusy(false);
    }
  }

  async function quitar() {
    if (!confirm("¿Quitar la foto de este producto?")) return;
    await api(`items/${itemId}/foto`, "DELETE").catch((err: ApiError) => setError(err.message));
    router.refresh();
  }

  return (
    <div className="space-y-2">
      {tieneFoto
        // eslint-disable-next-line @next/next/no-img-element -- private image behind the session proxy; next/image would need a loader
        ? <img src={`/api/proxy/items/${itemId}/foto?v=${version}`} alt={`Foto de ${descripcion}`} className="aspect-square w-full max-w-60 rounded-xl border border-card-border object-cover" />
        : <div className="flex aspect-square w-full max-w-60 items-center justify-center rounded-xl border border-dashed border-card-border text-sm text-text-tertiary">Sin foto</div>}
      {editable && (
        <div className="flex flex-wrap gap-2">
          <label className="btn-ghost h-10 cursor-pointer">
            {busy ? "Subiendo…" : tieneFoto ? "Cambiar foto" : "Agregar foto"}
            <input type="file" accept="image/jpeg,image/png,image/webp" className="sr-only" onChange={subir} disabled={busy} />
          </label>
          {tieneFoto && <button type="button" className="btn-ghost h-10 text-red-600" onClick={quitar}>Quitar</button>}
        </div>
      )}
      {error && <p role="alert" className="text-sm text-red-600 dark:text-red-400">{error}</p>}
    </div>
  );
}
