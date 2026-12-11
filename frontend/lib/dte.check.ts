// Run: npx tsx lib/dte.check.ts  (tiny self-check for money math, no test framework)
import assert from "node:assert/strict";
import { calcular, precioPara, totalLetras } from "./dte";

const item = { descripcion: "x", cantidad: 1, tipoItem: 1, uniMedida: 59, montoDescu: 0 };

// Real CCFs accepted by Hacienda on 2026-12-04 (docs/examples-dteJson/one, two): 1% IVA withheld.
for (const [precio, iva, op, rete, pagar, letras] of [
  [2500, 325, 2825, 25, 2800, "DOS MIL OCHOCIENTOS 00/100 DOLARES"],
  [1800, 234, 2034, 18, 2016, "DOS MIL DIECISEIS 00/100 DOLARES"],
] as const) {
  const r = calcular("03", [{ ...item, precioUni: precio }], true);
  assert.deepEqual([r.iva, r.montoTotalOperacion, r.ivaRete, r.total], [iva, op, rete, pagar]);
  assert.equal(totalLetras(r.total), letras);
}

// Official v2 Factura example: 2 × 2.00 + 10.00 → IVA included 0.46 + 1.15 = 1.61.
const fe = calcular("01", [{ ...item, cantidad: 2, precioUni: 2 }, { ...item, precioUni: 10 }]);
assert.deepEqual([fe.totalGravada, fe.iva, fe.total], [14, 1.61, 14]);
assert.equal("ivaItem" in fe.cuerpo[0] && fe.cuerpo[0].ivaItem, 0.46);

assert.equal(calcular("03", [{ ...item, precioUni: 100 }]).ivaRete, 0); // no withholding unless asked
assert.equal(totalLetras(787.35), "SETECIENTOS OCHENTA Y SIETE 35/100 DOLARES");
assert.equal(totalLetras(1), "UN 00/100 DOLARES");
assert.equal(totalLetras(21001.01), "VEINTIUN MIL UN 01/100 DOLARES");
assert.equal(totalLetras(100), "CIEN 00/100 DOLARES");
assert.equal(totalLetras(-387.5), ""); // negative preview (discount > line) must not crash
assert.equal(totalLetras(NaN), "");
// Saved item prices (stored without IVA)
assert.equal(precioPara("01", 2500), 2825);
assert.equal(precioPara("03", 2500), 2500);
assert.equal(precioPara("01", 9.99), 11.29);
console.log("dte.check ok");
