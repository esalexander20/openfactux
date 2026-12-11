"use client";

import CatalogCombobox from "@/components/catalogos/CatalogCombobox";
import CatalogSelect from "@/components/catalogos/CatalogSelect";
import DireccionFields from "@/components/catalogos/DireccionFields";
import Field from "@/components/Field";
import type { Cliente } from "@/lib/api-server";
import type { Catalogos } from "@/lib/catalogos";
import { useState } from "react";

/** Receptor data: consumidor final (Factura) or contribuyente (Crédito Fiscal). */
export default function ClienteFields({ c, cat }: { c?: Partial<Cliente>; cat: Catalogos }) {
  const [tipo, setTipo] = useState<"consumidor" | "contribuyente">(c?.tipo ?? "consumidor");
  const contrib = tipo === "contribuyente";

  return (
    <div className="space-y-4">
      <div role="radiogroup" aria-label="Tipo de cliente" className="grid gap-2 sm:grid-cols-2">
        {([["consumidor", "Consumidor final", "Persona o empresa sin NRC · Factura (01)"], ["contribuyente", "Contribuyente", "Con NIT y NRC · Crédito Fiscal (03)"]] as const).map(([v, t, d]) => (
          <label key={v} className={`cursor-pointer rounded-xl border p-3 ${tipo === v ? "border-brand-500 bg-brand-500/5" : "border-card-border"}`}>
            <input type="radio" name="tipo" value={v} checked={tipo === v} onChange={() => setTipo(v)} className="sr-only" />
            <span className="block text-sm font-medium text-text-primary">{t}</span>
            <span className="block text-xs text-text-tertiary">{d}</span>
          </label>
        ))}
      </div>
      <div className="grid gap-3 sm:grid-cols-2">
        <Field label={contrib ? "Nombre o razón social" : "Nombre"} name="nombre" defaultValue={c?.nombre} required maxLength={250} />
        <Field label="Nombre comercial" name="nombreComercial" defaultValue={c?.nombreComercial ?? ""} maxLength={150} />
        {contrib ? (
          <>
            <Field label="NIT" name="nit" defaultValue={c?.nit ?? ""} required pattern="\d{9}|\d{14}" maxLength={14} inputMode="numeric" />
            <Field label="NRC" name="nrc" defaultValue={c?.nrc ?? ""} required pattern="\d{1,8}" inputMode="numeric" />
            <CatalogCombobox label="Actividad económica" name="codActividad" items={cat["CAT-019"].items} defaultValue={c?.codActividad} isRequired fillDescInto="descActividad" />
            <Field label="Descripción de la actividad" name="descActividad" defaultValue={c?.descActividad ?? ""} required maxLength={150} />
          </>
        ) : (
          <>
            <CatalogSelect label="Tipo de documento" name="tipoDocumento" items={cat["CAT-022"].items} defaultValue={c?.tipoDocumento ?? "13"} />
            <Field label="Número de documento" name="numDocumento" defaultValue={c?.numDocumento ?? ""} maxLength={20} />
          </>
        )}
        <Field label="Teléfono" name="telefono" defaultValue={c?.telefono ?? ""} minLength={8} maxLength={30} inputMode="tel" />
        <Field label="Correo (recibe sus facturas)" name="correo" type="email" defaultValue={c?.correo ?? ""} maxLength={100} required={contrib} />
      </div>
      <DireccionFields key={tipo} cat={cat} value={c?.direccion} prefix="direccion" required={contrib} />
      {contrib && (
        <label className="flex items-center gap-2 text-sm text-text-secondary">
          <input type="checkbox" name="gran_contribuyente" defaultChecked={c?.gran_contribuyente} />
          Gran contribuyente: retiene 1% de IVA en sus facturas
        </label>
      )}
    </div>
  );
}
