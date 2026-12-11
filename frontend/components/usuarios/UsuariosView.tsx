"use client";

import { Badge } from "@/components/tailgrids/core/badge";
import { Dialog, DialogHeader, DialogTitle } from "@/components/tailgrids/core/dialog";
import { Backdrop } from "@/components/tailgrids/core/overlay";
import { api, ApiError, formToObject } from "@/lib/client";
import { ROLES, type Rol, type Usuario } from "@/lib/roles";
import { useRouter } from "next/navigation";
import { useState } from "react";

export default function UsuariosView({ usuarios, yo }: { usuarios: Usuario[]; yo: string }) {
  const router = useRouter();
  const [invitando, setInvitando] = useState(false);
  const [enlace, setEnlace] = useState<{ nombre: string; url: string } | null>(null);
  const [error, setError] = useState<ApiError | null>(null);
  const [rolNuevo, setRolNuevo] = useState<Rol>("emisor");
  const [busy, setBusy] = useState(false);

  async function invitar(e: React.FormEvent<HTMLFormElement>) {
    e.preventDefault();
    setBusy(true); setError(null);
    try {
      const u = await api<Usuario & { enlace_activacion: string }>("usuarios", "POST", { ...formToObject(e.currentTarget), role: rolNuevo });
      setInvitando(false);
      setEnlace({ nombre: u.name, url: u.enlace_activacion });
      router.refresh();
    } catch (err) {
      setError(err as ApiError);
    } finally {
      setBusy(false);
    }
  }

  async function cambiar(u: Usuario, cambios: Partial<Pick<Usuario, "role" | "activo">>) {
    if (cambios.activo === false && !confirm(`¿Desactivar a ${u.name}? Se cerrarán sus sesiones de inmediato.`)) return;
    try {
      await api(`usuarios/${u.id}`, "PUT", cambios);
      router.refresh();
    } catch (err) {
      alert((err as ApiError).message + " " + Object.values((err as ApiError).errors ?? {}).flat().join(" "));
    }
  }

  async function nuevoEnlace(u: Usuario) {
    const r = await api<{ enlace_activacion: string }>(`usuarios/${u.id}/enlace`, "POST");
    setEnlace({ nombre: u.name, url: r.enlace_activacion });
    router.refresh();
  }

  return (
    <>
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h1 className="h1">Usuarios</h1>
          <p className="text-sm text-text-tertiary">Invite a su equipo y defina qué puede hacer cada persona.</p>
        </div>
        <button className="btn" onClick={() => { setError(null); setInvitando(true); }}>+ Invitar usuario</button>
      </div>

      {enlace && (
        <div role="status" className="card space-y-2 border-brand-500/40">
          <p className="font-medium text-text-primary">Enlace de activación para {enlace.nombre}</p>
          <p className="text-sm text-text-secondary">Compártalo por un canal seguro. Es de un solo uso y vence en 72 horas; no se volverá a mostrar.</p>
          <div className="flex flex-wrap gap-2">
            <input readOnly value={enlace.url} className="input flex-1 font-mono text-xs" aria-label="Enlace de activación" onFocus={(e) => e.currentTarget.select()} />
            <button className="btn-ghost" onClick={() => navigator.clipboard.writeText(enlace.url)}>Copiar</button>
            <button className="btn-ghost" onClick={() => setEnlace(null)}>Listo</button>
          </div>
        </div>
      )}

      <section className="card overflow-x-auto">
        <table className="table">
          <thead><tr><th>Persona</th><th>Rol</th><th>Estado</th><th className="text-right">Acciones</th></tr></thead>
          <tbody>
            {usuarios.map((u) => {
              const soyYo = u.id === yo;
              return (
                <tr key={u.id}>
                  <td><span className="font-medium">{u.name}{soyYo && <span className="ml-2 text-xs text-text-tertiary">(usted)</span>}</span><span className="block text-xs text-text-tertiary">{u.email}</span></td>
                  <td>
                    <select aria-label={`Rol de ${u.name}`} className="input min-w-40" value={u.role} disabled={soyYo || !u.activo}
                      onChange={(e) => cambiar(u, { role: e.target.value as Rol })}>
                      {(Object.keys(ROLES) as Rol[]).map((r) => <option key={r} value={r}>{ROLES[r].nombre}</option>)}
                    </select>
                  </td>
                  <td>
                    {!u.activo ? <Badge size="sm" color="gray" className="px-2.5">Inactivo</Badge>
                      : u.pendiente_activacion ? <Badge size="sm" color="warning" className="px-2.5">Pendiente de activación</Badge>
                      : <Badge size="sm" color="success" className="px-2.5">Activo</Badge>}
                  </td>
                  <td className="whitespace-nowrap text-right">
                    {u.activo && u.pendiente_activacion && <button className="text-sm font-medium text-brand-500 hover:underline" onClick={() => nuevoEnlace(u)}>Nuevo enlace</button>}
                    {!soyYo && (u.activo
                      ? <button className="ml-4 text-sm font-medium text-red-600 hover:underline dark:text-red-400" onClick={() => cambiar(u, { activo: false })}>Desactivar</button>
                      : <button className="ml-4 text-sm font-medium text-brand-500 hover:underline" onClick={() => cambiar(u, { activo: true })}>Reactivar</button>)}
                  </td>
                </tr>
              );
            })}
          </tbody>
        </table>
      </section>

      <section className="grid gap-3 sm:grid-cols-3" aria-label="Qué puede hacer cada rol">
        {(Object.keys(ROLES) as Rol[]).map((r) => (
          <div key={r} className="rounded-xl border border-card-border p-4">
            <p className="text-sm font-semibold text-text-primary">{ROLES[r].nombre}</p>
            <p className="text-xs text-text-tertiary">{ROLES[r].descripcion}</p>
          </div>
        ))}
      </section>

      <Backdrop isOpen={invitando} onOpenChange={setInvitando}>
        <Dialog aria-label="Invitar usuario" className="max-w-xl">
          <DialogHeader><DialogTitle>Invitar usuario</DialogTitle></DialogHeader>
          <form onSubmit={invitar} className="mt-4 space-y-4">
            <label className="block"><span className="label">Nombre</span><input name="name" required maxLength={255} className="input" /></label>
            <label className="block"><span className="label">Correo</span><input name="email" type="email" required maxLength={255} className="input" /></label>
            <fieldset>
              <legend className="label">Rol</legend>
              <div className="grid gap-2">
                {(Object.keys(ROLES) as Rol[]).map((r) => (
                  <label key={r} className={`cursor-pointer rounded-xl border p-3 ${rolNuevo === r ? "border-brand-500 bg-brand-500/5" : "border-card-border"}`}>
                    <input type="radio" name="rol_ui" value={r} checked={rolNuevo === r} onChange={() => setRolNuevo(r)} className="sr-only" />
                    <span className="block text-sm font-medium text-text-primary">{ROLES[r].nombre}</span>
                    <span className="block text-xs text-text-tertiary">{ROLES[r].descripcion}</span>
                  </label>
                ))}
              </div>
            </fieldset>
            {error && (
              <div role="alert" className="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-700 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-300">
                {error.message} {Object.values(error.errors ?? {}).flat().join(" ")}
              </div>
            )}
            <div className="flex justify-end gap-2">
              <button type="button" className="btn-ghost" onClick={() => setInvitando(false)}>Cancelar</button>
              <button className="btn" disabled={busy}>{busy ? "Creando…" : "Crear invitación"}</button>
            </div>
          </form>
        </Dialog>
      </Backdrop>
    </>
  );
}
