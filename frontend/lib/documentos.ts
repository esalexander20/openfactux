// Pure builders for every DTE body the UI can emit (Normativa v2.0). No React here: the same functions are
// used by the forms and by lib/documentos.fixtures.ts, whose output the backend validates against Hacienda's
// official schemas in tests (backend/tests/Feature/FrontendDocumentosTest.php).
import { calcular, Item, r2, totalLetras } from "./dte";

export type TipoEmitible = "01" | "03" | "05" | "06" | "11" | "14";
export type Pago = { codigo: string; referencia?: string | null };
export type Relacionado = { codigoGeneracion: string; fechaEmision: string };
export type Opciones = { retencionIva?: boolean; retencionRenta?: boolean; relacionado?: Relacionado };

type Dict = Record<string, unknown>;

export const TIPO_INFO: Record<TipoEmitible, { nombre: string; corto: string; preciosConIva: boolean; descripcion: string }> = {
  "01": { nombre: "Factura", corto: "Factura", preciosConIva: true, descripcion: "Venta a consumidor final" },
  "03": { nombre: "Comprobante de Crédito Fiscal", corto: "Crédito fiscal", preciosConIva: false, descripcion: "Venta a contribuyente con NRC" },
  "05": { nombre: "Nota de Crédito", corto: "Nota de crédito", preciosConIva: false, descripcion: "Disminuye un crédito fiscal emitido" },
  "06": { nombre: "Nota de Débito", corto: "Nota de débito", preciosConIva: false, descripcion: "Aumenta un crédito fiscal emitido" },
  "11": { nombre: "Factura de Exportación", corto: "Exportación", preciosConIva: false, descripcion: "Venta a un cliente en el extranjero (IVA 0%)" },
  "14": { nombre: "Factura de Sujeto Excluido", corto: "Sujeto excluido", preciosConIva: false, descripcion: "Compra a una persona sin NRC" },
};

/** Totals shown in the UI for any type. */
export function totales(tipo: TipoEmitible, items: Item[], op: Opciones = {}) {
  if (tipo === "01" || tipo === "03") {
    const t = calcular(tipo, items, tipo === "03" && op.retencionIva);
    return { gravado: t.totalGravada, iva: t.iva, ivaRete: t.ivaRete, reteRenta: 0, total: t.total, montoTotalOperacion: t.montoTotalOperacion };
  }
  const gravado = r2(items.reduce((s, i) => s + r2(i.cantidad * i.precioUni - i.montoDescu), 0));
  if (tipo === "11") return { gravado, iva: 0, ivaRete: 0, reteRenta: 0, total: gravado, montoTotalOperacion: gravado };
  if (tipo === "14") {
    const reteRenta = op.retencionRenta ? r2(gravado * 0.1) : 0;
    return { gravado, iva: 0, ivaRete: 0, reteRenta, total: r2(gravado - reteRenta), montoTotalOperacion: gravado };
  }
  // 05 / 06: IVA travels in tributos; totalIva stays 0 (Hacienda rule)
  const iva = r2(gravado * 0.13);
  const ivaRete = op.retencionIva ? r2(gravado * 0.01) : 0;
  return { gravado, iva, ivaRete, reteRenta: 0, total: r2(gravado + iva - ivaRete), montoTotalOperacion: r2(gravado + iva) };
}

const linea = (it: Item, i: number) => ({
  numItem: i + 1, tipoItem: it.tipoItem, cantidad: it.cantidad, codigo: it.codigo || null, uniMedida: it.uniMedida,
  descripcion: it.descripcion, precioUni: it.precioUni, montoDescu: it.montoDescu,
});
const sub = (it: Item) => r2(it.cantidad * it.precioUni - it.montoDescu);
const pagos = (p: Pago, monto: number) => [{ codigo: p.codigo, montoPago: monto, referencia: p.referencia || null, plazo: null, periodo: null }];
const IVA13 = (valor: number) => [{ codigo: "20", descripcion: "Impuesto al Valor Agregado 13%", valor }];

/**
 * Body of the DTE without `identificacion` and without the server-owned `emisor` (the backend builds both).
 * `receptor` must already have the shape of the type's schema (see components/emision/receptores.tsx).
 */
