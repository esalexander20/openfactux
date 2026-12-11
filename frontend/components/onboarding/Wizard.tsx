"use client";

import EmpresaFields, { HaciendaFields } from "@/components/EmpresaFields";
import Field from "@/components/Field";
import SucursalFields from "@/components/SucursalFields";
import { Card } from "@/components/tailgrids/core/card";
import type { Clasificacion, Company } from "@/lib/api-server";
import type { Catalogos } from "@/lib/catalogos";
import { api, ApiError, formToObject } from "@/lib/client";
import { FOTOS } from "@/lib/fotos";
import { LogoWithText } from "@/utils/icon";
import Image from "next/image";
import { useState } from "react";

const PASOS = ["Tipo de negocio", "Sus datos", "Hacienda", "Establecimiento"];

const OPCIONES = [
  { id: "freelance" as const, foto: FOTOS.freelancer, titulo: "Freelance / profesional independiente",
    texto: "Trabajo por mi cuenta: servicios profesionales, consultoría, diseño, desarrollo…", puntos: ["Un solo establecimiento, configurado por usted", "Clientes y servicios guardados", "Emitir de nuevo su factura mensual en segundos"] },
  { id: "pequena" as const, foto: FOTOS.pequena, titulo: "Pequeña empresa",
    texto: "Tengo un negocio con local, empleados o varios puntos de venta.", puntos: ["Varias sucursales y cajas", "Productos y servicios", "Usuarios con roles"] },
];

