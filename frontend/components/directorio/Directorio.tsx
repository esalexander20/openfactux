"use client";

import EmptyState from "@/components/EmptyState";
import JsonForm from "@/components/JsonForm";
import { Dialog, DialogHeader, DialogTitle } from "@/components/tailgrids/core/dialog";
import { Backdrop } from "@/components/tailgrids/core/overlay";
import { api } from "@/lib/client";
import { useRouter } from "next/navigation";
import { useState } from "react";

type Row = { id: string } & Record<string, unknown>;

/** Searchable list + create/edit dialog for a company directory (clientes, items). */
export default function Directorio<T extends Row>({ titulo, singular, path, rows, q, columns, renderForm, vacio, transform, editable = true, acciones }: {
  titulo: string; singular: string; path: string; rows: T[]; q: string;
  columns: { label: string; render: (r: T) => React.ReactNode; className?: string }[];
  renderForm: (r?: T) => React.ReactNode;
  vacio: { titulo: string; texto: string };
  /** Extra header buttons (e.g. Excel import/export). */
  acciones?: React.ReactNode;
  transform?: Record<string, unknown>;
  /** false for read-only users: no create/edit/delete (the API refuses them anyway). */
  editable?: boolean;
}) {
  const router = useRouter();
  const [editing, setEditing] = useState<T | "new" | null>(null);

  async function desactivar(r: T) {
    if (!confirm(`¿Eliminar «${String(r.nombre ?? r.descripcion)}» de la lista?`)) return;
    await api(`${path}/${r.id}`, "DELETE").catch((e) => alert(e.message));
    router.refresh();
  }

  return (
    <>
      <div className="flex flex-wrap items-center justify-between gap-3">
        <h1 className="h1">{titulo}</h1>
        <div className="flex flex-wrap gap-2">
          {acciones}
          {editable && <button className="btn" onClick={() => setEditing("new")}>+ Nuevo {singular}</button>}
        </div>
      </div>
      <form className="flex max-w-md gap-2">
        <input name="q" defaultValue={q} placeholder="Buscar…" className="input" aria-label={`Buscar ${titulo.toLowerCase()}`} />
        <button className="btn-ghost">Buscar</button>
      </form>
      <section className="card">
        {rows.length === 0 ? (
          <EmptyState titulo={q ? "Sin resultados" : vacio.titulo} texto={q ? "Pruebe con otro término." : vacio.texto}>
            {!q && editable && <button className="btn" onClick={() => setEditing("new")}>+ Nuevo {singular}</button>}
          </EmptyState>
        ) : (
          <div className="overflow-x-auto">
            <table className="table">
              <thead><tr>{columns.map((c) => <th key={c.label} className={c.className}>{c.label}</th>)}<th /></tr></thead>
              <tbody>
                {rows.map((r) => (
                  <tr key={r.id}>
                    {columns.map((c) => <td key={c.label} className={c.className}>{c.render(r)}</td>)}
                    <td className="whitespace-nowrap text-right">
                      {editable && <>
                      <button className="text-sm font-medium text-brand-500 hover:underline" onClick={() => setEditing(r)}>Editar</button>
                      <button className="ml-3 text-sm text-red-600 hover:underline" onClick={() => desactivar(r)}>Eliminar</button>
                      </>}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </section>

      <Backdrop isOpen={editing !== null} onOpenChange={(open) => !open && setEditing(null)}>
        <Dialog aria-label={singular} className="max-h-[90vh] max-w-3xl overflow-y-auto">
          <DialogHeader><DialogTitle>{editing === "new" ? `Nuevo ${singular}` : `Editar ${singular}`}</DialogTitle></DialogHeader>
          {editing !== null && (
            <div className="mt-4">
              <JsonForm path={editing === "new" ? path : `${path}/${editing.id}`} method={editing === "new" ? "POST" : "PUT"}
                extra={transform} onSaved={() => setEditing(null)}>
                {renderForm(editing === "new" ? undefined : editing)}
              </JsonForm>
            </div>
          )}
        </Dialog>
      </Backdrop>
    </>
  );
}
