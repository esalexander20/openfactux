import "server-only";
import { cookies } from "next/headers";
import { redirect } from "next/navigation";
import { LARAVEL_API_URL, SESSION_COOKIE } from "./session";

/** Server-component GET against Laravel with the session token. Never runs in the browser. */
export async function apiGet<T>(path: string): Promise<T> {
  const token = (await cookies()).get(SESSION_COOKIE)?.value;
  if (!token) redirect("/login");

  const res = await fetch(`${LARAVEL_API_URL}/api/${path}`, {
    headers: { Accept: "application/json", Authorization: `Bearer ${token}` },
    cache: "no-store",
  });
  if (res.status === 401) redirect("/login");
  if (res.status === 404) {
    const { notFound } = await import("next/navigation");
    notFound();
  }
  if (!res.ok) throw new Error(`API ${res.status}`);
  return res.json();
}

export type Me = {
  id: string; name: string; email: string; role: Rol;
  company: { nombre: string; nit: string; ambiente: string; clasificacion?: Clasificacion | null; onboarding: "pending" | "completed"; faltantes_envio?: string[]; envio_local?: boolean; modo_servicios?: boolean; modo_caja?: boolean; modo_inventario?: boolean; modo_cotizaciones?: boolean } | null;
  production_enabled: boolean; local_disponible?: boolean; normativa: string;
  /** Contingencias not completed yet (offline issuing, or event/documents still to send). */
  contingencias?: { id: string; estado: EstadoContingencia; punto_venta_id: string; tipo: number; inicio: string; fin: string | null }[];
  tipos_soportados: Record<string, { nombre: string; version: number }>;
};
export type Direccion = { departamento: string; municipio: string; distrito?: string; complemento: string };
export type PuntoVenta = { id: string; nombre: string; sucursal_id: string; codPuntoVentaMH: string; codPuntoVenta: string | null; activo: boolean; correlativos?: Record<string, number> };
export type Sucursal = { id: string; nombre: string; tipoEstablecimiento: string; codEstableMH: string; codEstable: string | null; telefono?: string; correo?: string; activo: boolean; direccion: Direccion; puntos_venta?: PuntoVenta[] };
export type Company = { nit?: string; nrc?: string; nombre?: string; nombreComercial?: string; codActividad?: string; descActividad?: string; telefono?: string; correo?: string; ambiente?: string; envio_local?: boolean; modo_servicios?: boolean; modo_caja?: boolean; modo_inventario?: boolean; modo_cotizaciones?: boolean; direccion?: Direccion; has_mh_user: boolean; has_mh_password: boolean; has_password_pri: boolean };
export type DteRow = {
  codigo_generacion: string; numero_control: string; tipo_dte: string; version?: number; ambiente?: string; estado: string;
  fh_procesamiento: string; sello_recibido?: string | null; sello_recepcion?: string | null;
  codigo_msg?: string | null; descripcion_msg?: string | null; created_at: string; invalidado?: boolean; simulado?: boolean; contingencia_id?: string | null;
};

export type EstadoContingencia = "ACTIVA" | "CERRADA" | "EVENTO_ACEPTADO" | "COMPLETADA";
export type Contingencia = {
  id: string; estado: EstadoContingencia; tipo: number; tipo_texto: string | null; motivo: string | null; inicio: string; fin: string | null;
  punto_venta_id: string; punto_venta: string | null; simulado: boolean; documentos_total: number; documentos_por_estado: Record<string, number>;
  evento: { estado: "ACEPTADO" | "RECHAZADO" | "PENDIENTE"; codigo_generacion?: string; sello?: string | null; fh?: string; mensaje?: string | null; observaciones?: string[] } | null;
  lotes: { codigo_lote: string; tipo_dte: string; documentos: string[]; estado: string; enviado_en: string }[];
  plazos: { evento_vence: string | null; evento_vencido: boolean; documentos_vence: string | null; documentos_vencido: boolean; informe_tecnico: boolean };
  documentos?: { codigo_generacion: string; numero_control: string; tipo_dte: string; estado: string; sello_recibido: string | null; descripcion_msg: string | null; observaciones?: string[] }[];
  responsable_sugerido?: { nombreResponsable: string; tipoDocResponsable: string; numeroDocResponsable: string };
};
export type Page<T> = { data: T[]; current_page: number; last_page: number; total: number };

export type Clasificacion = "freelance" | "pequena";

export type CotizacionItem = { descripcion: string; codigo?: string | null; cantidad: number; precioUni: number; montoDescu?: number; tipoItem: number; uniMedida: number };
export type Cotizacion = {
  id: string; numero: string; version: number; estado: string; estado_visible: string; cliente_id?: string | null;
  cliente: { nombre: string; tipo: "consumidor" | "contribuyente" | "extranjero"; nit?: string | null; nrc?: string | null; tipoDocumento?: string | null; numDocumento?: string | null; correo?: string | null; telefono?: string | null };
  titulo: string; alcance?: string | null; items: CotizacionItem[]; condiciones?: string | null; valida_hasta: string;
  totales: { subtotal: number; iva: number; total: number }; facturado: number; pendiente: number;
  creado_por?: { nombre: string }; aprobado_por?: { nombre: string; fecha: string } | null; enviada_en?: string | null;
  devolucion?: { comentario: string; nombre: string; fecha: string } | null;
  sello?: { hash_sha256: string; firma_simulada?: boolean } | null;
  aceptacion?: { via: "enlace" | "registrada"; nombre: string; documento?: string | null; fecha: string; ip?: string; nota?: string; hash_aceptado?: string } | null;
  rechazo?: { motivo: string; fecha: string } | null; anulacion?: { motivo: string; fecha: string; nombre: string } | null;
  facturas: { codigo_generacion: string; numero_control: string; tipo_dte: string; monto: number; base?: number; fecha: string }[];
  reemplaza_id?: string | null; reemplazada_por?: string | null; created_at: string;
};
export type Cliente = {
  id: string; tipo: "consumidor" | "contribuyente"; nombre: string; nombreComercial?: string | null;
  tipoDocumento?: string | null; numDocumento?: string | null; nit?: string | null; nrc?: string | null;
  codActividad?: string | null; descActividad?: string | null; direccion?: Direccion | null;
  telefono?: string | null; correo?: string | null; gran_contribuyente?: boolean; usos?: number; ultimo_uso?: string | null;
};
export type ItemGuardado = { id: string; descripcion: string; tipoItem: number; uniMedida: number; precio: number; rapido?: boolean;
  codigo?: string | null; controla_stock?: boolean; stock_minimo?: number | null; stock?: Record<string, number>; tiene_foto?: boolean };
export type Resumen = {
  mes: { documentos: number; facturado: number; rechazados: number; pendientes: number };
  por_sucursal: { sucursal_id: string; documentos: number; facturado: number }[];
  clientes_activos: number;
  top_clientes: { nombre: string; usos: number; ultimo_uso: string | null }[];
};
export type { Rol, Usuario } from "./roles";
import type { Rol } from "./roles";
