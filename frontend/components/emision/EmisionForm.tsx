"use client";

import CatalogSelect from "@/components/catalogos/CatalogSelect";
import ConfigPendiente from "@/components/ConfigPendiente";
import Field from "@/components/Field";
import SearchPicker from "@/components/SearchPicker";
import type { Cliente } from "@/lib/api-server";
import type { Catalogos } from "@/lib/catalogos";
import { api, ApiError, formToObject } from "@/lib/client";
import { construirDocumento, TIPO_INFO, totales, type Relacionado, type TipoEmitible } from "@/lib/documentos";
import { totalLetras, type Item } from "@/lib/dte";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { useEffect, useMemo, useRef, useState } from "react";
import { createPortal } from "react-dom";
import LineItems from "./LineItems";
import { ReceptorCampos, receptorCompleto, receptorDesdeForm } from "./receptores";

type R = Record<string, any>; // eslint-disable-line @typescript-eslint/no-explicit-any
type Issue = { path: string; message: string };
/** An issue tied to the control it belongs to (el), the box its message is shown in (caja) and that control's label. */
type Marca = Issue & { el: HTMLElement | null; caja: HTMLElement | null; etiqueta: string; id: string };
type Envio = { body: { punto_venta_id: string; dte: R }; receptor: string; documento: string; puntoVenta: string };

/** Prefill: "Emitir de nuevo" (?desde=), "Facturar" a saved client (?cliente=) or a nota from a CCF (?nota=). */
export type Inicial = {
  tipo?: TipoEmitible; cliente?: R | null; items?: Item[]; retencion?: boolean;
  pago?: { codigo?: string; referencia?: string | null }; observaciones?: string | null;
  nota?: { relacionado: Relacionado; receptor: R; numeroControl: string };
  /** Invoicing an accepted quote: its id travels with the emission and links the invoice to it. */
  cotizacion?: { id: string; numero: string };
};

const TIPOS_SELECCIONABLES: TipoEmitible[] = ["01", "03", "11", "14"];
const PAGO_KEY = "facturapp.ultimaFormaPago"; // per-browser convenience only
const ultimaFormaPago = () => { try { return typeof window === "undefined" ? null : localStorage.getItem(PAGO_KEY); } catch { return null; } };

/** Hacienda paths that the form collects under another name. */
const ALIAS: Record<string, string> = {
  "resumen.pagos.0.codigo": "pago.codigo", "resumen.pagos.0.referencia": "pago.referencia",
  "resumen.observaciones": "observaciones", "receptor.nombrePais": "receptor.codPais",
};
const ZONAS: Record<string, string> = {
  emisor: "Datos de su empresa o sucursal", resumen: "Totales del documento", cuerpoDocumento: "Detalle",
  receptor: "Cliente", identificacion: "Identificación del documento", documentoRelacionado: "Documento relacionado",
};

/** The control for a Hacienda JSON path ("/receptor/direccion/municipio" → name "receptor.direccion.municipio"),
 *  walking up to the line (data-path) when the field is computed, e.g. /cuerpoDocumento/0/ivaItem. */
function localizar(form: HTMLFormElement, path: string): HTMLElement | null {
  const partes = path.split("/").filter(Boolean);
  for (let n = partes.length; n >= 2; n--) {
    const clave = partes.slice(0, n).join(".");
    const q = CSS.escape(ALIAS[clave] ?? clave);
    const el = form.querySelector<HTMLElement>(`[data-campo="${q}"] input:not([type=hidden])`)
      ?? form.querySelector<HTMLElement>(`[name="${q}"]:not([type=hidden]), [data-path="${q}"]`);
    if (el) return el;
  }
  return null;
}

/** First control that fails the browser's own checks (required, pattern, min…). */
function primerInvalido(root: ParentNode) {
  return [...root.querySelectorAll<HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement>("input, select, textarea")].find((el) => !el.checkValidity());
}

function marcar(form: HTMLFormElement, issues: Issue[]): Marca[] {
  return issues.map((i, k) => {
    const el = localizar(form, i.path);
    const caja = el?.closest<HTMLElement>("label, [data-campo], fieldset") ?? null;
    const etiqueta = el?.dataset.etiqueta ?? caja?.querySelector(".label")?.textContent
      ?? ZONAS[i.path.split("/")[1] ?? ""] ?? "Documento";
    return { ...i, el, caja, etiqueta, id: `error-${k}` };
  });
}

function ir(el: HTMLElement | null) {
  if (!el) return;
  el.closest("details")?.setAttribute("open", "");
  el.scrollIntoView({ block: "center", behavior: "smooth" });
  el.focus({ preventScroll: true });
}

const AMBIENTE: Record<string, [string, string]> = {
  "11": ["11 · Local (simulado)", "No se envía a Hacienda; el sello es simulado y el documento no tiene validez."],
  "00": ["00 · Pruebas de Hacienda", "Se envía al ambiente de pruebas de Hacienda y usa un número de control."],
  "01": ["01 · Producción", "Documento tributario con validez legal. Solo se corrige invalidándolo."],
};

