import ContingenciaPanel from "@/components/contingencia/ContingenciaPanel";
import { apiGet, Contingencia, Me, Sucursal } from "@/lib/api-server";
import { getCatalogos } from "@/lib/catalogos";
import { puedeEmitir } from "@/lib/roles";

export const metadata = { title: "Contingencia" };

export default async function ContingenciaPage() {
  const [me, lista, sucursales, cat] = await Promise.all([
    apiGet<Me>("me"), apiGet<Contingencia[]>("contingencias"), apiGet<Sucursal[]>("sucursales"), getCatalogos("CAT-005", "CAT-022"),
  ]);
  // Open contingencias come with their documents and lotes; completed ones only as history.
  const abiertas = await Promise.all(lista.filter((k) => k.estado !== "COMPLETADA").map((k) => apiGet<Contingencia>(`contingencias/${k.id}`)));
  const puntos = sucursales.filter((s) => s.activo).flatMap((s) =>
    (s.puntos_venta ?? []).filter((p) => p.activo).map((p) => ({ id: p.id, label: `${s.codEstableMH}${p.codPuntoVentaMH} · ${s.nombre} / ${p.nombre}` })),
  );

  return (
    <>
      <div className="max-w-3xl space-y-1">
        <h1 className="h1">Contingencia</h1>
        <p className="text-sm text-text-secondary">
          Si se cae su internet, la luz o el sistema de Hacienda, active la contingencia y siga facturando: cada documento se firma y se
          guarda, y puede entregarlo al cliente. Cuando vuelva el servicio, termínela y envíe a Hacienda el <b>evento de contingencia</b> (dentro
          de 24 horas) y luego los <b>documentos</b> (dentro de 72 horas desde el sello del evento); cada documento recibe entonces su sello.
        </p>
      </div>
      <ContingenciaPanel abiertas={abiertas} historial={lista.filter((k) => k.estado === "COMPLETADA")} puntos={puntos}
        tipos={cat["CAT-005"].items} tiposDoc={cat["CAT-022"].items} puedeGestionar={puedeEmitir(me.role)} local={!!me.company?.envio_local} />
    </>
  );
}
