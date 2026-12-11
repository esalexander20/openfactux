/** Quote states shown in the UI: label + badge classes (VENCIDA is computed by the backend from valida_hasta). */
export const ESTADO_COT: Record<string, [string, string]> = {
  BORRADOR: ["Borrador", "bg-background-gray-primary text-text-secondary"],
  POR_APROBAR: ["Por aprobar", "bg-amber-100 text-amber-800 dark:bg-amber-500/15 dark:text-amber-300"],
  APROBADA: ["Aprobada", "bg-sky-100 text-sky-800 dark:bg-sky-500/15 dark:text-sky-300"],
  ENVIADA: ["Enviada", "bg-indigo-100 text-indigo-800 dark:bg-indigo-500/15 dark:text-indigo-300"],
  ACEPTADA: ["Aceptada", "bg-green-100 text-green-800 dark:bg-green-500/15 dark:text-green-300"],
  FACTURADA: ["Facturada", "bg-emerald-200 text-emerald-900 dark:bg-emerald-500/20 dark:text-emerald-200"],
  RECHAZADA: ["Rechazada", "bg-red-100 text-red-800 dark:bg-red-500/15 dark:text-red-300"],
  VENCIDA: ["Vencida", "bg-orange-100 text-orange-800 dark:bg-orange-500/15 dark:text-orange-300"],
  ANULADA: ["Anulada", "bg-red-100 text-red-800 dark:bg-red-500/15 dark:text-red-300"],
  REEMPLAZADA: ["Reemplazada", "bg-background-gray-primary text-text-tertiary"],
};

export const moneyUsd = (n: number) => n.toLocaleString("es-SV", { style: "currency", currency: "USD" });
