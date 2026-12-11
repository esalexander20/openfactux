"use client";

import Field from "@/components/Field";
import type { CatItem, Catalogos } from "@/lib/catalogos";
import { useState } from "react";

type Dir = { departamento?: string; municipio?: string; distrito?: string; complemento?: string } | null | undefined;

/**
 * Departamento (CAT-012) → municipio (CAT-013) and distrito (CAT-008) filtered by departamento.
 * Hacienda's catalog has no distrito→municipio link, so both depend on the departamento only.
 */
export default function DireccionFields({ cat, value, prefix = "direccion", required = true }: { cat: Catalogos; value?: Dir; prefix?: string; required?: boolean }) {
  const [dep, setDep] = useState(value?.departamento ?? "");
  const deps = cat["CAT-012"].items.filter((i) => i.codigo !== "00");
  const of = (c: string): CatItem[] => cat[c].items.filter((i) => i.departamento === dep);

  return (
    <div className="form-grid sm:grid-cols-2 lg:grid-cols-4">
      <label className="block"><span className="label">Departamento</span>
        <select name={`${prefix}.departamento`} className="input" required={required} value={dep} onChange={(e) => setDep(e.target.value)}>
          <option value="">Seleccione…</option>
          {deps.map((d) => <option key={d.codigo} value={d.codigo}>{d.valor}</option>)}
        </select></label>
      {/* key={dep}: changing the departamento resets municipio and distrito */}
      <label className="block" key={`m${dep}`}><span className="label">Municipio</span>
        <select name={`${prefix}.municipio`} className="input" required={required} disabled={!dep}
          defaultValue={dep === value?.departamento ? value?.municipio : ""}>
          <option value="">{dep ? "Seleccione…" : "—"}</option>
          {of("CAT-013").map((m) => <option key={m.codigo} value={m.codigo}>{m.valor}</option>)}
        </select></label>
      <label className="block" key={`d${dep}`}><span className="label">Distrito</span>
        <select name={`${prefix}.distrito`} className="input" required={required} disabled={!dep}
          defaultValue={dep === value?.departamento ? value?.distrito : ""}>
          <option value="">{dep ? "Seleccione…" : "—"}</option>
          {of("CAT-008").map((d) => <option key={d.codigo} value={d.codigo}>{d.valor}</option>)}
        </select></label>
      <Field label="Dirección (calle, n.º)" name={`${prefix}.complemento`} defaultValue={value?.complemento} required={required} maxLength={200} />
    </div>
  );
}
