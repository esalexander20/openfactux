"use client";

import ExcelAcciones from "@/components/excel/ExcelAcciones";
import ClienteFields from "@/components/directorio/ClienteFields";
import Directorio from "@/components/directorio/Directorio";
import { Badge } from "@/components/tailgrids/core/badge";
import type { Cliente } from "@/lib/api-server";
import type { Catalogos } from "@/lib/catalogos";
import Link from "next/link";

export default function ClientesView({ rows, q, cat, editable }: { rows: Cliente[]; q: string; cat: Catalogos; editable: boolean }) {
  return (
    <Directorio<Cliente & Record<string, unknown>>
      editable={editable} acciones={<ExcelAcciones tipo="clientes" importa={editable} />} titulo="Clientes" singular="cliente" path="clientes" rows={rows as (Cliente & Record<string, unknown>)[]} q={q}
      vacio={{ titulo: "Aún no tiene clientes guardados", texto: "Se guardan solos cuando Hacienda acepta una factura, o puede agregarlos aquí para no volver a escribir sus datos." }}
      columns={[
        { label: "Cliente", render: (r) => <><span className="font-medium">{r.nombre}</span>{r.nombreComercial && <span className="block text-xs text-text-tertiary">{r.nombreComercial}</span>}</> },
        { label: "Tipo", render: (r) => <Badge size="sm" color={r.tipo === "contribuyente" ? "primary" : "gray"} className="px-2.5">{r.tipo === "contribuyente" ? "Contribuyente" : "Consumidor final"}</Badge> },
        { label: "Documento", className: "font-mono text-xs", render: (r) => r.nit ? `NIT ${r.nit}` : r.numDocumento ?? "—" },
        { label: "Facturas", render: (r) => r.usos ?? 0 },
        { label: "Último uso", render: (r) => r.ultimo_uso ? new Date(r.ultimo_uso).toLocaleDateString("es-SV") : "—" },
        ...(editable ? [{ label: "", render: (r: Cliente & Record<string, unknown>) => <Link className="text-sm font-medium text-brand-500 hover:underline" href={`/emitir?cliente=${r.id}`}>Facturar</Link> }] : []),
      ]}
      renderForm={(r) => <ClienteFields c={r} cat={cat} />}
    />
  );
}
