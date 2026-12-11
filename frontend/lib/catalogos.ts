import "server-only";
import { LARAVEL_API_URL } from "./session";

export type CatItem = { codigo: string; valor: string; departamento?: string };
export type Catalogos = Record<string, { nombre: string; items: CatItem[] }>;

/**
 * Hacienda catalogs from the backend (public reference data, no tenant data).
 * Cached by Next for a day and shared by every user; the backend sends ETag/Cache-Control too.
 */
export async function getCatalogos(...cats: string[]): Promise<Catalogos> {
  const res = await fetch(`${LARAVEL_API_URL}/api/catalogos?cat=${cats.join(",")}`, {
    headers: { Accept: "application/json" },
    next: { revalidate: 86400, tags: ["catalogos"] },
  });
  if (!res.ok) throw new Error(`catalogos ${res.status}`);
  return (await res.json()).catalogos;
}

export const DIRECCION = ["CAT-012", "CAT-013", "CAT-008"];
// Lists of catalogs per form live here (server-safe): constants exported from "use client" files
// reach server components as client references, not values.
export const CLIENTE_CATS = ["CAT-012", "CAT-013", "CAT-008", "CAT-019", "CAT-022"];
