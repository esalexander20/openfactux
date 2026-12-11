"use client";

import { api, ApiError } from "@/lib/client";
import { useRouter } from "next/navigation";
import { useRef, useState } from "react";

type Resumen = {
  total: number; crear: number; actualizar: number; existencias: number; guardado: boolean;
  errores: { fila: number; campo: string; mensaje: string }[]; total_errores: number; columnas_ignoradas: string[];
};
const MAX_BYTES = 700_000; // base64 of the file must fit the 1 MB proxy limit

const leer = (f: File) => new Promise<string>((ok, mal) => {
  const r = new FileReader();
  r.onload = () => ok(String(r.result));
  r.onerror = () => mal(new Error("No se pudo leer el archivo."));
  r.readAsDataURL(f);
});

/** "Exportar Excel" + "Importar Excel" (review first, then confirm; nothing is saved if any row has an error). */
export default function ExcelAcciones({ tipo, importa }: { tipo: "clientes" | "productos"; importa: boolean }) {
  const router = useRouter();
  const dlg = useRef<HTMLDialogElement>(null);
  const [archivo, setArchivo] = useState<{ nombre: string; datos: string } | null>(null);
  const [res, setRes] = useState<Resumen | null>(null);
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  const nombre = tipo === "clientes" ? "clientes" : "productos y servicios";

  function abrir() {
    setArchivo(null); setRes(null); setError("");
    dlg.current?.showModal();
  }

  async function enviar(datos: string, confirmar: boolean) {
    setBusy(true); setError("");
    try {
      const r = await api<Resumen>(`importar/${tipo}`, "POST", { archivo: datos, confirmar });
      setRes(r);
      if (r.guardado) router.refresh();
    } catch (e) {
      const a = e as ApiError;
      if (a.data && "errores" in a.data) setRes(a.data as unknown as Resumen);
      setError(a.message);
    } finally {
      setBusy(false);
    }
  }

  async function elegir(e: React.ChangeEvent<HTMLInputElement>) {
    const f = e.target.files?.[0];
    e.target.value = "";
    setRes(null); setError("");
    if (!f) return;
    if (!/\.xlsx$/i.test(f.name)) return setError("Use un archivo de Excel .xlsx (en Excel: Archivo → Guardar como → Libro de Excel).");
    if (f.size > MAX_BYTES) return setError("El archivo es muy grande (máx. 700 KB): divídalo en partes.");
    const datos = await leer(f);
    setArchivo({ nombre: f.name, datos });
    await enviar(datos, false);
  }

  return (
    <>
      <a href={`/api/proxy/exportar/${tipo}`} className="btn-ghost h-10" download>Exportar Excel</a>
      {importa && <button type="button" className="btn-ghost h-10" onClick={abrir}>Importar Excel</button>}

      <dialog ref={dlg} aria-labelledby={`imp-${tipo}`} className="m-auto w-[calc(100%-2rem)] max-w-2xl rounded-2xl bg-card-background p-0 text-text-primary backdrop:bg-black/50">
        <div className="max-h-[85vh] space-y-4 overflow-y-auto p-5">
          <div className="flex items-start justify-between gap-3">
            <h2 id={`imp-${tipo}`} className="text-lg font-semibold">Importar {nombre} desde Excel</h2>
            <button type="button" className="btn-ghost h-9" onClick={() => dlg.current?.close()}>Cerrar</button>
          </div>
          <ol className="list-decimal space-y-1 pl-5 text-sm text-text-secondary">
            <li>Descargue la <a href={`/api/proxy/exportar/${tipo}?plantilla=1`} className="text-brand-600 underline dark:text-brand-300" download>plantilla</a>{" "}
              (o use «Exportar Excel» para editar lo que ya tiene) y llénela; no cambie los encabezados.</li>
            <li>Elija el archivo: primero se <b>revisa</b> sin guardar nada.</li>
            <li>Si no hay errores, confirme. Si un {tipo === "clientes" ? "cliente" : "producto"} ya existe ({tipo === "clientes" ? "mismo NIT o documento" : "mismo código o descripción"}), se actualiza.</li>
          </ol>
          {tipo === "productos" && <p className="text-xs text-text-tertiary">Con el inventario activo, las columnas «Existencia M001» (código de la sucursal) cargan la existencia inicial; los productos deben tener «Controlar existencias: sí».</p>}

          <label className="btn h-10 cursor-pointer">
            {busy ? "Revisando…" : archivo ? "Elegir otro archivo" : "Elegir archivo .xlsx"}
            <input type="file" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" className="sr-only" onChange={elegir} disabled={busy} />
          </label>
          {archivo && <p className="text-sm text-text-tertiary">{archivo.nombre}</p>}
          {error && <p role="alert" className="text-sm text-red-600 dark:text-red-400">{error}</p>}

          {res && (
            <div className="space-y-3" role="status">
              {res.guardado ? (
                <p className="rounded-lg bg-green-50 p-3 text-sm text-green-800 dark:bg-green-500/10 dark:text-green-300">
                  Listo: {res.crear} nuevos y {res.actualizar} actualizados{res.existencias ? `, ${res.existencias} existencias cargadas` : ""}.
                </p>
              ) : (
                <p className="text-sm">{res.total} filas: <b>{res.crear}</b> nuevos, <b>{res.actualizar}</b> se actualizarán{res.existencias ? `, ${res.existencias} existencias` : ""}.</p>
              )}
              {res.columnas_ignoradas.length > 0 && <p className="text-xs text-amber-700 dark:text-amber-300">Columnas que no se usan: {res.columnas_ignoradas.join(", ")}.</p>}
              {res.total_errores > 0 && (
                <div className="space-y-1">
                  <p className="text-sm font-medium text-red-600 dark:text-red-400">{res.total_errores} error(es): corrija el archivo y vuelva a elegirlo. No se guardó nada.</p>
                  <div className="max-h-60 overflow-auto rounded-lg border border-card-border">
                    <table className="w-full text-sm">
                      <thead><tr className="text-left text-xs text-text-tertiary"><th className="p-2">Fila</th><th className="p-2">Columna</th><th className="p-2">Problema</th></tr></thead>
                      <tbody>{res.errores.map((e, i) => <tr key={i} className="border-t border-card-border"><td className="p-2 tabular-nums">{e.fila}</td><td className="p-2 font-mono text-xs">{e.campo}</td><td className="p-2">{e.mensaje}</td></tr>)}</tbody>
                    </table>
                  </div>
                </div>
              )}
              {!res.guardado && res.total_errores === 0 && archivo && (
                <button type="button" className="btn h-11" disabled={busy} onClick={() => enviar(archivo.datos, true)}>
                  {busy ? "Importando…" : `Importar ${res.total} ${nombre}`}
                </button>
              )}
            </div>
          )}
        </div>
      </dialog>
    </>
  );
}
