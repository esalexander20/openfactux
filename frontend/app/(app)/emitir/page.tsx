import ConfigPendiente from "@/components/ConfigPendiente";
import EmisionForm, { type Inicial } from "@/components/emision/EmisionForm";
import { apiGet, Cliente, Cotizacion, Me, Sucursal } from "@/lib/api-server";
import { DIRECCION, getCatalogos } from "@/lib/catalogos";
import { receptorNotaDesdeCcf, TIPO_INFO, type TipoEmitible } from "@/lib/documentos";
import { precioPara, type Item } from "@/lib/dte";
import Link from "next/link";

export const metadata = { title: "Emitir DTE" };

type Doc = { tipo_dte: string; estado: string; numero_control: string; documento: Record<string, any> | null }; // eslint-disable-line @typescript-eslint/no-explicit-any
const CODIGO = /^[A-Za-z0-9-]{1,64}$/;

const itemsDe = (doc: Record<string, any>): Item[] => // eslint-disable-line @typescript-eslint/no-explicit-any
  (doc.cuerpoDocumento ?? []).map((i: Record<string, number | string>) => ({
    descripcion: String(i.descripcion), cantidad: Number(i.cantidad), precioUni: Number(i.precioUni),
    montoDescu: Number(i.montoDescu ?? 0), tipoItem: Number(i.tipoItem ?? 2), uniMedida: Number(i.uniMedida ?? 59),
  }));

/** "Emitir de nuevo": rebuild the form from a previous document of the same type. */
async function desdeDocumento(codigo: string): Promise<Inicial | undefined> {
  const d = await apiGet<Doc>(`dtes/${encodeURIComponent(codigo)}`);
  const doc = d.documento;
  if (!doc || !["01", "03", "11", "14"].includes(d.tipo_dte)) return undefined;
  const pago = doc.resumen?.pagos?.[0];
  return {
    tipo: d.tipo_dte as TipoEmitible,
    cliente: { ...doc.receptor, id: `doc-${codigo}`, tipo: d.tipo_dte === "03" ? "contribuyente" : "consumidor" },
    items: itemsDe(doc), retencion: Number(doc.resumen?.ivaRete ?? 0) > 0,
    pago: { codigo: pago?.codigo, referencia: pago?.referencia }, observaciones: doc.resumen?.observaciones,
  };
}

/**
 * Invoice (all or part) of an accepted quote: its client and lines, prices scaled to the part being invoiced
 * (`parte=50` anticipo, `parte=pendiente` what is left). Saved client data is used when the quote came from one.
 */
async function desdeCotizacion(id: string, tipo: "01" | "03" | "11", parte?: string): Promise<Inicial | string> {
  const q = await apiGet<Cotizacion>(`cotizaciones/${id}`).catch(() => null);
  if (!q) return "No se encontró la cotización (o el módulo de cotizaciones está desactivado).";
  if (q.estado !== "ACEPTADA") return `La cotización ${q.numero} está ${q.estado_visible}: solo se facturan cotizaciones aceptadas con saldo pendiente.`;
  // pendiente is WITHOUT IVA (same for Factura, CCF and Exportación), so the share is taken over the subtotal.
  const factor = parte === "50" ? Math.min(0.5, q.pendiente / (q.totales.subtotal || 1)) : q.pendiente / (q.totales.subtotal || 1);
  const guardado = q.cliente_id ? await apiGet<Cliente>(`clientes/${q.cliente_id}`).catch(() => null) : null;
  const items: Item[] = q.items.map((i) => ({
    descripcion: i.descripcion, codigo: i.codigo ?? null, cantidad: i.cantidad, tipoItem: i.tipoItem, uniMedida: i.uniMedida,
    precioUni: Math.round(precioPara(tipo === "01" ? "01" : "03", i.precioUni * factor) * 1e6) / 1e6, montoDescu: Math.round((i.montoDescu ?? 0) * factor * (tipo === "01" ? 1.13 : 1) * 100) / 100,
  }));
  const parteTexto = factor < 0.999 ? (parte === "50" ? " · anticipo 50%" : ` · saldo (${Math.round(factor * 100)}%)`) : "";
  return {
    tipo, items, cotizacion: { id: q.id, numero: q.numero },
    cliente: guardado ?? { ...q.cliente, id: `cot-${q.id}`, tipo: q.cliente.tipo === "contribuyente" ? "contribuyente" : "consumidor" },
    observaciones: `Cotización ${q.numero} v${q.version}: ${q.titulo}${parteTexto}`,
  };
}

