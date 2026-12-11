// Shared by server and client components (lib/api-server.ts is server-only).
export type Rol = "admin" | "emisor" | "lectura";
export type Usuario = { id: string; name: string; email: string; role: Rol; activo: boolean; pendiente_activacion: boolean };

export const ROLES: Record<Rol, { nombre: string; descripcion: string }> = {
  admin: { nombre: "Administrador", descripcion: "Todo: empresa, credenciales, sucursales, usuarios y emisión" },
  emisor: { nombre: "Emisor", descripcion: "Emite documentos y administra clientes y servicios" },
  lectura: { nombre: "Solo lectura", descripcion: "Consulta documentos, clientes y reportes; no emite ni edita" },
};

export const puedeEmitir = (rol?: string | null) => rol === "admin" || rol === "emisor";
