import Link from "next/link";
import JsonForm from "@/components/JsonForm";
import SucursalFields, { SUCURSAL_CATS } from "@/components/SucursalFields";
import { getCatalogos } from "@/lib/catalogos";
import { apiGet, Me, Sucursal } from "@/lib/api-server";

export default async function SucursalesPage() {
  const [sucursales, me, cat] = await Promise.all([apiGet<Sucursal[]>("sucursales"), apiGet<Me>("me"), getCatalogos(...SUCURSAL_CATS)]);
  const tipoEst = Object.fromEntries(cat["CAT-009"].items.map((i) => [i.codigo, i.valor]));

  return (
    <>
      <h1 className="h1">Sucursales y puntos de venta</h1>
      <section className="card">
        {sucursales.length === 0 ? <p className="text-sm text-slate-500">Aún no hay sucursales.</p> : (
          <table className="table">
            <thead><tr><th>Código</th><th>Nombre</th><th>Tipo</th><th>Puntos de venta</th><th>Estado</th><th /></tr></thead>
            <tbody>
              {sucursales.map((s) => (
                <tr key={s.id}>
                  <td className="font-mono">{s.codEstableMH}</td>
                  <td>{s.nombre}</td>
                  <td>{tipoEst[s.tipoEstablecimiento] ?? s.tipoEstablecimiento}</td>
                  <td className="font-mono text-xs">{s.puntos_venta?.map((p) => p.codPuntoVentaMH).join(", ") || "—"}</td>
                  <td>{s.activo ? "Activa" : "Inactiva"}</td>
                  <td><Link className="text-sm underline" href={`/sucursales/${s.id}`}>Administrar</Link></td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </section>
      {me.role === "admin" && (
        <section className="card">
          <h2 className="mb-3 font-medium">Nueva sucursal</h2>
          <JsonForm path="sucursales" method="POST" submitLabel="Crear sucursal" resetOnSuccess extra={{ activo: true }}>
            <SucursalFields cat={cat} />
          </JsonForm>
        </section>
      )}
    </>
  );
}