/** Nota de crédito / débito from an accepted CCF of the company. */
async function notaDesde(tipo: "05" | "06", codigo: string, total = false): Promise<Inicial | string> {
  const d = await apiGet<Doc>(`dtes/${encodeURIComponent(codigo)}`);
  if (d.tipo_dte !== "03" || !d.documento) return "Las notas solo se emiten sobre un Comprobante de Crédito Fiscal.";
  if (d.estado !== "PROCESADO") return "El crédito fiscal todavía no tiene sello de Hacienda; no se le pueden emitir notas.";
  const doc = d.documento;
  return {
    tipo,
    nota: {
      relacionado: { codigoGeneracion: doc.identificacion.codigoGeneracion, fechaEmision: doc.identificacion.fecEmi },
      receptor: receptorNotaDesdeCcf(doc.receptor ?? {}), numeroControl: d.numero_control,
    },
    retencion: Number(doc.resumen?.ivaRete ?? 0) > 0,
    // "total": full reversal of an expired CCF; every line comes pre-filled and stays editable
    ...(total && tipo === "05" ? { items: itemsDe(doc), observaciones: `Anulación de ${d.numero_control} (plazo de invalidación vencido)` } : {}),
  };
}

export default async function EmitirPage({ searchParams }: { searchParams: Promise<{ desde?: string; cliente?: string; nota?: string; tipo?: string; total?: string; cotizacion?: string; parte?: string }> }) {
  const sp = await searchParams;
  const me = await apiGet<Me>("me");
  if (me.role === "lectura") {
    return (
      <div className="card max-w-xl space-y-2">
        <h1 className="h1">Emitir documento</h1>
        <p className="text-sm text-text-secondary">Su usuario es de <b>solo lectura</b>: puede consultar documentos, clientes y reportes, pero no emitir. Pida a un administrador que le asigne el rol «Emisor» si lo necesita.</p>
        <Link href="/dtes" className="btn mt-2">Ver documentos</Link>
      </div>
    );
  }

  const [sucursales, cat] = await Promise.all([
    apiGet<Sucursal[]>("sucursales"),
    getCatalogos(...DIRECCION, "CAT-011", "CAT-014", "CAT-017", "CAT-019", "CAT-020", "CAT-022", "CAT-027", "CAT-028", "CAT-029", "CAT-033"),
  ]);
  const freelance = me.company?.clasificacion === "freelance";
  const versiones = Object.fromEntries(Object.entries(me.tipos_soportados).map(([k, v]) => [k, v.version]));
  const puntos = sucursales.filter((s) => s.activo).flatMap((s) =>
    (s.puntos_venta ?? []).filter((p) => p.activo).map((p) => ({ id: p.id, label: `${s.codEstableMH}${p.codPuntoVentaMH} · ${s.nombre} / ${p.nombre}` })),
  );

  let inicial: Inicial | undefined;
  let problema = "";
  if ((sp.nota === "05" || sp.nota === "06") && sp.desde && CODIGO.test(sp.desde)) {
    const r = await notaDesde(sp.nota, sp.desde, sp.total === "1");
    if (typeof r === "string") problema = r; else inicial = r;
  } else if (sp.desde && CODIGO.test(sp.desde)) inicial = await desdeDocumento(sp.desde);
  else if (sp.cliente && /^[a-f0-9]{24}$/.test(sp.cliente)) inicial = { cliente: await apiGet<Cliente>(`clientes/${sp.cliente}`) };
  else if (sp.cotizacion && /^[a-f0-9]{24}$/.test(sp.cotizacion)) {
    const r = await desdeCotizacion(sp.cotizacion, (["01", "03", "11"].includes(sp.tipo ?? "") ? sp.tipo : "01") as "01" | "03" | "11", sp.parte);
    if (typeof r === "string") problema = r; else inicial = r;
  }
  else if (sp.tipo && ["01", "03", "11", "14"].includes(sp.tipo)) inicial = { tipo: sp.tipo as TipoEmitible };

  const titulo = inicial?.nota ? TIPO_INFO[inicial.tipo!].nombre : sp.desde ? "Emitir de nuevo" : "Emitir documento";

  return (
    <>
      <div>
        <h1 className="h1" title={`Normativa DTE v${me.normativa}`}>{titulo}</h1>
        {inicial?.cotizacion && <p className="text-sm text-text-tertiary">Facturando la cotización <Link href={`/cotizaciones/${inicial.cotizacion.id}`} className="underline">{inicial.cotizacion.numero}</Link>: revise montos y datos del cliente; la factura quedará enlazada a la cotización.</p>}
        {sp.desde && !inicial?.nota && <p className="text-sm text-text-tertiary">Copiamos cliente, detalle y forma de pago del documento anterior. Revise el periodo en la descripción antes de enviar.</p>}
      </div>
      <ConfigPendiente faltantes={me.company?.faltantes_envio} ambiente={me.company?.ambiente} />
      {problema && <p role="alert" className="card text-sm text-red-700 dark:text-red-300">{problema}</p>}
      {!problema && (puntos.length ? <EmisionForm puntos={puntos} versiones={versiones} cat={cat} freelance={freelance} local={!!me.company?.envio_local} ambiente={me.company?.ambiente ?? "00"}
          enContingencia={(me.contingencias ?? []).filter((k) => k.estado === "ACTIVA").map((k) => k.punto_venta_id)} inicial={inicial} /> : (
        <p className="card text-sm">Configure al menos una <Link className="underline" href="/sucursales">sucursal con punto de venta</Link>.</p>
      ))}
    </>
  );
}
