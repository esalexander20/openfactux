"use client";

import CatalogCombobox from "@/components/catalogos/CatalogCombobox";
import CatalogSelect from "@/components/catalogos/CatalogSelect";
import DireccionFields from "@/components/catalogos/DireccionFields";
import Field from "@/components/Field";
import type { Catalogos } from "@/lib/catalogos";
import type { TipoEmitible } from "@/lib/documentos";

type R = Record<string, any>; // eslint-disable-line @typescript-eslint/no-explicit-any

/** Receptor inputs for each DTE type. All fields are named "receptor.*" and read with formToObject. */
export function ReceptorCampos({ tipo, c, cat }: { tipo: TipoEmitible; c?: R | null; cat: Catalogos }) {
  const v = (k: string) => (c?.[k] ?? "") as string;

  if (tipo === "01") {
    return (
      <div className="space-y-3">
        <div className="form-grid sm:grid-cols-2 lg:grid-cols-3">
          <Field label="Nombre" name="receptor.nombre" defaultValue={v("nombre")} required maxLength={250} />
          <CatalogSelect label="Tipo de documento (opcional)" name="receptor.tipoDocumento" items={cat["CAT-022"].items} defaultValue={v("tipoDocumento") || "13"} />
          <Field label="N.º de documento (opcional)" name="receptor.numDocumento" defaultValue={v("numDocumento")} maxLength={20} />
          <Field label="Teléfono (opcional)" name="receptor.telefono" defaultValue={v("telefono")} minLength={8} maxLength={30} inputMode="tel" />
          <Field label="Correo (opcional)" name="receptor.correo" defaultValue={v("correo")} type="email" maxLength={100} />
        </div>
        {/* Optional for a Factura: closed unless the client already has one (fields are still submitted when closed). */}
        <details open={Boolean(c?.direccion)}>
          <summary className="cursor-pointer text-sm font-medium text-brand-500 hover:underline">Dirección (opcional)</summary>
          <div className="mt-3"><DireccionFields cat={cat} value={c?.direccion} prefix="receptor.direccion" required={false} /></div>
        </details>
      </div>
    );
  }

  if (tipo === "03") {
    return (
      <div className="space-y-3">
        <div className="form-grid sm:grid-cols-2 lg:grid-cols-3">
          <Field label="NIT" name="receptor.nit" defaultValue={v("nit")} required pattern="\d{9}|\d{14}" maxLength={14} inputMode="numeric" />
          <Field label="NRC" name="receptor.nrc" defaultValue={v("nrc")} required pattern="\d{1,8}" inputMode="numeric" />
          <Field label="Nombre o razón social" name="receptor.nombre" defaultValue={v("nombre")} required maxLength={250} />
          <Field label="Nombre comercial (opcional)" name="receptor.nombreComercial" defaultValue={v("nombreComercial")} maxLength={150} />
          <div className="sm:col-span-2 lg:col-span-1">
            <CatalogCombobox label="Actividad económica" name="receptor.codActividad" items={cat["CAT-019"].items} defaultValue={c?.codActividad} isRequired fillDescInto="receptor.descActividad" />
          </div>
          <Field label="Descripción de la actividad" name="receptor.descActividad" defaultValue={v("descActividad")} required maxLength={150} />
          <Field label="Teléfono (opcional)" name="receptor.telefono" defaultValue={v("telefono")} minLength={8} maxLength={30} inputMode="tel" />
          <Field label="Correo" name="receptor.correo" defaultValue={v("correo")} type="email" required maxLength={100} />
        </div>
        <DireccionFields cat={cat} value={c?.direccion} prefix="receptor.direccion" required />
      </div>
    );
  }

  if (tipo === "11") {
    return (
      <div className="form-grid sm:grid-cols-2 lg:grid-cols-3">
        <Field label="Nombre o razón social" name="receptor.nombre" defaultValue={v("nombre")} required maxLength={250} />
        <Field label="Nombre comercial (opcional)" name="receptor.nombreComercial" defaultValue={v("nombreComercial")} maxLength={150} />
        <CatalogSelect label="Tipo de persona" name="receptor.tipoPersona" items={cat["CAT-029"].items} defaultValue={v("tipoPersona") || "2"} showCode={false} />
        <CatalogCombobox label="País" name="receptor.codPais" items={cat["CAT-020"].items} defaultValue={c?.codPais} isRequired />
        <CatalogSelect label="Tipo de documento" name="receptor.tipoDocumento" items={cat["CAT-022"].items} defaultValue={v("tipoDocumento") || "37"} />
        <Field label="N.º de documento o registro fiscal" name="receptor.numDocumento" defaultValue={v("numDocumento")} required maxLength={20} />
        <Field label="Actividad del cliente" name="receptor.descActividad" defaultValue={v("descActividad")} required maxLength={150} />
        <Field label="Teléfono (opcional)" name="receptor.telefono" defaultValue={v("telefono")} minLength={8} maxLength={30} inputMode="tel" />
        <Field label="Correo (opcional)" name="receptor.correo" defaultValue={v("correo")} type="email" maxLength={100} />
        <div className="sm:col-span-2 lg:col-span-3">
          <Field label="Dirección en el extranjero" name="receptor.complemento" defaultValue={v("complemento")} required maxLength={300} />
        </div>
      </div>
    );
  }

  // 14: the supplier (person without NRC) the company is buying from
  return (
    <div className="space-y-3">
      <div className="form-grid sm:grid-cols-2 lg:grid-cols-3">
        <CatalogSelect label="Tipo de documento" name="receptor.tipoDocumento" items={cat["CAT-022"].items} defaultValue={v("tipoDocumento") || "13"} />
        <Field label="Número de documento" name="receptor.numDocumento" defaultValue={v("numDocumento")} required maxLength={20} />
        <Field label="Nombre del proveedor" name="receptor.nombre" defaultValue={v("nombre")} required maxLength={250} />
        <div className="sm:col-span-2 lg:col-span-1">
          <CatalogCombobox label="Actividad económica (opcional)" name="receptor.codActividad" items={cat["CAT-019"].items} defaultValue={c?.codActividad} fillDescInto="receptor.descActividad" />
        </div>
        <Field label="Descripción de la actividad (opcional)" name="receptor.descActividad" defaultValue={v("descActividad")} maxLength={150} />
        <Field label="Teléfono (opcional)" name="receptor.telefono" defaultValue={v("telefono")} minLength={8} maxLength={30} inputMode="tel" />
        <Field label="Correo (opcional)" name="receptor.correo" defaultValue={v("correo")} type="email" maxLength={100} />
      </div>
      <DireccionFields cat={cat} value={c?.direccion} prefix="receptor.direccion" required />
    </div>
  );
}

