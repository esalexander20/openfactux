import ClientesView from "@/components/directorio/ClientesView";
import { apiGet, Cliente, Me } from "@/lib/api-server";
import { puedeEmitir } from "@/lib/roles";
import { CLIENTE_CATS, getCatalogos } from "@/lib/catalogos";

export const metadata = { title: "Clientes" };

export default async function ClientesPage({ searchParams }: { searchParams: Promise<{ q?: string }> }) {
  const q = ((await searchParams).q ?? "").slice(0, 50);
  const [rows, cat, me] = await Promise.all([apiGet<Cliente[]>(`clientes?q=${encodeURIComponent(q)}`), getCatalogos(...CLIENTE_CATS), apiGet<Me>("me")]);
  return <ClientesView rows={rows} q={q} cat={cat} editable={puedeEmitir(me.role)} />;
}
