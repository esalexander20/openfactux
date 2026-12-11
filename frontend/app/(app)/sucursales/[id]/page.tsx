import DeactivateButton from "@/components/DeactivateButton";
import Field from "@/components/Field";
import JsonForm from "@/components/JsonForm";
import SucursalFields, { SUCURSAL_CATS } from "@/components/SucursalFields";
import { getCatalogos } from "@/lib/catalogos";
import { apiGet, Me, PuntoVenta, Sucursal } from "@/lib/api-server";

export default async function SucursalPage({ params }: { params: Promise<{ id: string }> }) {
  const { id } = await params;
  if (!/^[a-f0-9]{24}$/.test(id)) {
    const { notFound } = await import("next/navigation");
    notFound();
  }
  const [s, puntos, me, cat] = await Promise.all([
    apiGet<Sucursal>(`sucursales/${id}`),
    apiGet<PuntoVenta[]>(`puntos-venta?sucursal_id=${id}`),
    apiGet<Me>("me"),
    getCatalogos(...SUCURSAL_CATS),
  ]);
  const admin = me.role === "admin";
  // Counters are per ambiente (11 = local) and per year: show the ones this company is using now.
  const anio = new Intl.DateTimeFormat("en", { timeZone: "America/El_Salvador", year: "numeric" }).format(new Date());
  const prefijo = `${me.company?.envio_local ? "11" : (me.company?.ambiente ?? "00")}-${anio}-`;

  return (
    <>
      <div className="flex items-center justify-between">
        <h1 className="h1">{s.codEstableMH} · {s.nombre}</h1>
        {admin && s.activo && <DeactivateButton path={`sucursales/${id}`} label="Desactivar sucursal" />}
      </div>

      <section className="card">
        <h2 className="mb-3 font-medium">Puntos de venta</h2>
        <table className="table">
          <thead><tr><th>Código MH</th><th>Nombre</th><th title="Se reinician cada año y son independientes por ambiente">Correlativos {anio} · ambiente {prefijo.slice(0, 2)}</th><th>Estado</th><th /></tr></thead>
          <tbody>
            {puntos.map((p) => (
              <tr key={p.id}>
                <td className="font-mono">{p.codPuntoVentaMH}</td>
                <td>{p.nombre}</td>
                <td className="font-mono text-xs">{Object.entries(p.correlativos ?? {}).filter(([k]) => k.startsWith(prefijo)).map(([k, n]) => `${k.slice(prefijo.length)}: ${n}`).join(" · ") || "—"}</td>
                <td>{p.activo ? "Activo" : "Inactivo"}</td>
                <td>{admin && p.activo && <DeactivateButton path={`puntos-venta/${p.id}`} />}</td>
              </tr>
            ))}
            {!puntos.length && <tr><td colSpan={5} className="text-slate-500">Sin puntos de venta.</td></tr>}
          </tbody>
        </table>
        {admin && (
          <div className="mt-4 border-t border-slate-100 pt-4">
            <JsonForm path="puntos-venta" method="POST" submitLabel="Agregar punto de venta" resetOnSuccess extra={{ sucursal_id: id, activo: true }}>
              <div className="grid gap-3 sm:grid-cols-3">
                <Field label="Nombre" name="nombre" required maxLength={150} placeholder="Caja 1" />
                <Field label="Código MH" name="codPuntoVentaMH" required pattern="[A-Z0-9]{4}" maxLength={4} placeholder="P001"
                  ayuda="4 letras mayúsculas o números. Ej.: P001, P002." />
                <Field label="Código interno (opcional)" name="codPuntoVenta" maxLength={15} placeholder="CAJA-1"
                  ayuda="Hasta 15 caracteres. Ej.: CAJA-1. Puede dejarlo vacío." />
              </div>
            </JsonForm>
          </div>
        )}
      </section>

      {admin && (
        <section className="card">
          <h2 className="mb-3 font-medium">Datos del establecimiento</h2>
          <JsonForm path={`sucursales/${id}`} method="PUT" extra={{ activo: s.activo }}>
            <SucursalFields s={s} cat={cat} />
          </JsonForm>
        </section>
      )}
    </>
  );
}
