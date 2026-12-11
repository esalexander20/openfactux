// Client-side DTE helpers (Normativa v2.0). Totals are a preview; the backend validates against
// Hacienda's official schema and rules before anything is signed.

export const TIPOS_DTE: Record<string, string> = {
  "01": "Factura", "03": "Comprobante de Crédito Fiscal", "05": "Nota de Crédito", "06": "Nota de Débito",
  "07": "Comprobante de Retención", "11": "Factura de Exportación", "14": "Factura Sujeto Excluido", "15": "Comprobante de Donación",
};

export type Item = {
  descripcion: string; cantidad: number; precioUni: number; montoDescu: number; tipoItem: number; uniMedida: number;
  /** Product/bar code of the saved item (cuerpoDocumento.codigo): links the sale to the inventory. */
  codigo?: string | null;
  /** UI only (never sent): the line matches a saved product/service, so "Guardar para reutilizar" is hidden. */
  guardado?: boolean;
};

export const r2 = (n: number) => Math.round((n + Number.EPSILON) * 100) / 100;

/** Saved items store the price WITHOUT IVA; a Factura (01) shows prices with IVA included. */
export const conIva = (precioSinIva: number) => r2(precioSinIva * 1.13);
export const precioPara = (tipo: "01" | "03", precioSinIva: number) => (tipo === "01" ? conIva(precioSinIva) : r2(precioSinIva));

/**
 * Factura (01): prices include IVA. CCF (03): prices exclude IVA (13% added on top).
 * `retencion1` = the receptor withholds 1% IVA (gran contribuyente), as in real accepted CCFs.
 */
export function calcular(tipo: "01" | "03", items: Item[], retencion1 = false) {
  const cuerpo = items.map((it, i) => {
    const gravada = r2(it.cantidad * it.precioUni - it.montoDescu);
    const base = {
      numItem: i + 1, tipoItem: it.tipoItem, numeroDocumento: null, cantidad: it.cantidad, codigo: it.codigo || null, codTributo: null,
      uniMedida: it.uniMedida, descripcion: it.descripcion, precioUni: it.precioUni, montoDescu: it.montoDescu,
      ventaNoSuj: 0, ventaExenta: 0, ventaGravada: gravada,
    };
    return tipo === "01"
      ? { ...base, tributos: null, psv: 0, noGravado: 0, ivaItem: r2((gravada / 1.13) * 0.13) }
      : { ...base, tributos: ["20"], psv: 0, noGravado: 0 };
  });

  const totalGravada = r2(cuerpo.reduce((s, c) => s + c.ventaGravada, 0));
  const iva = tipo === "01" ? r2(cuerpo.reduce((s, c) => s + ("ivaItem" in c ? c.ivaItem : 0), 0)) : r2(totalGravada * 0.13);
  const montoTotalOperacion = tipo === "01" ? totalGravada : r2(totalGravada + iva);
  const ivaRete = tipo === "03" && retencion1 ? r2(totalGravada * 0.01) : 0;
  const total = r2(montoTotalOperacion - ivaRete);

  return { cuerpo, totalGravada, iva, montoTotalOperacion, ivaRete, total };
}

const UNI = ["", "UNO", "DOS", "TRES", "CUATRO", "CINCO", "SEIS", "SIETE", "OCHO", "NUEVE", "DIEZ", "ONCE", "DOCE", "TRECE", "CATORCE", "QUINCE", "DIECISEIS", "DIECISIETE", "DIECIOCHO", "DIECINUEVE", "VEINTE", "VEINTIUNO", "VEINTIDOS", "VEINTITRES", "VEINTICUATRO", "VEINTICINCO", "VEINTISEIS", "VEINTISIETE", "VEINTIOCHO", "VEINTINUEVE"];
const DEC = ["", "", "", "TREINTA", "CUARENTA", "CINCUENTA", "SESENTA", "SETENTA", "OCHENTA", "NOVENTA"];
const CEN = ["", "CIENTO", "DOSCIENTOS", "TRESCIENTOS", "CUATROCIENTOS", "QUINIENTOS", "SEISCIENTOS", "SETECIENTOS", "OCHOCIENTOS", "NOVECIENTOS"];

function hasta999(n: number): string {
  if (n === 100) return "CIEN";
  const c = Math.floor(n / 100), r = n % 100;
  const resto = r < 30 ? UNI[r] : DEC[Math.floor(r / 10)] + (r % 10 ? " Y " + UNI[r % 10] : "");
  return [CEN[c], resto].filter(Boolean).join(" ");
}

function entero(n: number): string {
  if (n === 0) return "CERO";
  const millones = Math.floor(n / 1_000_000), miles = Math.floor((n % 1_000_000) / 1000), resto = n % 1000;
  const parts: string[] = [];
  if (millones) parts.push(millones === 1 ? "UN MILLON" : `${entero(millones)} MILLONES`);
  if (miles) parts.push(miles === 1 ? "MIL" : `${hasta999(miles)} MIL`);
  if (resto) parts.push(hasta999(resto));
  return parts.join(" ").replace(/UNO (MIL|MILLONES)/g, "UN $1");
}

/** 2800 → "DOS MIL OCHOCIENTOS 00/100 DOLARES" (format of documents Hacienda accepted in 2026-12). */
export function totalLetras(monto: number): string {
  // A discount bigger than the line makes the preview total negative: entero() would recurse forever and crash the page.
  if (!Number.isFinite(monto) || monto < 0) return "";
  const cents = Math.round(monto * 100);
  const d = Math.floor(cents / 100), c = cents % 100;
  return `${entero(d).replace(/UNO$/, "UN")} ${String(c).padStart(2, "0")}/100 DOLARES`;
}
