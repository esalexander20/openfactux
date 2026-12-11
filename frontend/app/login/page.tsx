"use client";

import AuthLayout from "@/components/marketing/AuthLayout";
import { FOTOS } from "@/lib/fotos";
import { useState } from "react";

export default function LoginPage() {
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);

  async function onSubmit(e: React.FormEvent<HTMLFormElement>) {
    e.preventDefault();
    setBusy(true); setError("");
    const fd = new FormData(e.currentTarget);
    const res = await fetch("/api/auth/login", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ email: fd.get("email"), password: fd.get("password") }),
    });
    // eslint-disable-next-line @next/next/no-location-assign-relative-destination -- full reload resets server-rendered session state
    if (res.ok) return window.location.assign("/");
    setError((await res.json().catch(() => null))?.message ?? "No se pudo iniciar sesión");
    setBusy(false);
  }

  return (
    <AuthLayout image={FOTOS.escritorio.src} alt={FOTOS.escritorio.alt} credit={FOTOS.escritorio.credit}
      headline="Factura electrónica para independientes y pequeños negocios en El Salvador.">
      <div>
        <h1 className="h1">Bienvenido de nuevo</h1>
        <p className="mt-1 text-sm text-text-tertiary">Ingrese para emitir y consultar sus documentos tributarios.</p>
      </div>
      <form onSubmit={onSubmit} className="space-y-4">
        <label className="block"><span className="label">Correo</span>
          <input name="email" type="email" required autoComplete="username" maxLength={255} className="input" /></label>
        <label className="block"><span className="label">Contraseña</span>
          <input name="password" type="password" required autoComplete="current-password" maxLength={255} className="input" /></label>
        {error && <p role="alert" className="text-sm text-red-600">{error}</p>}
        <button className="btn w-full" disabled={busy}>{busy ? "Ingresando…" : "Ingresar"}</button>
      </form>
      <p className="text-xs text-text-tertiary">¿Aún no tiene cuenta? El acceso es por invitación: solicítela a su proveedor.</p>
    </AuthLayout>
  );
}
