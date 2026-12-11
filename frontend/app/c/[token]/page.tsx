import FirmaCliente from "@/components/cotizaciones/FirmaCliente";
import { moneyUsd as money } from "@/lib/cotizaciones";
import { LARAVEL_API_URL } from "@/lib/session";
import { headers } from "next/headers";
import { notFound } from "next/navigation";

export const metadata = { title: "Cotización", robots: { index: false, follow: false } };

type Publica = {
  documento: {
    numero: string; version: number; titulo: string; alcance?: string | null; condiciones?: string | null; valida_hasta: string;
    emisor: { nombre: string; nombreComercial?: string | null; nit: string; correo?: string | null; telefono?: string | null };
    cliente: { nombre: string }; items: { descripcion: string; cantidad: number; precioUni: number; montoDescu?: number }[];
    totales: { subtotal: number; iva: number; total: number };
  };
  estado: string; hash: string; firma_simulada: boolean;
  aceptacion: { nombre: string; fecha: string; via: string } | null; rechazo: { fecha: string } | null;
};
const fecha = (iso: string) => new Date(iso).toLocaleString("es-SV", { timeZone: "America/El_Salvador", day: "2-digit", month: "long", year: "numeric", hour: "2-digit", minute: "2-digit" });

/** The client's private link to a quote: no login, no app menus. */
export default async function CotizacionPublica({ params }: { params: Promise<{ token: string }> }) {
  const { token } = await params;
  if (!/^[a-f0-9]{64}$/.test(token)) notFound();
  const xff = (await headers()).get("x-forwarded-for");
  const res = await fetch(`${LARAVEL_API_URL}/api/cotizacion-publica/${token}`, {
    headers: { Accept: "application/json", ...(xff ? { "X-Forwarded-For": xff } : {}) }, cache: "no-store",
  });
  if (!res.ok) {
    return (
      <main className="mx-auto max-w-lg p-6 text-center">
        <h1 className="text-xl font-semibold">Enlace no válido</h1>
        <p className="mt-2 text-sm text-text-secondary">{res.status === 429 ? "Demasiados intentos; espere un minuto." : "Este enlace no existe, fue reemplazado o venció. Pida uno nuevo a quien le envió la cotización."}</p>
      </main>
    );
  }
  const { documento: d, estado, hash, firma_simulada, aceptacion, rechazo } = (await res.json()) as Publica;

  return (
    <main className="mx-auto max-w-3xl space-y-5 p-4 sm:p-8">
      <header className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <p className="text-sm text-text-tertiary">Cotización de</p>
          <h1 className="text-2xl font-semibold text-text-primary">{d.emisor.nombreComercial || d.emisor.nombre}</h1>
          <p className="text-xs text-text-tertiary">{d.emisor.nombre} · NIT {d.emisor.nit}{d.emisor.correo ? ` · ${d.emisor.correo}` : ""}{d.emisor.telefono ? ` · ${d.emisor.telefono}` : ""}</p>
        </div>
        <div className="text-right text-sm">
          <p className="font-mono font-semibold">{d.numero} · v{d.version}</p>
          <p className="text-text-tertiary">Válida hasta {d.valida_hasta}</p>
          <a href={`/api/cotizacion/${token}/pdf`} target="_blank" rel="noopener" className="mt-1 inline-block underline">Descargar PDF</a>
        </div>
      </header>
      {firma_simulada && <p className="rounded-lg bg-amber-50 p-2 text-center text-xs font-semibold text-amber-800">SELLO SIMULADO (modo de prueba): sin validez</p>}

      <section className="space-y-3 rounded-2xl border border-card-border bg-card-background p-4 sm:p-5">
        <p className="text-sm text-text-tertiary">Para: <b className="text-text-primary">{d.cliente.nombre}</b></p>
        <h2 className="text-lg font-semibold">{d.titulo}</h2>
        {d.alcance && <p className="whitespace-pre-wrap text-sm">{d.alcance}</p>}
        <ul className="divide-y divide-card-border">
          {d.items.map((i, k) => (
            <li key={k} className="flex justify-between gap-3 py-2 text-sm">
              <span>{i.descripcion}<span className="block text-xs text-text-tertiary">{i.cantidad} × {money(i.precioUni)}{i.montoDescu ? ` − ${money(i.montoDescu)}` : ""}</span></span>
              <span className="tabular-nums">{money(i.cantidad * i.precioUni - (i.montoDescu ?? 0))}</span>
            </li>
          ))}
        </ul>
        <div className="ml-auto max-w-xs space-y-1 text-sm">
          <p className="flex justify-between"><span>Subtotal</span><span className="tabular-nums">{money(d.totales.subtotal)}</span></p>
          <p className="flex justify-between"><span>IVA</span><span className="tabular-nums">{money(d.totales.iva)}</span></p>
          <p className="flex justify-between border-t border-card-border pt-1 text-base font-semibold"><span>Total</span><span className="tabular-nums">{money(d.totales.total)}</span></p>
        </div>
        {d.condiciones && <p className="whitespace-pre-wrap text-sm text-text-secondary"><b>Condiciones:</b> {d.condiciones}</p>}
        <p className="font-mono text-[10px] break-all text-text-tertiary">Sellado electrónicamente por {d.emisor.nombre} · huella SHA-256 {hash}</p>
      </section>

      {estado === "ENVIADA" ? <FirmaCliente token={token} hash={hash} nombre={d.cliente.nombre} />
        : aceptacion ? <p role="status" className="rounded-2xl bg-green-50 p-4 text-center text-sm text-green-900">Aceptada y firmada por <b>{aceptacion.nombre}</b> el {fecha(aceptacion.fecha)} — gracias.</p>
        : rechazo ? <p role="status" className="rounded-2xl bg-red-50 p-4 text-center text-sm text-red-900">Usted rechazó esta cotización el {fecha(rechazo.fecha)}.</p>
        : <p role="status" className="rounded-2xl bg-background-gray-primary p-4 text-center text-sm">Esta cotización está {estado === "VENCIDA" ? "vencida" : estado.toLowerCase()}: ya no se puede aceptar. Pida una nueva a {d.emisor.nombre}.</p>}
    </main>
  );
}
