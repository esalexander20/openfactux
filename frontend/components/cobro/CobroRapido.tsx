"use client";

import ConfigPendiente from "@/components/ConfigPendiente";
import EnviarCliente from "@/components/dtes/EnviarCliente";
import type { ItemGuardado } from "@/lib/api-server";
import { api, ApiError, apiGetClient } from "@/lib/client";
import { construirDocumento, totales } from "@/lib/documentos";
import { conIva, type Item } from "@/lib/dte";
import Link from "next/link";
import { useRef, useState } from "react";

type Opcion = { codigo: string; valor: string };
type Linea = { item: ItemGuardado; cantidad: number };
type Resultado = { codigo: string; numero: string; estado: string; total: number; correo: string | null };
type Issue = { path: string; message: string };

const PAGO_KEY = "facturapp.ultimaFormaPago"; // shared with the full form
const PV_KEY = "facturapp.cobro.puntoVenta";
const PRINCIPALES = ["01", "02", "03", "05", "08"]; // efectivo, débito, crédito, transferencia, dinero electrónico
const ETIQUETA: Record<string, string> = { "01": "Efectivo", "02": "Tarjeta de débito", "03": "Tarjeta de crédito", "05": "Transferencia", "08": "Dinero electrónico" };
const IDENTIFICAR_DESDE = 25000; // Factura: from $25,000 the receptor must be identified → full form
const leer = (k: string) => { try { return typeof window === "undefined" ? null : localStorage.getItem(k); } catch { return null; } };
const guardar = (k: string, v: string) => { try { localStorage.setItem(k, v); } catch { /* optional */ } };
const money = (n: number) => n.toLocaleString("es-SV", { style: "currency", currency: "USD" });

