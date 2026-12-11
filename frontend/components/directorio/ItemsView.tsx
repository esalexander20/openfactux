"use client";

import ExcelAcciones from "@/components/excel/ExcelAcciones";
import CatalogSelect from "@/components/catalogos/CatalogSelect";
import Directorio from "@/components/directorio/Directorio";
import Field from "@/components/Field";
import type { ItemGuardado } from "@/lib/api-server";
import type { Catalogos } from "@/lib/catalogos";
import { conIva } from "@/lib/dte";

export default function ItemsView({ rows, q, cat, freelance, editable, inventario = false }: { rows: ItemGuardado[]; q: string; cat: Catalogos; freelance: boolean; editable: boolean; inventario?: boolean }) {
  const unidad = Object.fromEntries(cat["CAT-014"].items.map((u) => [u.codigo, u.valor]));
  const money = (n: number) => `$${n.toFixed(2)}`;

  return (
    <Directorio<ItemGuardado & Record<string, unknown>>
      editable={editable} acciones={<ExcelAcciones tipo="productos" importa={editable} />} titulo={freelance ? "Servicios" : "Productos y servicios"} singular={freelance ? "servicio" : "producto o servicio"} path="items"
      rows={rows as (ItemGuardado & Record<string, unknown>)[]} q={q}
      vacio={{ titulo: freelance ? "Guarde los servicios que factura" : "Guarde sus productos y servicios", texto: "Al emitir, agréguelos con un clic: descripción, unidad y precio quedan listos." }}
      columns={[
        { label: "Descripción", render: (r) => <span className="font-medium">{r.codigo && <span className="mr-2 font-mono text-xs font-normal text-text-tertiary">{r.codigo}</span>}{r.descripcion}{r.rapido && <span className="ml-2 rounded bg-brand-500/10 px-1.5 py-0.5 text-xs font-normal text-brand-600 dark:text-brand-300" title="Aparece en Cobro rápido">Cobro rápido</span>}</span> },
        { label: "Unidad", render: (r) => unidad[String(r.uniMedida)] ?? r.uniMedida },
        { label: "Precio sin IVA", className: "text-right font-mono", render: (r) => money(r.precio) },
        { label: "Con IVA (13%)", className: "text-right font-mono text-text-tertiary", render: (r) => money(conIva(r.precio)) },
      ]}
      renderForm={(r) => (
        <div className="grid gap-3 sm:grid-cols-2">
          <div className="sm:col-span-2"><Field label="Descripción" name="descripcion" defaultValue={r?.descripcion} required maxLength={1000} /></div>
          <CatalogSelect label="Tipo" name="tipoItem" items={cat["CAT-011"].items} defaultValue={String(r?.tipoItem ?? (freelance ? 2 : 1))} showCode={false} />
          <CatalogSelect label="Unidad de medida" name="uniMedida" items={cat["CAT-014"].items} defaultValue={String(r?.uniMedida ?? 59)} showCode={false} />
          <Field label="Precio unitario sin IVA (USD)" name="precio" type="number" step="any" min="0" defaultValue={r?.precio} required />
          <p className="self-end pb-2 text-xs text-text-tertiary">En una Factura (consumidor final) se usa el precio con IVA incluido; en un Crédito Fiscal, sin IVA.</p>
          <Field label="Código o código de barras (opcional)" name="codigo" defaultValue={r?.codigo ?? ""} maxLength={25} pattern="[A-Za-z0-9._\/\-]+"
            title="Letras, números, punto, guion o barra; sin espacios (máximo 25)" />
          <p className="self-end pb-2 text-xs text-text-tertiary">Aparece en la factura; con el lector de códigos puede buscar el producto al emitir y en Cobro rápido.</p>
          {inventario && <>
            <label className="flex items-center gap-2 text-sm">
              <input type="checkbox" name="controla_stock" defaultChecked={!!r?.controla_stock} className="size-4" /> Controlar existencias (inventario)
            </label>
            <Field label="Existencia mínima (aviso)" name="stock_minimo" type="number" step="any" min="0" defaultValue={r?.stock_minimo ?? ""} />
          </>}
          <label className="flex items-center gap-2 text-sm sm:col-span-2">
            <input type="checkbox" name="rapido" defaultChecked={!!r?.rapido} className="size-4" /> Mostrar como botón en Cobro rápido
          </label>
        </div>
      )}
    />
  );
}
