import { Badge } from "@/components/tailgrids/core/badge";
import Link from "next/link";
import type { DteRow } from "@/lib/api-server";
import { TIPOS_DTE } from "@/lib/dte";

const ESTADO_COLOR = { INVALIDADO: "error", PROCESADO: "success", ACEPTADO: "success", RECHAZADO: "error", ERROR: "error", PENDIENTE: "warning", CONTINGENCIA: "warning", ENVIADO_LOTE: "sky" } as const;
const ESTADO_TEXTO: Record<string, string> = { ENVIADO_LOTE: "ENVIADO EN LOTE" };

export function Estado({ estado }: { estado: string }) {
  return <Badge size="sm" color={ESTADO_COLOR[estado as keyof typeof ESTADO_COLOR] ?? "gray"} className="px-2.5">{ESTADO_TEXTO[estado] ?? estado}</Badge>;
}

export default function DteTable({ rows }: { rows: DteRow[] }) {
  if (!rows.length) return <p className="text-sm text-slate-500">No hay documentos.</p>;
  return (
    <div className="overflow-x-auto">
      <table className="table">
        <thead><tr><th>Fecha</th><th>Tipo</th><th>Versión</th><th>Número de control</th><th>Estado</th><th /></tr></thead>
        <tbody>
          {rows.map((d) => (
            <tr key={d.codigo_generacion}>
              <td className="whitespace-nowrap">{new Date(d.fh_procesamiento ?? d.created_at).toLocaleString("es-SV")}</td>
              <td>{TIPOS_DTE[d.tipo_dte] ?? d.tipo_dte}</td>
              <td className="text-xs text-slate-500">{d.version ? `v${d.version}` : "—"}</td>
              <td className="font-mono text-xs">{d.numero_control}</td>
              <td className="whitespace-nowrap"><Estado estado={d.invalidado ? "INVALIDADO" : d.estado} />
                {d.simulado && <Badge size="sm" color="gray" className="ml-1.5 px-2.5">SIMULADO</Badge>}</td>
              <td><Link className="text-sm underline" href={`/dtes/${encodeURIComponent(d.codigo_generacion)}`}>Ver</Link></td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}