export default function EmisionForm({ puntos, versiones, cat, freelance = false, local = false, ambiente = "00", enContingencia = [], inicial }: {
  puntos: { id: string; label: string }[]; versiones: Record<string, number>; cat: Catalogos; freelance?: boolean; local?: boolean;
  ambiente?: string; /** puntos de venta with an active contingency: their documents are signed and kept, not sent */ enContingencia?: string[]; inicial?: Inicial;
}) {
  const router = useRouter();
  const formRef = useRef<HTMLFormElement>(null);
  const dialogRef = useRef<HTMLDialogElement>(null);
  const nota = inicial?.nota;
  const defTipoItem = freelance ? 2 : 1;
  const nuevaLinea = (): Item => ({ descripcion: "", cantidad: 1, precioUni: 0, montoDescu: 0, tipoItem: defTipoItem, uniMedida: 59 });

  const [tipo, setTipo] = useState<TipoEmitible>(inicial?.tipo ?? (inicial?.cliente?.tipo === "contribuyente" ? "03" : "01"));
  const [items, setItems] = useState<Item[]>(inicial?.items?.length ? inicial.items : [nuevaLinea()]);
  const [retencionIva, setRetencionIva] = useState(inicial?.retencion ?? Boolean(inicial?.cliente?.gran_contribuyente));
  const [retencionRenta, setRetencionRenta] = useState(false);
  const [tipoItemExpor, setTipoItemExpor] = useState(2);
  const [cliente, setCliente] = useState<R | null>(inicial?.cliente ?? null);
  const [nombreReceptor, setNombreReceptor] = useState<string>(nota?.receptor.nombre ?? inicial?.cliente?.nombre ?? "");
  const [editarReceptor, setEditarReceptor] = useState(false);
  const [errores, setErrores] = useState<Marca[] | null>(null);
  const [valido, setValido] = useState(false);
  const [error, setError] = useState<ApiError | null>(null);
  const [config, setConfig] = useState<{ mensaje?: string; faltantes?: string[]; ambiente?: string } | null>(null);
  const [aviso, setAviso] = useState("");
  const [busy, setBusy] = useState<"" | "validate" | "emit" | "send">("");
  const [envio, setEnvio] = useState<Envio | null>(null);
  const sucio = useRef(false);
  // Steps fold: one open at a time; `hecho` = furthest step reached. Pre-filled forms start at the detail.
  const pasoInicial = nota || inicial?.cliente ? 3 : inicial?.tipo ? 2 : 1;
  const [paso, setPaso] = useState(pasoInicial);
  const [hecho, setHecho] = useState(inicial?.items?.length ? 4 : pasoInicial);
  const [pvId, setPvId] = useState(puntos[0]?.id ?? "");
  // Same source as the effect that sets the select; only shown once step 4 is folded, so no hydration mismatch.
  const [pagoCod, setPagoCod] = useState(() => inicial?.pago?.codigo ?? ultimaFormaPago() ?? "01");
  const movido = useRef(false);

  const info = TIPO_INFO[tipo];
  const amb = local ? "11" : ambiente;
  const contingencia = enContingencia.includes(pvId);
  const opciones = { retencionIva, retencionRenta, relacionado: nota?.relacionado };
  const t = useMemo(() => totales(tipo, items, { retencionIva, retencionRenta }), [tipo, items, retencionIva, retencionRenta]);
  const money = (n: number) => n.toLocaleString("es-SV", { style: "currency", currency: "USD" });
  const reset = () => { setErrores(null); setValido(false); setError(null); setConfig(null); };
  const conClientesGuardados = tipo === "01" || tipo === "03";
  const colapsado = Boolean(conClientesGuardados && cliente && receptorCompleto(tipo, cliente) && !editarReceptor);
  const vivos = errores?.filter((m) => !m.el || m.el.isConnected) ?? [];
  const resumen: Record<number, string> = {
    1: [info.corto, puntos.find((p) => p.id === pvId)?.label].filter(Boolean).join(" · "),
    2: nota ? nota.receptor.nombre : nombreReceptor || "Sin nombre todavía",
    3: `${items.length} ${items.length === 1 ? "línea" : "líneas"} · ${money(t.total)}`,
    4: tipo === "05" || tipo === "06" ? "" : cat["CAT-017"].items.find((i) => i.codigo === pagoCod)?.valor ?? "", // notas have no forma de pago
  };
  const estado = (n: number) => ({ abierto: paso === n, alcanzado: n <= hecho, completo: n < hecho, onAbrir: () => abrirPaso(n), resumen: resumen[n] });

  // Last forma de pago used in this browser (freelancers are usually paid by transfer, not cash).
  useEffect(() => {
    if (inicial?.pago?.codigo) return;
    try {
      const v = localStorage.getItem(PAGO_KEY);
      const sel = formRef.current?.elements.namedItem("pago.codigo");
      if (v && sel instanceof HTMLSelectElement && [...sel.options].some((o) => o.value === v)) sel.value = v;
    } catch { /* storage unavailable: keep the default */ }
  }, [inicial?.pago?.codigo, tipo]);

  // Unsaved work: warn before closing the tab or following an in-app link.
  useEffect(() => {
    const salir = (e: BeforeUnloadEvent) => { if (sucio.current) e.preventDefault(); };
    const enlace = (e: MouseEvent) => {
      const a = (e.target as HTMLElement).closest?.("a[href]");
      if (!sucio.current || !a || e.defaultPrevented) return; // includes links inside the form (Credenciales, Mi negocio)
      if (!confirm("Tiene un documento sin emitir. ¿Salir y perder lo que escribió?")) { e.preventDefault(); e.stopPropagation(); }
    };
    window.addEventListener("beforeunload", salir);
    document.addEventListener("click", enlace, true);
    return () => { window.removeEventListener("beforeunload", salir); document.removeEventListener("click", enlace, true); };
  }, []);

  // Link every flagged control to its message (screen readers) and take the user to the first one.
  useEffect(() => {
    if (!errores?.length) return;
    for (const m of errores) {
      m.el?.setAttribute("aria-invalid", "true");
      if (m.caja && m.el?.tagName !== "FIELDSET") m.el?.setAttribute("aria-describedby", m.id);
    }
    return () => { for (const m of errores) { m.el?.removeAttribute("aria-invalid"); m.el?.removeAttribute("aria-describedby"); } };
  }, [errores]);

  // Bring the newly opened step into view (not on first render).
  useEffect(() => {
    if (!movido.current && paso === pasoInicial) return;
    movido.current = true;
    formRef.current?.querySelector(`[data-paso="${paso}"]`)?.scrollIntoView({ block: "start", behavior: "smooth" });
  }, [paso, pasoInicial]);

  useEffect(() => {
    const d = dialogRef.current;
    if (envio && d && !d.open) d.showModal();
  }, [envio]);

  function cambio(e: React.FormEvent<HTMLFormElement>) {
    sucio.current = true;
    setValido(false);
    const target = e.target as HTMLElement;
    if (target instanceof HTMLInputElement && target.name === "receptor.nombre") setNombreReceptor(target.value);
    if (target instanceof HTMLSelectElement && target.name === "punto_venta_id") setPvId(target.value);
    if (target instanceof HTMLSelectElement && target.name === "pago.codigo") setPagoCod(target.value);
    // Editing a field clears only that field's message; the rest stay until the next validation.
    setErrores((prev) => {
      const quedan = prev?.filter((m) => !(m.el && (m.el === target || m.el.contains(target))));
      return quedan?.length ? quedan : null;
    });
  }

  function abrirPaso(n: number) {
    setPaso(n);
    setHecho((h) => Math.max(h, n));
  }

  /** Open the step that holds `el` (folded steps are display:none), then run `despues` once it is visible. */
  function ver(el: HTMLElement | null, despues: () => void) {
    if (!el) return;
    const n = Number(el.closest<HTMLElement>("[data-paso]")?.dataset.paso);
    if (n) abrirPaso(n);
    el.closest("details")?.setAttribute("open", "");
    setTimeout(despues, 60);
  }

  function continuar(n: number) {
    const sec = formRef.current?.querySelector(`[data-paso="${n}"]`);
    const inv = sec ? primerInvalido(sec) : undefined;
    if (inv) return ver(inv, () => inv.reportValidity());
    if (n === 3 && t.total <= 0) return setAviso("El total debe ser mayor que cero: escriba la cantidad y el precio.");
    setAviso("");
    abrirPaso(n + 1);
  }

  function elegirTipo(nuevo: TipoEmitible) {
    setTipo(nuevo);
    setHecho((h) => Math.min(h, 2)); // the client fields start over for the new type
    reset();
    if (nuevo === "11" || nuevo === "14") { setCliente(null); setNombreReceptor(""); }
  }

  function elegirCliente(c: R | null) {
    setCliente(c);
    setNombreReceptor(c?.nombre ?? "");
    setEditarReceptor(false);
    reset();
    if (c) {
      setTipo(c.tipo === "contribuyente" ? "03" : "01");
      setRetencionIva(Boolean(c.gran_contribuyente));
    }
  }

  async function guardarComo(it: Item) {
    // Saved items are stored without IVA. Keep 6 decimals so a $100.00 price comes back as $100.00 (not 88.50 → $100.01).
    const precio = info.preciosConIva ? Math.round((it.precioUni / 1.13) * 1e6) / 1e6 : it.precioUni;
    const lista = freelance ? "Servicios" : "Productos y servicios";
    try {
      const r = await api<{ existia?: boolean }>("items", "POST", { descripcion: it.descripcion, tipoItem: it.tipoItem, uniMedida: it.uniMedida, precio });
      setAviso(r?.existia ? `«${it.descripcion.slice(0, 40)}» ya estaba en ${lista}: se actualizó su precio.` : `«${it.descripcion.slice(0, 40)}» guardado en ${lista}.`);
      return true;
    } catch (e) {
      setAviso((e as ApiError).message);
      return false;
    }
  }

  function payload(form: HTMLFormElement) {
    const f = formToObject(form) as R;
    const receptor = nota ? nota.receptor : receptorDesdeForm(tipo, f.receptor ?? {}, cat);
    const exp = f.exportacion ?? {};
    const emisorExtra = tipo === "11"
      ? { tipoItemExpor, recintoFiscal: tipoItemExpor === 2 ? null : exp.recintoFiscal ?? null,
          tipoRegimen: tipoItemExpor === 2 ? null : exp.tipoRegimen ?? null, regimen: tipoItemExpor === 2 ? null : exp.regimen ?? null }
      : undefined;
    return {
      punto_venta_id: f.punto_venta_id as string,
      ...(inicial?.cotizacion ? { cotizacion_id: inicial.cotizacion.id } : {}),
      dte: construirDocumento(tipo, { receptor, items, pago: { codigo: f.pago?.codigo ?? "01", referencia: f.pago?.referencia }, observaciones: f.observaciones, opciones, emisorExtra }),
    };
  }

  function mostrar(form: HTMLFormElement, issues: Issue[]) {
    if (colapsado && issues.some((i) => i.path.startsWith("/receptor"))) setEditarReceptor(true);
    const marcas = issues.length ? marcar(form, issues) : null;
    setErrores(marcas);
    const primero = marcas?.find((m) => m.el)?.el ?? null;
    ver(primero, () => ir(primero));
  }

  function fallo(err: unknown, form: HTMLFormElement) {
    const apiErr = err as ApiError;
    if (typeof apiErr.data?.codigo_generacion === "string") { sucio.current = false; return router.push(`/dtes/${encodeURIComponent(apiErr.data.codigo_generacion)}`); }
    if (Array.isArray(apiErr.data?.errors)) mostrar(form, apiErr.data.errors as Issue[]);
    else if (apiErr.data?.tipo === "configuracion") {
      setConfig({ mensaje: apiErr.message, faltantes: apiErr.data.faltantes as string[] | undefined, ambiente: apiErr.data.ambiente as string | undefined });
    } else setError(apiErr);
    setBusy("");
  }

  /** "Solo validar" checks; "Emitir" checks the exact same payload, then asks for confirmation before signing. */
  async function run(e: React.FormEvent<HTMLFormElement>, action: "validate" | "emit") {
    e.preventDefault();
    const form = e.currentTarget;
    // The form is noValidate: a folded step cannot show the browser's message, so open it first.
    const inv = primerInvalido(form);
    if (inv) return ver(inv, () => inv.reportValidity());
    if (t.total <= 0) { abrirPaso(3); return setAviso("El total debe ser mayor que cero: escriba la cantidad y el precio."); }
    setBusy(action); reset();
    try {
      const body = payload(form);
      const v = await api<{ valid: boolean; errors: Issue[]; faltantes?: string[] }>(`dtes/${tipo}/validate`, "POST", body);
      mostrar(form, v.errors);
      if (v.faltantes?.length) setConfig({ faltantes: v.faltantes });
      setBusy("");
      if (!v.valid) return;
      setValido(true);
      if (action === "emit" && !v.faltantes?.length) {
        const r: R = body.dte.receptor ?? {};
        setEnvio({
          body, receptor: r.nombre ?? "—", documento: r.nit ? `NIT ${r.nit}` : r.numDocumento ? `Documento ${r.numDocumento}` : "Consumidor final",
          puntoVenta: puntos.find((p) => p.id === body.punto_venta_id)?.label ?? "",
        });
      }
    } catch (err) {
      fallo(err, form);
    }
  }

  async function confirmar() {
    if (!envio || !formRef.current) return;
    const form = formRef.current;
    dialogRef.current?.close();
    setBusy("send");
    try {
      const res = await api<{ codigo_generacion: string; aviso_cotizacion?: string }>(`dtes/${tipo}/emit`, "POST", envio.body);
      if (res.aviso_cotizacion) alert(res.aviso_cotizacion); // valid invoice, but the quote changed meanwhile: not linked
      try { localStorage.setItem(PAGO_KEY, String(envio.body.dte.resumen?.pagos?.[0]?.codigo ?? "")); } catch { /* optional */ }
      sucio.current = false;
      router.push(`/dtes/${encodeURIComponent(res.codigo_generacion)}`);
    } catch (err) {
      fallo(err, form);
    } finally {
      setEnvio(null);
    }
  }

  const titulos: Record<TipoEmitible, string> = { "01": "Cliente", "03": "Cliente", "05": "Receptor (del crédito fiscal)", "06": "Receptor (del crédito fiscal)", "11": "Cliente en el extranjero", "14": "Proveedor (sujeto excluido)" };
  const botonEmitir = busy === "emit" ? "Validando…" : busy === "send" ? (contingencia ? "Firmando…" : "Firmando y enviando…")
    : contingencia ? "Emitir en contingencia" : local ? "Emitir (simulado local)" : "Revisar y emitir";
  const [ambTitulo, ambTexto] = AMBIENTE[amb] ?? AMBIENTE["00"];

  return (
    <>
      <form ref={formRef} onSubmit={(e) => run(e, ((e.nativeEvent as SubmitEvent).submitter as HTMLButtonElement)?.value === "emit" ? "emit" : "validate")}
        // Enter in a field must never sign: only the buttons submit (textareas keep their new line).
        onKeyDown={(e) => { if (e.key === "Enter" && e.target instanceof HTMLInputElement) e.preventDefault(); }}
        onChange={cambio} noValidate className="grid gap-6 xl:grid-cols-[minmax(0,1fr)_22rem]">
        <div className="min-w-0 space-y-6">
          {/* 1 · Documento */}
          <section className={`card space-y-4 ${paso === 1 ? "" : "py-4"}`} aria-labelledby="s-doc" data-paso="1">
            <Paso n={1} id="s-doc" titulo="Documento" {...estado(1)} />
            <div id="s-doc-cuerpo" className={paso === 1 ? "space-y-4" : "hidden"}>
            {nota ? (
              <div className="rounded-xl border border-brand-500/40 bg-brand-500/5 p-4 text-sm">
                <p className="font-semibold text-text-primary">{info.nombre}</p>
                <p className="text-text-secondary">Relacionada con el crédito fiscal <span className="font-mono text-xs">{nota.numeroControl}</span> del {nota.relacionado.fechaEmision}.</p>
              </div>
            ) : (
              <div role="radiogroup" aria-label="Tipo de documento" className="grid gap-3 sm:grid-cols-2 2xl:grid-cols-4">
                {TIPOS_SELECCIONABLES.filter((x) => versiones[x]).map((x) => (
                  <label key={x} title={`Código ${x} · versión ${versiones[x]} del formato de Hacienda`}
                    className={`cursor-pointer rounded-xl border p-3 transition-colors focus-within:ring-4 focus-within:ring-brand-500/20 ${tipo === x ? "border-brand-500 bg-brand-500/5" : "border-card-border hover:bg-background-gray-primary/50"}`}>
                    <input type="radio" name="tipo_documento" value={x} checked={tipo === x} onChange={() => elegirTipo(x)} className="sr-only" />
                    <span className="block text-sm font-semibold text-text-primary">{TIPO_INFO[x].corto}</span>
                    <span className="mt-0.5 block text-xs text-text-tertiary">{TIPO_INFO[x].descripcion}</span>
                  </label>
                ))}
              </div>
            )}
            {puntos.length === 1 ? (
              <p className="text-sm text-text-tertiary"><input type="hidden" name="punto_venta_id" value={puntos[0].id} />Se emite desde {puntos[0].label}</p>
            ) : (
              <label className="block max-w-md"><span className="label">Punto de venta</span>
                <select name="punto_venta_id" required className="input">{puntos.map((p) => <option key={p.id} value={p.id}>{p.label}</option>)}</select></label>
            )}
            <Continuar onClick={() => continuar(1)} />
            </div>
          </section>

          {/* 2 · Receptor */}
          <section className={`card space-y-4 ${paso === 2 ? "" : "py-4"}`} aria-labelledby="s-rec" data-paso="2">
            <Paso n={2} id="s-rec" titulo={titulos[tipo]} {...estado(2)} />
            <div id="s-rec-cuerpo" className={paso === 2 ? "space-y-4" : "hidden"}>
            {nota ? (
              <ResumenReceptor r={nota.receptor} />
            ) : (
              <>
                {conClientesGuardados && (
                  <div className="flex flex-wrap items-end gap-3">
                    <SearchPicker<Cliente> className="min-w-64 flex-1" label="Buscar cliente guardado" path="clientes" placeholder="Nombre, NIT o documento…"
                      onPick={elegirCliente} textOf={(c) => c.nombre}
                      render={(c) => <span className="flex justify-between gap-3"><span className="font-medium">{c.nombre}</span><span className="text-xs text-text-tertiary">{c.nit ? `NIT ${c.nit}` : c.numDocumento ?? "Consumidor final"}</span></span>} />
                    {cliente && <button type="button" className="btn-ghost h-11" onClick={() => elegirCliente(null)}>Cambiar cliente</button>}
                  </div>
                )}
                {colapsado && cliente && (
                  <div className="flex flex-wrap items-center justify-between gap-3">
                    <ResumenReceptor r={cliente} />
                    <button type="button" className="text-sm font-medium text-brand-500 hover:underline" onClick={() => setEditarReceptor(true)}>Editar datos</button>
                  </div>
                )}
                {/* Fields stay in the form when collapsed so the payload always carries the receptor. */}
                <div key={`${tipo}-${cliente?.id ?? "nuevo"}`} className={colapsado ? "hidden" : ""}>
                  <ReceptorCampos tipo={tipo} c={cliente} cat={cat} />
                  {conClientesGuardados && <p className="mt-2 text-xs text-text-tertiary">Se guardará en Clientes cuando Hacienda acepte el documento.</p>}
                </div>
              </>
            )}
            {(tipo === "03" || tipo === "05" || tipo === "06") && (
              <label className="flex items-start gap-2 border-t border-card-border pt-4 text-sm text-text-secondary">
                <input type="checkbox" className="mt-0.5" checked={retencionIva} onChange={(e) => setRetencionIva(e.target.checked)} />
                El cliente es gran contribuyente y retiene 1% de IVA
              </label>
            )}
            {tipo === "14" && (
              <label className="flex items-start gap-2 border-t border-card-border pt-4 text-sm text-text-secondary">
                <input type="checkbox" className="mt-0.5" checked={retencionRenta} onChange={(e) => setRetencionRenta(e.target.checked)} />
                Retener 10% de renta (servicios de personas naturales)
              </label>
            )}
            {tipo === "11" && (
              <div className="grid gap-3 border-t border-card-border pt-4 sm:grid-cols-2 lg:grid-cols-4">
                <label className="block"><span className="label">Qué exporta</span>
                  <select className="input" value={tipoItemExpor} onChange={(e) => setTipoItemExpor(+e.target.value)}>
                    <option value={2}>Servicios</option><option value={1}>Bienes</option><option value={3}>Bienes y servicios</option>
                  </select></label>
                {tipoItemExpor !== 2 && (
                  <>
                    <CatalogSelect label="Recinto fiscal" name="exportacion.recintoFiscal" items={cat["CAT-027"].items} placeholder="Seleccione…" required />
                    <CatalogSelect label="Tipo de régimen" name="exportacion.tipoRegimen" items={cat["CAT-033"].items} placeholder="Seleccione…" required />
                    <CatalogSelect label="Régimen" name="exportacion.regimen" items={cat["CAT-028"].items} placeholder="Seleccione…" required />
                  </>
                )}
              </div>
            )}
            <Continuar onClick={() => continuar(2)} />
            </div>
          </section>

          {/* 3 · Detalle */}
          <section className={`card space-y-4 ${paso === 3 ? "" : "py-4"}`} aria-labelledby="s-det" data-paso="3">
            <Paso n={3} id="s-det" titulo="Detalle" {...estado(3)} ayuda={info.preciosConIva ? "Precios con IVA incluido" : tipo === "11" ? "Exportación: IVA 0%" : tipo === "14" ? "Montos de la compra" : "Precios sin IVA; el 13% se calcula aparte"} />
            <div id="s-det-cuerpo" className={paso === 3 ? "space-y-4" : "hidden"}>
            <LineItems items={items} onChange={(x) => { setItems(x); sucio.current = true; setValido(false); }} cat={cat}
              preciosConIva={info.preciosConIva} etiquetaPrecio={info.preciosConIva ? "Precio unit. (con IVA)" : tipo === "03" || tipo === "05" || tipo === "06" ? "Precio unit. (sin IVA)" : "Precio unit."}
              etiquetaMonto={tipo === "14" ? "Compra" : "Subtotal"} nuevaLinea={nuevaLinea}
              guardarComo={tipo === "14" ? undefined : guardarComo} />
            {aviso && <p role="status" className="text-sm text-text-secondary">{aviso}</p>}
            <Continuar onClick={() => continuar(3)} />
            </div>
          </section>

          {/* 4 · Pago */}
          <section className={`card space-y-4 ${paso === 4 ? "" : "py-4"}`} aria-labelledby="s-pago" data-paso="4">
            <Paso n={4} id="s-pago" titulo={tipo === "05" || tipo === "06" ? "Observaciones" : "Pago y observaciones"} {...estado(4)} />
            <div id="s-pago-cuerpo" className={paso === 4 ? "space-y-4" : "hidden"}>
            {tipo !== "05" && tipo !== "06" && (
              <div className="grid gap-3 sm:grid-cols-2">
                <CatalogSelect label="Forma de pago" name="pago.codigo" items={cat["CAT-017"].items} defaultValue={inicial?.pago?.codigo ?? "01"} />
                <Field label="Referencia (opcional)" ayuda="N.º de transferencia, cheque…" name="pago.referencia" defaultValue={inicial?.pago?.referencia ?? ""} maxLength={50} />
              </div>
            )}
            <details open={Boolean(inicial?.observaciones)} className="group">
              <summary className="cursor-pointer text-sm font-medium text-brand-500 hover:underline">Observaciones (opcional, aparecen en el documento)</summary>
              <label className="mt-3 block"><span className="sr-only">Observaciones</span>
                <textarea name="observaciones" className="input min-h-20" maxLength={3000} defaultValue={inicial?.observaciones ?? ""} /></label>
            </details>
            <p className="text-sm text-text-tertiary">Último paso: revise el resumen y pulse «{local ? "Emitir (simulado local)" : "Revisar y emitir"}».</p>
            </div>
          </section>
        </div>

        {/* Summary with the actions: sticky beside the form on wide screens */}
        <aside className="xl:sticky xl:top-4 xl:self-start" aria-label="Resumen">
          <div className="card space-y-4">
            <div>
              <p className="text-xs font-medium uppercase tracking-wide text-text-tertiary">Resumen</p>
              <p className="text-lg font-semibold text-text-primary">{info.nombre}</p>
              <p className="text-sm text-text-secondary">{nombreReceptor || <span className="text-text-tertiary">Sin cliente todavía</span>}</p>
            </div>
            <dl className="space-y-1.5 text-sm">
              <Row k="Líneas" v={String(items.length)} />
              <Row k={tipo === "14" ? "Total compra" : "Total gravado"} v={money(t.gravado)} />
              {tipo !== "11" && tipo !== "14" && <Row k={`IVA 13%${tipo === "01" ? " (incluido)" : ""}`} v={money(t.iva)} />}
              {tipo === "11" && <Row k="IVA exportación (0%)" v={money(0)} />}
              {t.ivaRete > 0 && <Row k="IVA retenido 1%" v={`−${money(t.ivaRete)}`} />}
              {t.reteRenta > 0 && <Row k="Renta retenida 10%" v={`−${money(t.reteRenta)}`} />}
              <div className="flex items-baseline justify-between border-t border-card-border pt-2">
                <dt className="font-semibold text-text-primary">Total a pagar</dt>
                <dd className="font-mono text-xl font-semibold text-text-primary">{money(t.total)}</dd>
              </div>
              {t.total < 0
                ? <p role="alert" className="text-xs font-medium text-red-600 dark:text-red-400">El total es negativo: un descuento es mayor que su línea.</p>
                : <p className="text-xs text-text-tertiary">{totalLetras(t.total)}</p>}
            </dl>

            {contingencia && (
              <p className="rounded-lg border border-orange-300 bg-orange-50 p-3 text-sm text-orange-900 dark:border-orange-500/40 dark:bg-orange-500/10 dark:text-orange-100">
                Este punto de venta está en <Link href="/contingencia" className="font-semibold underline">contingencia</Link>: el documento se firma y se guarda; se enviará a Hacienda al terminarla.
              </p>
            )}
            {valido && !vivos.length && !config && (
              <p role="status" className="rounded-lg border border-green-200 bg-green-50 p-3 text-sm text-green-800 dark:border-green-500/30 dark:bg-green-500/10 dark:text-green-200">
                ✓ Cumple el esquema oficial y las reglas de Hacienda. No se ha enviado nada.
              </p>
            )}
            {vivos.length > 0 && (
              <div role="alert" className="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-500/40 dark:bg-amber-500/10 dark:text-amber-100">
                <p className="font-medium">Revise {vivos.length} {vivos.length === 1 ? "dato" : "datos"}:</p>
                <ul className="mt-1 space-y-1.5">{vivos.map((m) => (
                  <li key={m.id}>
                    {m.el ? <button type="button" className="text-left font-medium underline" onClick={() => ver(m.el, () => ir(m.el))}>{m.etiqueta}</button> : <b>{m.etiqueta}</b>}
                    {" — "}{m.message}
                    <code className="block text-[11px] opacity-60">{m.path}</code>
                  </li>
                ))}</ul>
              </div>
            )}
            {config && <ConfigPendiente mensaje={config.faltantes?.length ? undefined : config.mensaje} faltantes={config.faltantes} ambiente={config.ambiente} />}
            {error && <p role="alert" className="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-700 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-300">{error.message}</p>}

            <div className="grid gap-2">
              <button className="btn h-11" name="action" value="emit" disabled={!!busy}>{botonEmitir}</button>
              <button className="btn-ghost h-11" name="action" value="validate" disabled={!!busy}>{busy === "validate" ? "Validando…" : "Solo validar"}</button>
            </div>
            <p className="text-xs text-text-tertiary">Antes de firmar siempre se valida contra el esquema oficial, las reglas y los catálogos de Hacienda, y se le pide confirmar. <Link href="/empresa" className="underline">Credenciales</Link></p>
          </div>
        </aside>

        {/* Phones and tablets: the total and the main action stay in reach while filling the form. */}
        <div className="sticky bottom-0 z-10 flex items-center justify-between gap-3 rounded-xl border border-card-border bg-card-background p-3 shadow-lg xl:hidden">
          <div className="min-w-0">
            <p className="text-xs text-text-tertiary">Total a pagar{vivos.length ? ` · ${vivos.length} por revisar` : ""}</p>
            <p className="font-mono text-lg font-semibold text-text-primary">{money(t.total)}</p>
          </div>
          <button className="btn h-11 shrink-0" name="action" value="emit" disabled={!!busy}>{busy ? "Procesando…" : contingencia ? "Emitir en contingencia" : local ? "Emitir (simulado)" : "Revisar y emitir"}</button>
        </div>
      </form>

      {/* Inline messages under each flagged field */}
      {vivos.map((m) => m.caja && createPortal(
        <span id={m.id} className="mt-1 block text-xs font-medium text-red-600 dark:text-red-400">{m.message}</span>, m.caja, m.id))}

      {/* Last check before an irreversible send */}
      <dialog ref={dialogRef} onClose={() => setEnvio(null)} aria-labelledby="confirmar-titulo"
        className="m-auto w-[min(32rem,calc(100vw-2rem))] rounded-2xl border border-card-border bg-card-background p-0 text-text-primary shadow-xl backdrop:bg-black/40">
        {envio && (
          <div className="space-y-4 p-6">
            <h2 id="confirmar-titulo" className="text-lg font-semibold">¿Emitir este documento?</h2>
            <dl className="space-y-1.5 text-sm">
              <Row k="Documento" v={info.nombre} texto />
              <Row k="Cliente" v={envio.receptor} texto />
              <Row k="Identificación" v={envio.documento} texto />
              <Row k="Líneas" v={String(items.length)} />
              {envio.puntoVenta && <Row k="Punto de venta" v={envio.puntoVenta} texto />}
              <div className="flex items-baseline justify-between border-t border-card-border pt-2">
                <dt className="font-semibold">Total a pagar</dt><dd className="font-mono text-xl font-semibold">{money(t.total)}</dd>
              </div>
            </dl>
            <p className={`rounded-lg border p-3 text-sm ${amb === "01" ? "border-red-200 bg-red-50 text-red-800 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-200" : amb === "11" ? "border-violet-200 bg-violet-50 text-violet-900 dark:border-violet-500/30 dark:bg-violet-500/10 dark:text-violet-200" : "border-card-border bg-background-gray-primary/40 text-text-secondary"}`}>
              <b>{ambTitulo}.</b> {ambTexto}
            </p>
            {contingencia && (
              <p className="rounded-lg border border-orange-300 bg-orange-50 p-3 text-sm text-orange-900 dark:border-orange-500/40 dark:bg-orange-500/10 dark:text-orange-100">
                <b>Contingencia activa.</b> Se firma y se guarda sin enviarlo ahora: puede entregarlo al cliente. Irá a Hacienda después del evento de contingencia y entonces recibirá su sello.
              </p>
            )}
            <div className="flex flex-wrap justify-end gap-2">
              <button type="button" className="btn-ghost h-11" onClick={() => dialogRef.current?.close()}>Volver a revisar</button>
              <button type="button" className="btn h-11" onClick={confirmar}>Confirmar y emitir</button>
            </div>
          </div>
        )}
      </dialog>
    </>
  );
}

