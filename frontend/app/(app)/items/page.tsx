import ItemsView from "@/components/directorio/ItemsView";
import { apiGet, ItemGuardado, Me } from "@/lib/api-server";
import { getCatalogos } from "@/lib/catalogos";
import { puedeEmitir } from "@/lib/roles";

export const metadata = { title: "Productos y servicios" };

export default async function ItemsPage({ searchParams }: { searchParams: Promise<{ q?: string }> }) {
  const q = ((await searchParams).q ?? "").slice(0, 50);
  const [rows, cat, me] = await Promise.all([
    apiGet<ItemGuardado[]>(`items?q=${encodeURIComponent(q)}`), getCatalogos("CAT-011", "CAT-014"), apiGet<Me>("me"),
  ]);
  return <ItemsView rows={rows} q={q} cat={cat} freelance={me.company?.clasificacion === "freelance"} editable={puedeEmitir(me.role)} inventario={!!me.company?.modo_inventario} />;
}