export default function Wizard({ company, clasificacion: inicial, cat }: { company: Partial<Company>; clasificacion: Clasificacion | null; cat: Catalogos }) {
  const [clasificacion, setClasificacion] = useState<Clasificacion | null>(inicial);
  const [paso, setPaso] = useState(!inicial ? 0 : !company.nit ? 1 : 2);
  const [error, setError] = useState<ApiError | null>(null);
  const [busy, setBusy] = useState(false);

  async function guardar(body: Record<string, unknown>, siguiente?: number) {
    setBusy(true); setError(null);
    try {
      await api("onboarding", "PUT", body);
      // eslint-disable-next-line @next/next/no-location-assign-relative-destination -- full reload: the dashboard is server-rendered
      if (siguiente === undefined) return window.location.assign("/");
      setPaso(siguiente);
    } catch (e) {
      setError(e as ApiError);
    } finally {
      setBusy(false);
    }
  }

  const submit = (step: string, siguiente?: number, map?: (d: Record<string, unknown>) => Record<string, unknown>) =>
    (e: React.FormEvent<HTMLFormElement>) => {
      e.preventDefault();
      const d = formToObject(e.currentTarget);
      guardar({ step, ...(map ? map(d) : d) }, siguiente);
    };

  return (
    <div className="mx-auto max-w-4xl space-y-8 px-4 py-10">
      <div className="flex flex-wrap items-center justify-between gap-4">
        <LogoWithText />
        <ol className="flex flex-wrap gap-2 text-xs" aria-label="Pasos">
          {PASOS.map((p, i) => (
            <li key={p} aria-current={i === paso ? "step" : undefined}
              className={`rounded-full px-3 py-1 font-medium ${i === paso ? "bg-brand-500 text-white" : i < paso ? "bg-badge-success-background text-badge-success-text" : "bg-background-gray-primary text-text-tertiary"}`}>
              {i < paso ? "✓ " : `${i + 1}. `}{p}
            </li>
          ))}
        </ol>
      </div>

      {error && (
        <div role="alert" className="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-700 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-300">
          <p className="font-medium">{error.message}</p>
          {error.errors && <ul className="list-disc pl-5">{Object.values(error.errors).flat().map((m) => <li key={String(m)}>{String(m)}</li>)}</ul>}
        </div>
      )}

      {paso === 0 && (
        <section className="space-y-6">
          <div>
            <h1 className="h1">¿Cómo trabaja?</h1>
            <p className="text-sm text-text-tertiary">Adaptamos la aplicación a su forma de facturar. Puede cambiarlo después.</p>
          </div>
          <div className="grid gap-5 md:grid-cols-2">
            {OPCIONES.map((o) => (
              <button key={o.id} type="button" disabled={busy}
                onClick={() => { setClasificacion(o.id); guardar({ step: "clasificacion", clasificacion: o.id }, 1); }}
                className={`group overflow-hidden rounded-2xl border bg-card-background text-left shadow-xs outline-none transition hover:-translate-y-0.5 hover:shadow-md focus-visible:ring-4 focus-visible:ring-brand-500/30 ${clasificacion === o.id ? "border-brand-500" : "border-card-border"}`}>
                <div className="relative h-48">
                  <Image src={o.foto.src} alt="" fill sizes="(min-width: 768px) 50vw, 100vw" className="object-cover transition duration-300 group-hover:scale-105" />
                </div>
                <div className="space-y-3 p-5">
                  <h2 className="text-lg font-semibold text-text-primary">{o.titulo}</h2>
                  <p className="text-sm text-text-secondary">{o.texto}</p>
                  <ul className="space-y-1 text-sm text-text-tertiary">{o.puntos.map((p) => <li key={p}>✓ {p}</li>)}</ul>
                  <p className="text-[11px] text-text-tertiary">Foto: {o.foto.credit.autor} / Unsplash</p>
                </div>
              </button>
            ))}
          </div>
        </section>
      )}

      {paso === 1 && (
        <Card className="p-6">
          <form onSubmit={submit("empresa", 2, (d) => ({ ...d, ambiente: "00" }))} className="space-y-5">
            <div>
              <h1 className="h1">{clasificacion === "freelance" ? "Sus datos como contribuyente" : "Datos de la empresa"}</h1>
              <p className="text-sm text-text-tertiary">Tal como están registrados en el Ministerio de Hacienda. Aparecerán en cada factura.</p>
            </div>
            <EmpresaFields c={company} cat={cat} freelance={clasificacion === "freelance"} />
            <Nav busy={busy} atras={() => setPaso(0)} />
          </form>
        </Card>
      )}

      {paso === 2 && (
        <Card className="p-6">
          <form onSubmit={submit("hacienda", 3)} className="space-y-5">
            <div>
              <h1 className="h1">Conexión con Hacienda</h1>
              <p className="text-sm text-text-tertiary">
                Credenciales del portal de factura electrónica y de su certificado de firma. Se guardan cifradas y nunca se muestran.
                Puede dejarlas en blanco y completarlas después en «{clasificacion === "freelance" ? "Mi negocio" : "Empresa"}»;
                sin ellas podrá validar documentos, pero no enviarlos.
              </p>
            </div>
            <HaciendaFields c={company} />
            <Nav busy={busy} atras={() => setPaso(1)} continuar="Continuar" />
          </form>
        </Card>
      )}

      {paso === 3 && clasificacion === "freelance" && (
        <Card className="p-6 space-y-4">
          <h1 className="h1">¡Todo listo!</h1>
          <p className="text-sm text-text-secondary">
            Crearemos su establecimiento <b>Principal</b> (código M001, punto de venta P001) con la dirección de su negocio.
            Así cada factura saldrá numerada correctamente, sin que tenga que configurar nada más.
          </p>
          <div className="flex justify-between">
            <button type="button" className="btn-ghost" onClick={() => setPaso(2)}>Atrás</button>
            <button type="button" className="btn" disabled={busy} onClick={() => guardar({ step: "establecimiento" })}>
              {busy ? "Preparando…" : "Empezar a facturar"}
            </button>
          </div>
        </Card>
      )}

      {paso === 3 && clasificacion === "pequena" && (
        <Card className="p-6">
          <form onSubmit={submit("establecimiento", undefined, ({ pv, ...sucursal }) => ({ sucursal, punto_venta: pv }))} className="space-y-5">
            <div>
              <h1 className="h1">Su primer establecimiento</h1>
              <p className="text-sm text-text-tertiary">Use los códigos que Hacienda le asignó (p. ej. M001 casa matriz, S001 sucursal). Podrá agregar más después.</p>
            </div>
            <SucursalFields cat={cat} s={{ id: "", nombre: "Casa matriz", tipoEstablecimiento: "02", codEstableMH: "M001", codEstable: null, activo: true, direccion: company.direccion ?? { departamento: "", municipio: "", complemento: "" } }} />
            <div className="grid gap-3 sm:grid-cols-3">
              <Field label="Punto de venta" name="pv.nombre" defaultValue="Caja 1" required maxLength={150} />
              <Field label="Código MH del punto de venta" name="pv.codPuntoVentaMH" defaultValue="P001" required pattern="[A-Z0-9]{4}" maxLength={4} />
            </div>
            <Nav busy={busy} atras={() => setPaso(2)} continuar="Empezar a facturar" />
          </form>
        </Card>
      )}
    </div>
  );
}

function Nav({ busy, atras, continuar = "Guardar y continuar" }: { busy: boolean; atras: () => void; continuar?: string }) {
  return (
    <div className="flex justify-between">
      <button type="button" className="btn-ghost" onClick={atras}>Atrás</button>
      <button className="btn" disabled={busy}>{busy ? "Guardando…" : continuar}</button>
    </div>
  );
}
