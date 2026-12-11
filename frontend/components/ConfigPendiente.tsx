import Link from "next/link";

/** Amber notice: what is still missing to SEND documents (validation works without it). */
export default function ConfigPendiente({ faltantes, mensaje, ambiente = "00", href = "/empresa" }: {
  faltantes?: string[]; mensaje?: string; ambiente?: string; href?: string;
}) {
  if (!faltantes?.length && !mensaje) return null;
  return (
    <div role="alert" className="rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-500/40 dark:bg-amber-500/10 dark:text-amber-100">
      <p className="font-semibold">
        Configuración pendiente{ambiente === "00" ? " · ambiente de pruebas" : ""}
      </p>
      {mensaje && <p className="mt-1">{mensaje}</p>}
      {!!faltantes?.length && (
        <>
          <p className="mt-1">Puede validar documentos, pero para firmarlos y enviarlos a Hacienda falta:</p>
          <ul className="mt-1 list-disc pl-5">{faltantes.map((f) => <li key={f}>{f}</li>)}</ul>
        </>
      )}
      <Link href={href} className="mt-2 inline-block font-medium underline">Completar en «Mi negocio»</Link>
    </div>
  );
}
