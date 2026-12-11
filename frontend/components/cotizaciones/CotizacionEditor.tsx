"use client";

import LineItems from "@/components/emision/LineItems";
import SearchPicker from "@/components/SearchPicker";
import type { Cliente, Cotizacion } from "@/lib/api-server";
import type { Catalogos } from "@/lib/catalogos";
import { api, ApiError } from "@/lib/client";
import { r2, type Item } from "@/lib/dte";
import { useRouter } from "next/navigation";
import { useState } from "react";

type ClienteCot = Cotizacion["cliente"];
const money = (n: number) => n.toLocaleString("es-SV", { style: "currency", currency: "USD" });
const hoyMas = (dias: number) => new Date(Date.now() + dias * 864e5).toLocaleDateString("en-CA", { timeZone: "America/El_Salvador" });
const nuevaLinea = (): Item => ({ descripcion: "", cantidad: 1, precioUni: 0, montoDescu: 0, tipoItem: 2, uniMedida: 59 });

/** Draft editor (new or BORRADOR/POR_APROBAR): client, title, scope, lines (prices without IVA), conditions, validity. */
export default function CotizacionEditor({ inicial, cat }: { inicial?: Cotizacion; cat: Catalogos }) {
  const router = useRouter();
  const [clienteId, setClienteId] = useState<string | null>(inicial?.cliente_id ?? null);
  const [cliente, setCliente] = useState<ClienteCot>(inicial?.cliente ?? { nombre: "", tipo: "consumidor" });
  const [items, setItems] = useState<Item[]>(inicial?.items.map((i) => ({ ...i, montoDescu: i.montoDescu ?? 0, guardado: true })) ?? [nuevaLinea()]);
  const [busy, setBusy] = useState(false);
  const [errores, setErrores] = useState<string[]>([]);
  const set = (patch: Partial<ClienteCot>) => setCliente((c) => ({ ...c, ...patch }));

  const subtotal = r2(items.reduce((s, i) => s + i.cantidad * i.precioUni - i.montoDescu, 0));
  const iva = cliente.tipo === "extranjero" ? 0 : r2(subtotal * 0.13);

  function elegir(c: Cliente | null) {
    if (!c) { setClienteId(null); return; }
    setClienteId(c.id);
    setCliente({ nombre: c.nombre, tipo: c.tipo === "contribuyente" ? "contribuyente" : "consumidor", nit: c.nit ?? null, nrc: c.nrc ?? null,
      tipoDocumento: c.tipoDocumento ?? null, numDocumento: c.numDocumento ?? null, correo: c.correo ?? null, telefono: c.telefono ?? null });
  }

  async function guardar(e: React.FormEvent<HTMLFormElement>) {
    e.preventDefault();
    const f = new FormData(e.currentTarget);
    const limpio = Object.fromEntries(Object.entries(cliente).map(([k, v]) => [k, typeof v === "string" ? v.trim() || null : v]));
    const body = {
      cliente_id: clienteId, cliente: limpio, titulo: String(f.get("titulo") ?? "").trim(), alcance: String(f.get("alcance") ?? "").trim() || null,
      condiciones: String(f.get("condiciones") ?? "").trim() || null, valida_hasta: String(f.get("valida_hasta")),
      items: items.map(({ descripcion, codigo, cantidad, precioUni, montoDescu, tipoItem, uniMedida }) => ({ descripcion, codigo: codigo ?? null, cantidad, precioUni, montoDescu, tipoItem, uniMedida })),
    };
    setBusy(true); setErrores([]);
    try {
      const q = await api<Cotizacion>(inicial ? `cotizaciones/${inicial.id}` : "cotizaciones", inicial ? "PUT" : "POST", body);
      router.push(`/cotizaciones/${q.id}`);
      router.refresh();
      if (inicial) setBusy(false); // same page: it does not remount, so the button must come back
    } catch (err) {
      const a = err as ApiError;
      setErrores(a.errors ? Object.values(a.errors).map((m) => m[0]) : [a.message]);
      setBusy(false);
    }
  }

  return (
    <form onSubmit={guardar} className="space-y-4">
      <section className="card space-y-3">
        <h2 className="font-medium text-text-primary">Cliente</h2>
        <SearchPicker<Cliente> className="min-w-64" label="Buscar cliente guardado" path="clientes" placeholder="Nombre, NIT o documento…"
          onPick={elegir} textOf={(c) => c.nombre}
          render={(c) => <span className="flex justify-between gap-3"><span className="font-medium">{c.nombre}</span><span className="text-xs text-text-tertiary">{c.nit ? `NIT ${c.nit}` : c.numDocumento ?? ""}</span></span>} />
        <div className="grid gap-3 sm:grid-cols-3">
          <label className="text-sm sm:col-span-2"><span className="label">Nombre o razón social</span>
            <input required maxLength={250} value={cliente.nombre} onChange={(e) => set({ nombre: e.target.value })} className="input" /></label>
          <label className="text-sm"><span className="label">Tipo de cliente</span>
            <select value={cliente.tipo} onChange={(e) => set({ tipo: e.target.value as ClienteCot["tipo"] })} className="input">
              <option value="consumidor">Consumidor final (Factura)</option>
              <option value="contribuyente">Contribuyente (Crédito Fiscal)</option>
              <option value="extranjero">En el extranjero (Exportación, sin IVA)</option>
            </select></label>
          {cliente.tipo === "contribuyente" ? <>
            <label className="text-sm"><span className="label">NIT</span><input value={cliente.nit ?? ""} onChange={(e) => set({ nit: e.target.value })} inputMode="numeric" pattern="\d{9}|\d{14}" title="9 o 14 dígitos, sin guiones" className="input" /></label>
            <label className="text-sm"><span className="label">NRC</span><input value={cliente.nrc ?? ""} onChange={(e) => set({ nrc: e.target.value })} inputMode="numeric" pattern="\d{1,8}" className="input" /></label>
          </> : cliente.tipo === "consumidor" ? (
            <label className="text-sm"><span className="label">DUI u otro documento (opcional)</span>
              <input value={cliente.numDocumento ?? ""} onChange={(e) => set({ numDocumento: e.target.value, tipoDocumento: e.target.value ? cliente.tipoDocumento ?? "13" : null })} className="input" /></label>
          ) : null}
          <label className="text-sm"><span className="label">Correo (para enviarle la cotización)</span>
            <input type="email" value={cliente.correo ?? ""} onChange={(e) => set({ correo: e.target.value })} className="input" /></label>
          <label className="text-sm"><span className="label">Teléfono</span>
            <input value={cliente.telefono ?? ""} onChange={(e) => set({ telefono: e.target.value })} className="input" /></label>
        </div>
      </section>

      <section className="card space-y-3">
        <label className="block text-sm"><span className="label">Título</span>
          <input name="titulo" required maxLength={200} defaultValue={inicial?.titulo} placeholder="Desarrollo de sistema de inventario" className="input" /></label>
        <label className="block text-sm"><span className="label">Alcance y descripción del trabajo (opcional)</span>
          <textarea name="alcance" maxLength={5000} rows={5} defaultValue={inicial?.alcance ?? ""} className="input" placeholder={"Fase 1: análisis…\nFase 2: diseño…\nEntregables…"} /></label>
      </section>

      <section className="card space-y-3">
        <h2 className="font-medium text-text-primary">Detalle (precios sin IVA)</h2>
        <LineItems items={items} onChange={setItems} cat={cat} preciosConIva={false} etiquetaPrecio="Precio unit. (sin IVA)" nuevaLinea={nuevaLinea} />
        <div className="ml-auto max-w-xs space-y-1 text-sm">
          <p className="flex justify-between"><span>Subtotal</span><span className="tabular-nums">{money(subtotal)}</span></p>
          <p className="flex justify-between"><span>IVA {cliente.tipo === "extranjero" ? "(exportación 0%)" : "13%"}</span><span className="tabular-nums">{money(iva)}</span></p>
          <p className="flex justify-between border-t border-card-border pt-1 font-semibold"><span>Total</span><span className="tabular-nums">{money(r2(subtotal + iva))}</span></p>
        </div>
      </section>

      <section className="card grid gap-3 sm:grid-cols-3">
        <label className="text-sm sm:col-span-2"><span className="label">Condiciones (forma de pago, entrega, garantía…)</span>
          <textarea name="condiciones" maxLength={2000} rows={3} defaultValue={inicial?.condiciones ?? ""} className="input" placeholder="50% de anticipo y 50% contra entrega. Entrega en 6 semanas." /></label>
        <label className="text-sm"><span className="label">Válida hasta</span>
          <input type="date" name="valida_hasta" required min={hoyMas(0)} defaultValue={inicial?.valida_hasta ?? hoyMas(15)} className="input" /></label>
      </section>

      {errores.length > 0 && <ul role="alert" className="list-disc rounded-lg border border-red-300 bg-red-50 p-3 pl-7 text-sm text-red-700 dark:border-red-500/40 dark:bg-red-500/10 dark:text-red-300">{errores.map((e) => <li key={e}>{e}</li>)}</ul>}
      <button className="btn h-11" disabled={busy}>{busy ? "Guardando…" : inicial ? "Guardar cambios" : "Guardar borrador"}</button>
    </form>
  );
}