export function construirDocumento(tipo: TipoEmitible, args: {
  receptor: Dict; items: Item[]; pago?: Pago; observaciones?: string | null; opciones?: Opciones; emisorExtra?: Dict;
}): Dict {
  const { receptor, items, pago = { codigo: "01" }, opciones = {} } = args;
  const obs = args.observaciones || null;
  const t = totales(tipo, items, opciones);

  if (tipo === "01" || tipo === "03") {
    const c = calcular(tipo, items, tipo === "03" && opciones.retencionIva);
    const comunes = {
      totalNoSuj: 0, totalExenta: 0, totalGravada: c.totalGravada, subTotalVentas: c.totalGravada,
      descuNoSuj: 0, descuExenta: 0, descuGravada: 0, porcentajeDescuento: 0, totalDescu: 0,
      subTotal: c.totalGravada, ivaRete: c.ivaRete, montoTotalOperacion: c.montoTotalOperacion,
      totalNoGravado: 0, totalPagar: c.total, totalLetras: totalLetras(c.total), saldoFavor: 0, condicionOperacion: 1,
      pagos: pagos(pago, c.total), numPagoElectronico: null, observaciones: obs,
    };
    return {
      documentoRelacionado: null, receptor, otrosDocumentos: null, ventaTercero: null, cuerpoDocumento: c.cuerpo, apendice: null,
      resumen: tipo === "01" ? { ...comunes, tributos: null, totalIva: c.iva } : { ...comunes, tributos: IVA13(c.iva), ivaPerci: 0 },
    };
  }

  if (tipo === "05" || tipo === "06") {
    const rel = opciones.relacionado;
    if (!rel) throw new Error("Las notas requieren el crédito fiscal relacionado.");
    const cuerpo = items.map((it, i) => ({
      ...linea(it, i), numeroDocumento: rel.codigoGeneracion, codTributo: null,
      ventaNoSuj: 0, ventaExenta: 0, ventaGravada: sub(it), tributos: ["20"], noGravado: 0, ivaPerci: 0, totalIva: 0, ivaRete: 0,
    }));
    const resumen: Dict = {
      totalNoSuj: 0, totalExenta: 0, totalGravada: t.gravado, subTotalVentas: t.gravado, totalDescu: 0, tributos: IVA13(t.iva),
      montoTotalOperacion: t.montoTotalOperacion, ivaPerci: 0, totalIva: 0, ivaRete: t.ivaRete, totalNoGravado: 0,
      totalPagar: t.total, totalLetras: totalLetras(t.total), condicionOperacion: 1, observaciones: obs, codigoRetencionMH: null,
    };
    if (tipo === "06") resumen.numPagoElectronico = null;
    return {
      documentoRelacionado: [{ tipoDocumento: "03", tipoGeneracion: 1, numeroDocumento: rel.codigoGeneracion, fechaEmision: rel.fechaEmision }],
      receptor, ventaTercero: null, cuerpoDocumento: cuerpo, resumen, apendice: null,
    };
  }

  if (tipo === "11") {
    const cuerpo = items.map((it, i) => ({ ...linea(it, i), numeroDocumento: null, codTributo: null, ventaGravada: sub(it), tributos: ["C3"], noGravado: 0 }));
    return {
      documentoRelacionado: null, receptor, otrosDocumentos: null, ventaTercero: null, compraTercero: null, cuerpoDocumento: cuerpo, apendice: null,
      emisor: args.emisorExtra ?? { tipoItemExpor: 2, recintoFiscal: null, tipoRegimen: null, regimen: null },
      resumen: {
        totalGravada: t.gravado, descuGravada: 0, porcentajeDescuento: 0, totalDescu: 0, seguro: 0, flete: 0,
        tributos: [{ codigo: "C3", descripcion: "Impuesto al Valor Agregado (exportaciones) 0%", valor: 0 }],
        montoTotalOperacion: t.gravado, totalNoGravado: 0, totalNoOnerosas: 0, totalPagar: t.total, totalLetras: totalLetras(t.total),
        saldoFavor: 0, condicionOperacion: 1, pagos: pagos(pago, t.total), codIncoterms: null, descIncoterms: null,
        numPagoElectronico: null, observaciones: obs,
      },
    };
  }

  // 14 · Sujeto excluido: the company BUYS from a person without NRC
  const cuerpo = items.map((it, i) => ({ ...linea(it, i), compra: sub(it) }));
  return {
    receptor, cuerpoDocumento: cuerpo, apendice: null,
    resumen: {
      totalCompra: t.gravado, descu: 0, totalDescu: 0, subTotal: t.gravado, reteRenta: t.reteRenta, totalPagar: t.total,
      totalLetras: totalLetras(t.total), condicionOperacion: 1, pagos: pagos(pago, t.total), observaciones: obs,
    },
  };
}

/** Receptor of a nota (05/06) from the related CCF's receptor: identified by tipoDocumento 36 + NIT. */
export function receptorNotaDesdeCcf(r: Dict): Dict {
  return {
    tipoDocumento: "36", numDocumento: r.nit ?? r.numDocumento, nrc: r.nrc ?? null, nombre: r.nombre,
    codActividad: r.codActividad ?? null, descActividad: r.descActividad ?? null, nombreComercial: r.nombreComercial ?? null,
    direccion: r.direccion ?? null, telefono: r.telefono ?? null, correo: r.correo ?? null,
  };
}
