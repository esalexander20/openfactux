import CatalogSelect from "@/components/catalogos/CatalogSelect";
import DireccionFields from "@/components/catalogos/DireccionFields";
import Field from "@/components/Field";
import type { Sucursal } from "@/lib/api-server";
import type { Catalogos } from "@/lib/catalogos";

export const SUCURSAL_CATS = ["CAT-009", "CAT-012", "CAT-013", "CAT-008"];

export default function SucursalFields({ s, cat }: { s?: Sucursal; cat: Catalogos }) {
  return (
    <>
      <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <div className="sm:col-span-2"><Field label="Nombre" name="nombre" defaultValue={s?.nombre} required maxLength={150} /></div>
        <CatalogSelect label="Tipo de establecimiento" name="tipoEstablecimiento" items={cat["CAT-009"].items} defaultValue={s?.tipoEstablecimiento ?? "02"} required />
        <Field label="Código MH" name="codEstableMH" defaultValue={s?.codEstableMH} required pattern="[A-Z0-9]{4}" maxLength={4} placeholder="M001"
          ayuda="4 letras mayúsculas o números, el que registró en Hacienda. Ej.: M001 (casa matriz), S001 (sucursal)." />
        <Field label="Código interno (opcional)" name="codEstable" defaultValue={s?.codEstable ?? ""} minLength={4} maxLength={4} placeholder="0001"
          ayuda="Exactamente 4 caracteres si lo usa. Ej.: 0001, SS01. Puede dejarlo vacío." />
        <Field label="Teléfono" name="telefono" defaultValue={s?.telefono} minLength={8} maxLength={30} />
        <div className="sm:col-span-2"><Field label="Correo" name="correo" type="email" defaultValue={s?.correo} maxLength={100} /></div>
      </div>
      <DireccionFields cat={cat} value={s?.direccion} />
    </>
  );
}