/** Quick-tap Factura (01) for fixed-price services: tap services → Cobrar → payment method → Emitir. */
export default function CobroRapido({ servicios: inicial, puntos, pagos, local, freelance, enContingencia, cajaAbierta }: {
  servicios: ItemGuardado[]; puntos: { id: string; label: string }[]; pagos: Opcion[];
  local: boolean; freelance: boolean; enContingencia: string[]; cajaAbierta: string[] | null; // null = Caja module off
}) {
  const [servicios, setServicios] = useState(inicial);
  const [ticket, setTicket] = useState<Linea[]>([]);
  const [pvId, setPvId] = useState(() => { const g = leer(PV_KEY); return puntos.some((p) => p.id === g) ? g! : puntos[0].id; });
  const [pago, setPago] = useState(() => { const g = leer(PAGO_KEY); return pagos.some((p) => p.codigo === g) ? g! : "01"; });
  const [recibido, setRecibido] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<{ mensaje: string; issues?: Issue[]; codigo?: string; completo?: boolean } | null>(null);
  const [config, setConfig] = useState<{ mensaje?: string; faltantes?: string[]; ambiente?: string } | null>(null);
  const [hecho, setHecho] = useState<Resultado | null>(null);
  const hoja = useRef<HTMLDialogElement>(null);
  const contingencia = enContingencia.includes(pvId);

  const items: Item[] = ticket.map(({ item, cantidad }) => ({
    descripcion: item.descripcion, codigo: item.codigo ?? null, cantidad, precioUni: conIva(item.precio), montoDescu: 0, tipoItem: item.tipoItem, uniMedida: item.uniMedida,
  }));
  const total = ticket.length ? totales("01", items).total : 0;
  const unidades = ticket.reduce((s, l) => s + l.cantidad, 0);
  const cambio = pago === "01" && recibido !== "" && Number(recibido) >= total ? Number(recibido) - total : null;

  const cambiar = (f: (t: Linea[]) => Linea[]) => { setError(null); setTicket(f); }; // a changed bill makes old messages stale
  const sumar = (item: ItemGuardado, d: number) => cambiar((t) => {
    const i = t.findIndex((l) => l.item.id === item.id);
    if (i < 0) return d > 0 ? [...t, { item, cantidad: d }] : t;
    const cantidad = t[i].cantidad + d;
    return cantidad > 0 ? t.map((l, j) => (j === i ? { ...l, cantidad } : l)) : t.filter((_, j) => j !== i);
  });

  /** Bar code scanners type the code and press Enter: add that product (any saved item, not only the buttons). */
  async function escanear(e: React.KeyboardEvent<HTMLInputElement>) {
    if (e.key !== "Enter") return;
    e.preventDefault();
    const input = e.currentTarget;
    const codigo = input.value.trim();
    if (!codigo) return;
    try {
      const [item] = await apiGetClient<ItemGuardado[]>(`items?codigo=${encodeURIComponent(codigo)}`);
      if (item) { sumar(item, 1); input.value = ""; }
      else setError({ mensaje: `No hay un producto con el código ${codigo}.` });
    } catch (err) {
      setError({ mensaje: (err as ApiError).message });
    }
  }

  function abrirCobro() {
    setError(null);
    if (total >= IDENTIFICAR_DESDE) {
      return setError({ mensaje: `Desde ${money(IDENTIFICAR_DESDE)} la factura debe identificar al cliente: use el formulario completo.`, completo: true });
    }
    setRecibido("");
    hoja.current?.showModal();
  }

  async function emitir(e: React.FormEvent<HTMLFormElement>) {
    e.preventDefault();
    const f = new FormData(e.currentTarget);
    const nombre = String(f.get("nombre") ?? "").trim() || null;
    const correo = String(f.get("correo") ?? "").trim() || null;
    const receptor = { tipoDocumento: null, numDocumento: null, nrc: null, nombre, codActividad: null, descActividad: null, direccion: null, telefono: null, correo };
    setBusy(true); setError(null); setConfig(null);
    try {
      const r = await api<{ codigo_generacion: string; numero_control: string; estado: string }>("dtes/01/emit", "POST", {
        punto_venta_id: pvId, dte: construirDocumento("01", { receptor, items, pago: { codigo: pago } }),
      });
      guardar(PAGO_KEY, pago); guardar(PV_KEY, pvId);
      hoja.current?.close();
      setHecho({ codigo: r.codigo_generacion, numero: r.numero_control, estado: r.estado, total, correo });
      setTicket([]);
    } catch (err) {
      const a = err as ApiError;
      hoja.current?.close();
      if (a.data?.tipo === "configuracion") setConfig({ mensaje: a.message, faltantes: a.data.faltantes as string[] | undefined, ambiente: a.data.ambiente as string | undefined });
      else setError({ mensaje: a.message, issues: Array.isArray(a.data?.errors) ? a.data.errors as Issue[] : undefined,
        codigo: typeof a.data?.codigo_generacion === "string" ? a.data.codigo_generacion : undefined });
    } finally {
      setBusy(false);
    }
  }

  async function agregar(e: React.FormEvent<HTMLFormElement>) {
    e.preventDefault();
    const form = e.currentTarget;
    const f = new FormData(form);
    try {
      const it = await api<ItemGuardado>("items", "POST", { // saved without IVA, 6 decimals (same as the full form)
        descripcion: String(f.get("descripcion")).trim(), tipoItem: 2, uniMedida: 59, precio: Math.round((Number(f.get("precio")) / 1.13) * 1e6) / 1e6, rapido: true,
      });
      setServicios((s) => [...s.filter((x) => x.id !== it.id), it].sort((a, b) => a.descripcion.localeCompare(b.descripcion, "es")));
      form.reset();
    } catch (err) {
      setError({ mensaje: (err as ApiError).message });
    }
  }

  if (hecho) {
    const pdf = `/api/proxy/dtes/${encodeURIComponent(hecho.codigo)}/pdf`;
    const ok = hecho.estado === "PROCESADO" || hecho.estado === "CONTINGENCIA";
    return (
      <div className="card mx-auto max-w-lg space-y-4 text-center">
        <p role="status" className={`text-sm font-medium ${ok ? "text-green-700 dark:text-green-400" : "text-amber-700 dark:text-amber-300"}`}>
          {hecho.estado === "PROCESADO" ? "Factura emitida" : hecho.estado === "CONTINGENCIA" ? "Factura emitida en contingencia (se enviará a Hacienda después)" : `Estado: ${hecho.estado}`}
        </p>
        <p className="text-4xl font-semibold tabular-nums text-text-primary">{money(hecho.total)}</p>
        <p className="font-mono text-xs break-all text-text-tertiary">{hecho.numero}</p>
        <div className="flex flex-wrap justify-center gap-2">
          <a href={pdf} target="_blank" rel="noopener" className="btn-ghost h-11">Ver PDF</a>
          <Link href={`/dtes/${encodeURIComponent(hecho.codigo)}`} className="btn-ghost h-11">Ver documento</Link>
          {ok && <EnviarCliente codigo={hecho.codigo} correo={hecho.correo} />}
        </div>
        <button type="button" className="btn h-12 w-full text-base" onClick={() => setHecho(null)} autoFocus>Nuevo cobro</button>
      </div>
    );
  }

  return (
    <div className="space-y-4 pb-24 lg:pb-0">
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 className="h1">Cobro rápido</h1>
          <p className="text-sm text-text-tertiary">Toque los servicios, cobre y listo: se emite una Factura a consumidor final{local ? " (modo local simulado)" : ""}.</p>
        </div>
        {puntos.length > 1 && (
          <label className="text-sm"><span className="label">Punto de venta</span>
            <select value={pvId} onChange={(e) => { setPvId(e.target.value); guardar(PV_KEY, e.target.value); }} className="input h-10">
              {puntos.map((p) => <option key={p.id} value={p.id}>{p.label}</option>)}
            </select></label>
        )}
      </div>

      {cajaAbierta && !cajaAbierta.includes(pvId) && (
        <p role="status" className="rounded-lg border border-card-border bg-background-gray-primary p-3 text-sm text-text-secondary">
          La caja de este punto de venta no está abierta: puede cobrar igual, pero estas ventas no entrarán en ningún corte. <Link href="/caja" className="underline">Abrir caja</Link>
        </p>
      )}
      {contingencia && (
        <p role="status" className="rounded-lg border border-orange-300 bg-orange-50 p-3 text-sm text-orange-800 dark:border-orange-500/40 dark:bg-orange-500/10 dark:text-orange-200">
          Contingencia activa en este punto de venta: las facturas se firman y se guardan, y se envían a Hacienda cuando termine. <Link href="/contingencia" className="underline">Ver contingencia</Link>
        </p>
      )}
      {config && <ConfigPendiente faltantes={config.faltantes} mensaje={config.mensaje} ambiente={config.ambiente} />}
      {error && (
        <div role="alert" className="rounded-lg border border-red-300 bg-red-50 p-3 text-sm text-red-700 dark:border-red-500/40 dark:bg-red-500/10 dark:text-red-300">
          <p>{error.mensaje}{error.completo && <> <Link href="/emitir" className="underline">Ir al formulario</Link></>}</p>
          {error.issues && <ul className="mt-1 list-disc pl-5 font-mono text-xs">{error.issues.map((i) => <li key={i.path + i.message}>{i.path}: {i.message}</li>)}</ul>}
          {error.codigo && <Link href={`/dtes/${encodeURIComponent(error.codigo)}`} className="underline">Ver el documento</Link>}
        </div>
      )}

      <div className="grid gap-4 lg:grid-cols-[1fr_22rem] lg:items-start">
        <section aria-label="Servicios">
          <label className="mb-3 block max-w-sm text-sm"><span className="label">Código de barras</span>
            <input onKeyDown={escanear} inputMode="text" autoComplete="off" maxLength={25} className="input h-10" placeholder="Escanee o escriba el código y presione Enter" /></label>
          {servicios.length ? (
            <div className="grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-4">
              {servicios.map((s) => {
                const n = ticket.find((l) => l.item.id === s.id)?.cantidad ?? 0;
                return (
                  <button key={s.id} type="button" onClick={() => sumar(s, 1)} aria-label={`Agregar ${s.descripcion}, ${money(conIva(s.precio))}`}
                    className={`relative flex min-h-24 flex-col justify-between rounded-xl border p-3 text-left transition active:scale-[0.97] ${n ? "border-brand-500 bg-brand-500/5 ring-2 ring-brand-500/30" : "border-card-border bg-card-background hover:bg-background-gray-primary"}`}>
                    <span className="line-clamp-2 pr-6 text-sm font-medium text-text-primary">{s.descripcion}</span>
                    <span className="mt-2 text-lg font-semibold tabular-nums text-text-primary">{money(conIva(s.precio))}</span>
                    {n > 0 && <span aria-hidden className="absolute right-2 top-2 rounded-full bg-brand-500 px-2 text-xs font-semibold leading-6 text-white">{n}</span>}
                  </button>
                );
              })}
            </div>
          ) : (
            <div className="card space-y-1 text-sm">
              <p className="font-medium text-text-primary">Todavía no hay servicios en Cobro rápido</p>
              <p className="text-text-tertiary">Agréguelos aquí abajo o marque «Mostrar como botón en Cobro rápido» en <Link href="/items" className="underline">{freelance ? "Servicios" : "Productos y servicios"}</Link>.</p>
            </div>
          )}
          <details className="mt-3" open={!servicios.length}>
            <summary className="cursor-pointer text-sm text-brand-600 dark:text-brand-300">Agregar servicio</summary>
            <form onSubmit={agregar} className="mt-2 flex flex-wrap items-end gap-2">
              <label className="min-w-0 flex-1 text-sm"><span className="label">Descripción</span>
                <input name="descripcion" required maxLength={1000} className="input h-10" placeholder="Corte de cabello" /></label>
              <label className="w-36 text-sm"><span className="label">Precio con IVA</span>
                <input name="precio" type="number" step="0.01" min="0.01" required inputMode="decimal" className="input h-10" placeholder="5.00" /></label>
              <button className="btn h-10">Agregar</button>
            </form>
          </details>
        </section>

        <aside aria-label="Cuenta" className="card space-y-3 lg:sticky lg:top-4">
          <div className="flex items-center justify-between">
            <h2 className="font-medium text-text-primary">Cuenta</h2>
            {ticket.length > 0 && <button type="button" className="text-sm text-text-tertiary hover:text-red-600" onClick={() => cambiar(() => [])}>Vaciar</button>}
          </div>
          {ticket.length ? (
            <ul className="divide-y divide-card-border">
              {ticket.map(({ item, cantidad }) => (
                <li key={item.id} className="flex items-center gap-2 py-2">
                  <span className="min-w-0 flex-1 text-sm"><span className="line-clamp-1">{item.descripcion}</span>
                    <span className="text-xs tabular-nums text-text-tertiary">{money(conIva(item.precio) * cantidad)}</span></span>
                  <button type="button" className="btn-ghost size-10 p-0 text-lg" onClick={() => sumar(item, -1)} aria-label={`Quitar uno de ${item.descripcion}`}>−</button>
                  <span className="w-6 text-center tabular-nums">{cantidad}</span>
                  <button type="button" className="btn-ghost size-10 p-0 text-lg" onClick={() => sumar(item, 1)} aria-label={`Agregar uno de ${item.descripcion}`}>+</button>
                </li>
              ))}
            </ul>
          ) : <p className="text-sm text-text-tertiary">Toque un servicio para agregarlo.</p>}
          <div className="flex items-baseline justify-between border-t border-card-border pt-3">
            <span className="text-sm text-text-secondary">Total (IVA incluido)</span>
            <span className="text-2xl font-semibold tabular-nums text-text-primary">{money(total)}</span>
          </div>
          <button type="button" className="btn hidden h-12 w-full text-base lg:inline-flex" disabled={!ticket.length} onClick={abrirCobro}>Cobrar {money(total)}</button>
        </aside>
      </div>

      {/* Phone/tablet: the pay button stays under the thumb. */}
      <div className="fixed inset-x-0 bottom-0 z-20 border-t border-card-border bg-card-background p-3 lg:hidden">
        <button type="button" className="btn h-12 w-full text-base" disabled={!ticket.length} onClick={abrirCobro}>
          Cobrar {money(total)}{unidades ? ` · ${unidades} ${unidades === 1 ? "servicio" : "servicios"}` : ""}
        </button>
      </div>

      <dialog ref={hoja} aria-labelledby="cobro-titulo" className="m-auto w-[calc(100%-2rem)] max-w-md rounded-2xl bg-card-background p-0 text-text-primary backdrop:bg-black/50">
        <form onSubmit={emitir} className="space-y-4 p-5">
          <div className="flex items-baseline justify-between">
            <h2 id="cobro-titulo" className="text-lg font-semibold">Cobrar</h2>
            <span className="text-2xl font-semibold tabular-nums">{money(total)}</span>
          </div>
          <fieldset>
            <legend className="label">Forma de pago</legend>
            <div className="grid grid-cols-2 gap-2">
              {pagos.filter((p) => PRINCIPALES.includes(p.codigo)).map((p) => (
                <button key={p.codigo} type="button" onClick={() => setPago(p.codigo)} aria-pressed={pago === p.codigo}
                  className={`h-12 rounded-lg border text-sm font-medium ${pago === p.codigo ? "border-brand-500 bg-brand-500 text-white" : "border-card-border hover:bg-background-gray-primary"}`}>
                  {ETIQUETA[p.codigo] ?? p.valor}
                </button>
              ))}
            </div>
            <select aria-label="Otra forma de pago" value={PRINCIPALES.includes(pago) ? "" : pago} onChange={(e) => e.target.value && setPago(e.target.value)} className="input mt-2 h-10">
              <option value="">Otra forma de pago…</option>
              {pagos.filter((p) => !PRINCIPALES.includes(p.codigo)).map((p) => <option key={p.codigo} value={p.codigo}>{p.valor}</option>)}
            </select>
          </fieldset>
          {pago === "01" && (
            <div className="flex items-end gap-3">
              <label className="flex-1 text-sm"><span className="label">Recibido (opcional)</span>
                <input type="number" step="0.01" min="0" inputMode="decimal" value={recibido} onChange={(e) => setRecibido(e.target.value)} className="input h-10" /></label>
              <p className="pb-2 text-sm">Cambio: <b className="tabular-nums">{cambio === null ? "—" : money(cambio)}</b></p>
            </div>
          )}
          <details>
            <summary className="cursor-pointer text-sm text-text-secondary">Cliente (opcional, para enviarle la factura)</summary>
            <div className="mt-2 grid gap-2 sm:grid-cols-2">
              <label className="text-sm"><span className="label">Nombre</span><input name="nombre" maxLength={250} className="input h-10" /></label>
              <label className="text-sm"><span className="label">Correo</span><input name="correo" type="email" maxLength={100} className="input h-10" /></label>
            </div>
          </details>
          <div className="flex gap-2">
            <button type="button" className="btn-ghost h-12 flex-1" onClick={() => hoja.current?.close()}>Volver</button>
            <button className="btn h-12 flex-[2] text-base" disabled={busy}>
              {busy ? "Emitiendo…" : contingencia ? "Emitir en contingencia" : local ? "Emitir (simulado local)" : "Emitir factura"}
            </button>
          </div>
        </form>
      </dialog>
    </div>
  );
}
