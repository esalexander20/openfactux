// Run: npx tsx lib/documentos.fixtures.ts
// Builds one document per type with the SAME builders the forms use and writes them to
// backend/tests/Fixtures/frontend/. backend/tests/Feature/FrontendDocumentosTest.php validates each one against
// Hacienda's official schemas, business rules and catalogs. Re-run after changing lib/documentos.ts.
import { mkdirSync, writeFileSync } from "node:fs";
import { join } from "node:path";
import { construirDocumento, receptorNotaDesdeCcf, TipoEmitible } from "./documentos";
import { precioPara, type Item } from "./dte";

const out = join(__dirname, "../../backend/tests/Fixtures/frontend");
mkdirSync(out, { recursive: true });

const dir = { departamento: "06", municipio: "23", distrito: "14", complemento: "Calle Arce #1020" };
const ccfReceptor = {
  nit: "06142011951044", nrc: "1500044", nombre: "DISTRIBUIDORA EL SOL, S.A. DE C.V.", codActividad: "46900",
  descActividad: "Venta al por mayor de otros productos", nombreComercial: "El Sol", direccion: dir, telefono: "22334455", correo: "compras@elsol.demo.sv",
};
const servicio = (precio: number, cantidad = 1): Item => ({ descripcion: "Servicio profesional de diseño", cantidad, precioUni: precio, montoDescu: 0, tipoItem: 2, uniMedida: 59 });
const bien = (precio: number, cantidad: number): Item => ({ descripcion: "Café molido 1 lb", cantidad, precioUni: precio, montoDescu: 0, tipoItem: 1, uniMedida: 59 });
const RELACIONADO = { codigoGeneracion: "7A3F5C2E-1B4D-4E8F-9A0B-1C2D3E4F5A6B", fechaEmision: "2026-12-01" };

const casos: Record<string, { tipo: TipoEmitible; dte: Record<string, unknown> }> = {
  "01-factura": { tipo: "01", dte: construirDocumento("01", {
    receptor: { tipoDocumento: "13", numDocumento: "012345678", nrc: null, nombre: "María José Rivera", codActividad: null, descActividad: null, direccion: null, telefono: "70001234", correo: "mj@demo.sv" },
    items: [{ ...bien(4.52, 2), codigo: "7401234567890" }, servicio(11.3)], pago: { codigo: "01" }, // bar code of an inventory item
  }) },
  // Cobro rápido: consumidor final with only a correo, several fixed-price services with IVA, efectivo.
  "01-cobro-rapido": { tipo: "01", dte: construirDocumento("01", {
    receptor: { tipoDocumento: null, numDocumento: null, nrc: null, nombre: null, codActividad: null, descActividad: null, direccion: null, telefono: null, correo: "cliente@demo.sv" },
    items: [{ ...servicio(5.65, 2), descripcion: "Corte de cabello" }, { ...servicio(3.39), descripcion: "Arreglo de barba" }, { ...servicio(1.13, 3), descripcion: "Lavado" }],
    pago: { codigo: "01" },
  }) },
  // Anticipo 50% of a quote (1 × $1,000.00 sin IVA): price scaled and with IVA for a Factura, as /emitir?cotizacion=…&parte=50 builds it.
  "01-anticipo-cotizacion": { tipo: "01", dte: construirDocumento("01", {
    receptor: { tipoDocumento: null, numDocumento: null, nrc: null, nombre: "Cliente de la cotización", codActividad: null, descActividad: null, direccion: null, telefono: null, correo: "cliente@demo.sv" },
    items: [{ ...servicio(precioPara("01", 1000 * 0.5)), descripcion: "Desarrollo de sistema (anticipo 50%)" }], pago: { codigo: "05" },
    observaciones: "Cotización COT-2026-0001 v1: Desarrollo de sistema · anticipo 50%",
  }) },
  "03-ccf-retencion": { tipo: "03", dte: construirDocumento("03", {
    receptor: ccfReceptor, items: [servicio(2500)], pago: { codigo: "05", referencia: "2510130307" }, observaciones: "Periodo 01/12/2026 al 31/12/2026",
    opciones: { retencionIva: true },
  }) },
  "05-nota-credito": { tipo: "05", dte: construirDocumento("05", {
    receptor: receptorNotaDesdeCcf(ccfReceptor), items: [{ ...servicio(20), descripcion: "Descuento por pronto pago" }], opciones: { relacionado: RELACIONADO },
  }) },
  "06-nota-debito": { tipo: "06", dte: construirDocumento("06", {
    receptor: receptorNotaDesdeCcf(ccfReceptor), items: [{ ...servicio(35), descripcion: "Cargo por horas adicionales" }], opciones: { relacionado: RELACIONADO },
  }) },
  "11-exportacion-servicios": { tipo: "11", dte: construirDocumento("11", {
    receptor: { nombre: "ACME DIGITAL LLC", tipoDocumento: "37", numDocumento: "EIN-12-3456789", descActividad: "Software", nombreComercial: "Acme",
      codPais: "US", nombrePais: "Estados Unidos", complemento: "500 Market St, San Francisco, CA", tipoPersona: 2, telefono: "14155550100", correo: "ap@acme.example.com" },
    items: [servicio(3200)], pago: { codigo: "05", referencia: "WIRE-2026-12" },
  }) },
  "14-sujeto-excluido-renta": { tipo: "14", dte: construirDocumento("14", {
    receptor: { tipoDocumento: "13", numDocumento: "045678912", nombre: "José Antonio Pérez", codActividad: "10005", descActividad: "Servicios personales",
      direccion: dir, telefono: "71112222", correo: "jose@demo.sv" },
    items: [{ ...servicio(150), descripcion: "Servicio de fotografía de producto" }], opciones: { retencionRenta: true },
  }) },
};

for (const [nombre, c] of Object.entries(casos)) {
  writeFileSync(join(out, `${nombre}.json`), JSON.stringify({ tipo: c.tipo, relacionado: RELACIONADO.codigoGeneracion, dte: c.dte }, null, 2) + "\n");
}
console.log(`documentos.fixtures: ${Object.keys(casos).length} documentos escritos en ${out}`);
