"use client";

import type { ItemGuardado } from "@/lib/api-server";
import type { Catalogos } from "@/lib/catalogos";
import { apiGetClient } from "@/lib/client";
import { precioPara, r2, type Item } from "@/lib/dte";
import { useEffect, useState } from "react";

type Props = {
  items: Item[];
  onChange: (items: Item[]) => void;
  cat: Catalogos;
  preciosConIva: boolean;
  /** Price label that says whether IVA is included, e.g. "Precio unit. (con IVA)". */
  etiquetaPrecio: string;
  /** Label of the per-line amount: "Subtotal" for sales, "Compra" for sujeto excluido. */
  etiquetaMonto?: string;
  nuevaLinea: () => Item;
  /** Resolves true when saved, so the line hides its "Guardar" button. */
  guardarComo?: (it: Item) => Promise<boolean>;
};

const money = (n: number) => n.toLocaleString("es-SV", { style: "currency", currency: "USD" });
/** Number inputs start at 0 / 1: selecting on focus lets the user type over it instead of deleting it first.
 *  The first mouseup after focus would clear that selection in Safari, so it is skipped once. */
const seleccion = {
  onFocus: (e: React.FocusEvent<HTMLInputElement>) => { e.currentTarget.select(); e.currentTarget.dataset.recien = "1"; },
  onMouseUp: (e: React.MouseEvent<HTMLInputElement>) => { if (e.currentTarget.dataset.recien) { e.preventDefault(); delete e.currentTarget.dataset.recien; } },
  onBlur: (e: React.FocusEvent<HTMLInputElement>) => { delete e.currentTarget.dataset.recien; },
};

/** Card-based line editor: every field has a visible label and enough room at any width (WCAG 1.4.10 reflow).
 *  data-path mirrors Hacienda's JSON path so validation messages land on the right control. */
export default function LineItems({ items, onChange, cat, preciosConIva, etiquetaPrecio, etiquetaMonto = "Subtotal", nuevaLinea, guardarComo }: Props) {
  const set = (i: number, patch: Partial<Item>) => onChange(items.map((x, j) => (j === i ? { ...x, ...patch } : x)));
  const tipos = cat["CAT-011"].items.filter((t) => t.codigo !== "4");
  const nombreTipo = (c: number) => (c === 3 ? "Bienes y servicios" : tipos.find((t) => +t.codigo === c)?.valor ?? "—");
  const unidad = (c: number) => cat["CAT-014"].items.find((u) => +u.codigo === c)?.valor.replace(/\s+\d+(,\s*\d+)*$/, "") ?? "—";

  return (
    <div className="space-y-3">
      {items.map((it, i) => {
        const p = `cuerpoDocumento.${i}`;
        return (
          <fieldset key={i} data-path={p} data-etiqueta={`Línea ${i + 1}`} className="rounded-xl border border-card-border bg-card-background p-4">
            <legend className="sr-only">Línea {i + 1}</legend>

            <Descripcion value={it.descripcion} path={`${p}.descripcion`} etiqueta={items.length > 1 ? `Línea ${i + 1} · Descripción` : "Descripción"}
              onText={(descripcion) => set(i, { descripcion, guardado: false, codigo: null })}
              onPick={(x) => set(i, { descripcion: x.descripcion, codigo: x.codigo ?? null, tipoItem: x.tipoItem, uniMedida: x.uniMedida, precioUni: preciosConIva ? precioPara("01", x.precio) : precioPara("03", x.precio), guardado: true })}
              precioDe={(x) => money(preciosConIva ? precioPara("01", x.precio) : x.precio)} />

            <div className="form-grid mt-3 grid-cols-2 lg:grid-cols-4">
              <label className="block">
                <span className="label">Cantidad</span>
                <input type="number" inputMode="decimal" min="0.00000001" step="any" required className="input text-right" value={it.cantidad}
                  data-path={`${p}.cantidad`} {...seleccion} onChange={(e) => set(i, { cantidad: +e.target.value })} />
              </label>
              <label className="block">
                <span className="label">{etiquetaPrecio}</span>
                <input type="number" inputMode="decimal" min="0" step="0.01" required className="input text-right" value={it.precioUni}
                  data-path={`${p}.precioUni`} {...seleccion} onChange={(e) => set(i, { precioUni: +e.target.value, guardado: false })} />
              </label>
              <label className="block">
                <span className="label">Descuento</span>
                <input type="number" inputMode="decimal" min="0" max={r2(it.cantidad * it.precioUni)} step="0.01" className="input text-right" value={it.montoDescu}
                  title="No puede ser mayor que cantidad × precio" data-path={`${p}.montoDescu`} {...seleccion} onChange={(e) => set(i, { montoDescu: +e.target.value })} />
              </label>
              <div>
                <span className="label">{etiquetaMonto}</span>
                <p className="flex h-11 items-center justify-end rounded-lg bg-background-gray-primary/60 px-3.5 font-mono text-sm font-semibold text-text-primary">
                  {money(r2(it.cantidad * it.precioUni - it.montoDescu))}
                </p>
              </div>
            </div>

            <div className="mt-3 flex flex-wrap items-start justify-between gap-x-4 gap-y-2">
              {/* Rarely changed: defaults per company, opened on demand (or by a validation message). */}
              <details className="min-w-0 flex-1">
                <summary className="cursor-pointer text-sm text-text-tertiary hover:text-text-secondary">
                  {nombreTipo(it.tipoItem)} · {unidad(it.uniMedida)} <span className="font-medium text-brand-500">cambiar</span>
                </summary>
                <div className="form-grid mt-3 sm:grid-cols-2">
                  <label className="block">
                    <span className="label">Tipo</span>
                    <select className="input" value={it.tipoItem} data-path={`${p}.tipoItem`} onChange={(e) => set(i, { tipoItem: +e.target.value, guardado: false })}>
                      {tipos.map((t) => <option key={t.codigo} value={t.codigo}>{t.codigo === "3" ? "Bienes y servicios" : t.valor}</option>)}
                    </select>
                  </label>
                  <label className="block">
                    <span className="label">Unidad</span>
                    <select className="input" value={it.uniMedida} data-path={`${p}.uniMedida`} onChange={(e) => set(i, { uniMedida: +e.target.value, guardado: false })}>
                      {cat["CAT-014"].items.map((u) => <option key={u.codigo} value={u.codigo}>{u.valor.replace(/\s+\d+(,\s*\d+)*$/, "")}</option>)}
                    </select>
                  </label>
                </div>
              </details>
              <div className="flex items-center gap-4">
                {guardarComo && !it.guardado && it.descripcion.trim() && it.precioUni > 0 && (
                  <button type="button" className="text-sm font-medium text-brand-500 hover:underline"
                    onClick={async () => { if (await guardarComo(it)) set(i, { guardado: true }); }}>
                    Guardar para reutilizar
                  </button>
                )}
                {items.length > 1 && (
                  <button type="button" className="text-sm font-medium text-red-600 hover:underline dark:text-red-400"
                    onClick={() => onChange(items.filter((_, j) => j !== i))} aria-label={`Quitar línea ${i + 1}`}>
                    Quitar
                  </button>
                )}
              </div>
            </div>
          </fieldset>
        );
      })}
      <button type="button" className="btn-ghost w-full border-dashed py-3" onClick={() => onChange([...items, nuevaLinea()])}>
        + Agregar línea
      </button>
    </div>
  );
}