const dirCompleta = (d: R | undefined) => (d?.departamento && d?.municipio && d?.distrito && d?.complemento ? d : null);

/** Shape the form values into the receptor block each schema expects. */
export function receptorDesdeForm(tipo: TipoEmitible, r: R, cat: Catalogos): R {
  if (tipo === "01") {
    return { tipoDocumento: r.numDocumento ? r.tipoDocumento : null, numDocumento: r.numDocumento ?? null, nrc: null, nombre: r.nombre,
      codActividad: null, descActividad: null, direccion: dirCompleta(r.direccion), telefono: r.telefono ?? null, correo: r.correo ?? null };
  }
  if (tipo === "03") {
    return { nit: r.nit, nrc: r.nrc, nombre: r.nombre, codActividad: r.codActividad, descActividad: r.descActividad,
      nombreComercial: r.nombreComercial ?? null, direccion: dirCompleta(r.direccion), telefono: r.telefono ?? null, correo: r.correo ?? null };
  }
  if (tipo === "11") {
    const pais = cat["CAT-020"].items.find((p) => p.codigo === r.codPais);
    return { nombre: r.nombre, tipoDocumento: r.tipoDocumento, numDocumento: r.numDocumento, descActividad: r.descActividad,
      nombreComercial: r.nombreComercial ?? null, codPais: r.codPais, nombrePais: pais?.valor ?? null, complemento: r.complemento,
      tipoPersona: Number(r.tipoPersona), telefono: r.telefono ?? null, correo: r.correo ?? null };
  }
  return { tipoDocumento: r.tipoDocumento, numDocumento: r.numDocumento, nombre: r.nombre, codActividad: r.codActividad ?? null,
    descActividad: r.descActividad ?? null, direccion: dirCompleta(r.direccion), telefono: r.telefono ?? null, correo: r.correo ?? null };
}

/** Whether a saved client has everything the type needs (so its block can stay collapsed). */
export function receptorCompleto(tipo: TipoEmitible, c?: R | null): boolean {
  if (!c?.nombre) return false;
  if (tipo !== "03") return true;
  return Boolean(c.nit && c.nrc && c.codActividad && c.descActividad && c.correo && dirCompleta(c.direccion));
}
