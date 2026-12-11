"use client";

import AuthLayout from "@/components/marketing/AuthLayout";
import { FOTOS } from "@/lib/fotos";
import { useSearchParams } from "next/navigation";
import { Suspense, useState } from "react";

function ActivarForm() {
  const token = useSearchParams().get("token") ?? "";
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);

  async function onSubmit(e: React.FormEvent<HTMLFormElement>) {
    e.preventDefault();
    const fd = new FormData(e.currentTarget);
    if (fd.get("password") !== fd.get("confirmar")) return setError("Las contraseñas no coinciden.");
    setBusy(true); setError("");
    const res = await fetch("/api/auth/activar", {
      method: "POST", headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ token, password: fd.get("password") }),
    });
    // eslint-disable-next-line @next/next/no-location-assign-relative-destination -- full reload resets server-rendered session state
    if (res.ok) return window.location.assign("/bienvenida");
    const data = await res.json().catch(() => null);
    setError([data?.message, ...Object.values(data?.errors ?? {}).flat()].filter(Boolean).join(" ") || "No se pudo activar la cuenta.");
    setBusy(false);
  }

  if (!/^[a-f0-9]{64}$/.test(token)) {
    return <p role="alert" className="text-sm text-red-600">El enlace de activación no es válido. Solicite uno nuevo a su proveedor.</p>;
  }

  return (
    <form onSubmit={onSubmit} className="space-y-4">
      <label className="block"><span className="label">Nueva contraseña</span>
        <input name="password" type="password" required minLength={12} maxLength={255} autoComplete="new-password" className="input" /></label>
      <label className="block"><span className="label">Confirmar contraseña</span>
        <input name="confirmar" type="password" required minLength={12} maxLength={255} autoComplete="new-password" className="input" /></label>
      <p className="text-xs text-text-tertiary">Mínimo 12 caracteres, con letras y números.</p>
      {error && <p role="alert" className="text-sm text-red-600">{error}</p>}
      <button className="btn w-full" disabled={busy}>{busy ? "Activando…" : "Activar cuenta"}</button>
    </form>
  );
}

export default function ActivarPage() {
  return (
    <AuthLayout image={FOTOS.freelancer.src} alt={FOTOS.freelancer.alt} credit={FOTOS.freelancer.credit}
      headline="Configure su cuenta en minutos y emita su primera factura electrónica hoy.">
      <div>
        <h1 className="h1">Active su cuenta</h1>
        <p className="mt-1 text-sm text-text-tertiary">Defina su contraseña para continuar con la configuración de su negocio.</p>
      </div>
      <Suspense><ActivarForm /></Suspense>
    </AuthLayout>
  );
}