/** Step header (accordion button): open = title + hint; folded = ✓, one-line summary and "Editar"; locked until reached. */
function Paso({ n, id, titulo, ayuda, abierto, alcanzado, completo, resumen, onAbrir }: {
  n: number; id: string; titulo: string; ayuda?: string; abierto: boolean; alcanzado: boolean; completo: boolean; resumen?: string; onAbrir: () => void;
}) {
  const listo = completo && !abierto;
  return (
    <h2 id={id} className="text-base">
      <button type="button" aria-expanded={abierto} aria-controls={`${id}-cuerpo`} disabled={!alcanzado} onClick={onAbrir}
        className="flex w-full flex-wrap items-center gap-x-3 gap-y-1 text-left disabled:cursor-not-allowed disabled:opacity-50">
        <span aria-hidden className={`inline-flex size-6 shrink-0 items-center justify-center rounded-full text-xs font-semibold ${listo ? "bg-green-600 text-white" : alcanzado ? "bg-brand-500 text-white" : "bg-background-gray-primary text-text-tertiary"}`}>
          {listo ? "✓" : n}
        </span>
        <span className="font-semibold text-text-primary">{titulo}</span>
        {abierto && ayuda && <span className="text-xs font-normal text-text-tertiary">{ayuda}</span>}
        {!abierto && alcanzado && resumen && <span className="line-clamp-1 min-w-0 flex-1 text-sm font-normal text-text-secondary">{resumen}</span>}
        {!abierto && alcanzado && <span className="ml-auto text-sm font-medium text-brand-500">Editar</span>}
        {!alcanzado && <span className="text-xs font-normal text-text-tertiary">Complete el paso anterior</span>}
      </button>
    </h2>
  );
}

function Continuar({ onClick }: { onClick: () => void }) {
  return <div className="flex justify-end border-t border-card-border pt-4"><button type="button" className="btn h-11 min-w-36" onClick={onClick}>Continuar</button></div>;
}

/** Amounts in monospace so they line up; `texto` for names and labels. */
function Row({ k, v, texto = false }: { k: string; v: string; texto?: boolean }) {
  return <div className="flex justify-between gap-3"><dt className="text-text-secondary">{k}</dt><dd className={`text-right text-text-primary ${texto ? "font-medium" : "font-mono"}`}>{v}</dd></div>;
}

function ResumenReceptor({ r }: { r: R }) {
  return (
    <div className="min-w-0 flex-1 rounded-xl border border-card-border bg-background-gray-primary/40 p-4">
      <p className="font-medium text-text-primary">{r.nombre}</p>
      <p className="text-xs text-text-tertiary">
        {r.nit ? `NIT ${r.nit} · NRC ${r.nrc ?? "—"}` : r.numDocumento ? `Documento ${r.numDocumento}${r.nrc ? ` · NRC ${r.nrc}` : ""}` : "Consumidor final"}
        {r.correo ? ` · ${r.correo}` : ""}
      </p>
    </div>
  );
}