/** One field for both: type a new description, or pick a saved product/service that matches what is typed. */
function Descripcion({ value, path, etiqueta, onText, onPick, precioDe }: {
  value: string; path: string; etiqueta: string; onText: (s: string) => void; onPick: (x: ItemGuardado) => void; precioDe: (x: ItemGuardado) => string;
}) {
  const [abierto, setAbierto] = useState(false);
  const [rows, setRows] = useState<ItemGuardado[]>([]);
  const q = value.trim();

  useEffect(() => {
    if (!abierto || q.length < 2) return;
    const ctrl = new AbortController();
    const t = setTimeout(() => {
      apiGetClient<ItemGuardado[]>(`items?q=${encodeURIComponent(q.slice(0, 50))}`, ctrl.signal)
        .then((r) => setRows(r.filter((x) => x.descripcion !== value).slice(0, 8))).catch(() => {});
    }, 200); // debounce typing
    return () => { clearTimeout(t); ctrl.abort(); };
  }, [q, value, abierto]);

  // Rows can be from the previous keystroke: keep only those matching the current text, one per description.
  const visibles = abierto && q.length >= 2
    ? rows.filter((x, k) => (x.descripcion.toLowerCase().includes(q.toLowerCase()) || x.codigo === q.trim()) // a scanned bar code matches its item
        && rows.findIndex((y) => y.descripcion.trim().toLowerCase() === x.descripcion.trim().toLowerCase()) === k)
    : [];
  const mover = (e: React.KeyboardEvent<HTMLElement>, paso: 1 | -1) => {
    const botones = [...(e.currentTarget.closest("[data-sugerencias]")?.querySelectorAll<HTMLButtonElement>("li button") ?? [])];
    const k = botones.indexOf(document.activeElement as HTMLButtonElement);
    e.preventDefault();
    if (k + paso < 0) e.currentTarget.closest("[data-sugerencias]")?.querySelector("textarea")?.focus();
    else botones[Math.min(k + paso, botones.length - 1)]?.focus();
  };
  return (
    <div className="relative" data-sugerencias onBlur={(e) => { if (!e.currentTarget.contains(e.relatedTarget)) setAbierto(false); }}
      onKeyDown={(e) => {
        if (e.key === "Escape") setAbierto(false);
        else if (e.key === "ArrowDown" && visibles.length) mover(e, 1); // from the field into the list, then down it
        else if (e.key === "ArrowUp" && e.target instanceof HTMLButtonElement) mover(e, -1); // up the list, back to the field
      }}>
      <label className="block">
        <span className="label">{etiqueta}</span>
        <textarea className="input block min-h-11 resize-y" rows={1} required maxLength={1000} value={value} data-path={path}
          placeholder="Escriba o busque uno guardado…"
          onFocus={() => setAbierto(true)} onChange={(e) => { onText(e.target.value); setAbierto(true); }} />
      </label>
      {visibles.length > 0 && (
        <ul aria-label="Productos y servicios guardados" className="absolute inset-x-0 top-full z-20 mt-1 max-h-72 overflow-auto rounded-lg border border-card-border bg-card-background p-1 shadow-lg">
          <li className="px-3 pb-1 pt-2 text-xs text-text-tertiary">Guardados que coinciden</li>
          {visibles.slice(0, 5).map((x) => (
            <li key={x.id}>
              {/* mousedown keeps the focus in the field: Safari does not focus buttons on click, so the list would close first */}
              <button type="button" onMouseDown={(e) => e.preventDefault()} className="flex w-full justify-between gap-3 rounded-md px-3 py-2 text-left text-sm text-text-primary hover:bg-background-gray-primary focus:bg-background-gray-primary focus:outline-none"
                onClick={() => { onPick(x); setAbierto(false); }}>
                <span>{x.descripcion}</span><span className="font-mono text-xs text-text-tertiary">{precioDe(x)}</span>
              </button>
            </li>
          ))}
        </ul>
      )}
    </div>
  );
}
