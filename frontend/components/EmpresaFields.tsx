import CatalogCombobox from "@/components/catalogos/CatalogCombobox";
import DireccionFields from "@/components/catalogos/DireccionFields";
import Field from "@/components/Field";
import type { Company } from "@/lib/api-server";
import type { Catalogos } from "@/lib/catalogos";

export const EMPRESA_CATS = ["CAT-012", "CAT-013", "CAT-008", "CAT-019"];

/** Emisor data (used by /empresa and the onboarding wizard). */
export default function EmpresaFields({ c, cat, freelance }: { c: Partial<Company>; cat: Catalogos; freelance?: boolean }) {
  return (
    <div className="space-y-4">
      <div className="grid gap-3 sm:grid-cols-2">
        <Field label="NIT (14 dígitos, sin guiones)" name="nit" defaultValue={c.nit} required pattern="\d{14}" maxLength={14} inputMode="numeric" />
        <Field label="NRC" name="nrc" defaultValue={c.nrc} required pattern="\d{1,8}" inputMode="numeric" />
        <Field label={freelance ? "Nombre completo (como aparece en Hacienda)" : "Razón social"} name="nombre" defaultValue={c.nombre} required maxLength={250} />
        <Field label={freelance ? "Nombre profesional o marca (opcional)" : "Nombre comercial"} name="nombreComercial" defaultValue={c.nombreComercial} maxLength={150} />
        <CatalogCombobox label="Actividad económica (CAT-019)" name="codActividad" items={cat["CAT-019"].items} defaultValue={c.codActividad} isRequired fillDescInto="descActividad" />
        <Field label="Descripción de la actividad" name="descActividad" defaultValue={c.descActividad} required maxLength={150} />
        <Field label="Teléfono" name="telefono" defaultValue={c.telefono} required minLength={8} maxLength={30} inputMode="tel" />
        <Field label="Correo" name="correo" type="email" defaultValue={c.correo} required maxLength={100} />
      </div>
      <DireccionFields cat={cat} value={c.direccion} />
    </div>
  );
}

function Secret({ name, label, set }: { name: string; label: string; set?: boolean }) {
  return (
    <label className="block">
      <span className="label flex items-center justify-between gap-2">
        {label}
        {set
          ? <span className="text-xs font-medium text-green-700 dark:text-green-400">✓ configurado</span>
          : <span className="rounded-full bg-amber-100 px-2 py-0.5 text-xs font-medium text-amber-900 dark:bg-amber-500/20 dark:text-amber-100">Falta</span>}
      </span>
      {/* Secrets are never shown back: an empty field keeps the stored value. */}
      <input name={name} type="password" className="input" autoComplete="new-password" maxLength={255}
        placeholder={set ? "Guardado · dejar vacío para mantener" : "Ingrese el valor"} />
    </label>
  );
}

export function HaciendaFields({ c }: { c: Partial<Company> }) {
  return (
    <div className="grid gap-3 sm:grid-cols-3">
      <Secret name="mh_user" label="Usuario API (su NIT)" set={c.has_mh_user} />
      <Secret name="mh_password" label="Contraseña API de Hacienda" set={c.has_mh_password} />
      <Secret name="password_pri" label="Contraseña de la llave privada" set={c.has_password_pri} />
    </div>
  );
}
