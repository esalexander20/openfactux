import EmpresaFields, { EMPRESA_CATS, HaciendaFields } from "@/components/EmpresaFields";
import CertificadoCard, { type EstadoCertificado } from "@/components/CertificadoCard";
import ConfigPendiente from "@/components/ConfigPendiente";
import JsonForm from "@/components/JsonForm";
import { Card } from "@/components/tailgrids/core/card";
import { apiGet, Company, Me, Sucursal } from "@/lib/api-server";
import { getCatalogos } from "@/lib/catalogos";

export default async function EmpresaPage() {
  const [c, me, cat, sucursales] = await Promise.all([
    apiGet<Company>("company"), apiGet<Me>("me"), getCatalogos(...EMPRESA_CATS), apiGet<Sucursal[]>("sucursales"),
  ]);
  const readOnly = me.role !== "admin";
  const certificado = readOnly ? null : await apiGet<EstadoCertificado>("company/certificado");
  const freelance = me.company?.clasificacion === "freelance";
  const principal = sucursales[0];

  return (
    <>
      <div>
        <h1 className="h1">{freelance ? "Mi negocio" : "Empresa (emisor)"}</h1>
        <p className="text-sm text-text-tertiary">Estos datos aparecen como emisor en cada documento.</p>
      </div>
      <ConfigPendiente faltantes={me.company?.faltantes_envio} ambiente={me.company?.ambiente} href="#certificado" />
      {readOnly && <p className="text-sm text-text-tertiary">Solo un administrador puede modificar estos datos.</p>}
      <Card className="p-5">
        <JsonForm path="company" method="PUT" readOnly={readOnly}>
          <fieldset disabled={readOnly} className="space-y-6">
            <EmpresaFields c={c} cat={cat} freelance={freelance} />
            <label className="block max-w-xs"><span className="label">Ambiente</span>
              <select name="ambiente" defaultValue={c.envio_local ? "11" : c.ambiente ?? "00"} className="input">
                <option value="00">00 · Pruebas (Hacienda)</option>
                {(me.local_disponible || c.envio_local) && (
                  <option value="11" disabled={!me.local_disponible}>11 · Local (simulado, sin Hacienda){me.local_disponible ? "" : " (deshabilitado en este servidor)"}</option>
                )}
                <option value="01" disabled={!me.production_enabled}>01 · Producción{me.production_enabled ? "" : " (bloqueado en este servidor)"}</option>
              </select></label>
            <fieldset className="max-w-2xl space-y-2 rounded-xl border border-card-border p-4">
              <legend className="px-1 text-sm font-medium text-text-primary">Módulos opcionales</legend>
              <p className="text-xs text-text-tertiary">Active solo lo que su negocio usa; el menú muestra únicamente los módulos activos.</p>
              <label className="flex items-start gap-3">
                <input type="checkbox" name="modo_servicios" defaultChecked={!!c.modo_servicios} className="mt-1 size-4" />
                <span><span className="block text-sm font-medium text-text-primary">Cobro rápido</span>
                  <span className="block text-xs text-text-tertiary">Botones para cobrar servicios de precio fijo en dos toques (barbería, lavado, parqueo, copias…). Elija qué servicios aparecen en «{freelance ? "Servicios" : "Productos y servicios"}».</span></span>
              </label>
              <label className="flex items-start gap-3">
                <input type="checkbox" name="modo_caja" defaultChecked={!!c.modo_caja} className="mt-1 size-4" />
                <span><span className="block text-sm font-medium text-text-primary">Caja por turnos</span>
                  <span className="block text-xs text-text-tertiary">Abrir y cerrar caja con efectivo inicial, entradas y salidas, y corte con efectivo esperado vs contado.</span></span>
              </label>
              <label className="flex items-start gap-3">
                <input type="checkbox" name="modo_cotizaciones" defaultChecked={!!c.modo_cotizaciones} className="mt-1 size-4" />
                <span><span className="block text-sm font-medium text-text-primary">Cotizaciones</span>
                  <span className="block text-xs text-text-tertiary">Cotice proyectos y servicios: aprobación interna, sello con su certificado, firma del cliente por enlace y facturación por partes (anticipo y saldo).</span></span>
              </label>
              <label className="flex items-start gap-3">
                <input type="checkbox" name="modo_inventario" defaultChecked={!!c.modo_inventario} className="mt-1 size-4" />
                <span><span className="block text-sm font-medium text-text-primary">Inventario</span>
                  <span className="block text-xs text-text-tertiary">Existencias por sucursal con código de barras y foto: bajan al vender y vuelven al invalidar.</span></span>
              </label>
            </fieldset>
            <div id="credenciales" className="rounded-xl border border-card-border bg-background-gray-primary/40 p-4">
              <p className="mb-3 text-sm font-medium text-text-primary">Credenciales de Hacienda (cifradas en el servidor, nunca se muestran)</p>
              <HaciendaFields c={c} />
              <p className="mt-3 text-xs text-text-tertiary">
                Por seguridad las contraseñas nunca se muestran. El certificado de firma se sube y verifica en «Certificado de firma», más abajo.
              </p>
            </div>
          </fieldset>
        </JsonForm>
      </Card>
      {certificado && <CertificadoCard inicial={certificado} nit={c.nit ?? ""} tienePassword={!!c.has_password_pri} />}
      {freelance && principal && (
        <Card className="p-5">
          <h2 className="text-lg font-semibold text-text-primary">Establecimiento</h2>
          <p className="mt-1 text-sm text-text-tertiary">
            Como profesional independiente usted emite desde un único establecimiento ({principal.codEstableMH}
            {principal.puntos_venta?.[0] ? ` · punto de venta ${principal.puntos_venta[0].codPuntoVentaMH}` : ""}), con la dirección de su negocio.
          </p>
        </Card>
      )}
    </>
  );
}
