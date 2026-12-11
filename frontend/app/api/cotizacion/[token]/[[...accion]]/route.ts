import { NextRequest, NextResponse } from "next/server";
import { forwardHeaders, isSameOrigin, LARAVEL_API_URL } from "@/lib/session";

/**
 * Public BFF for a quote's private link (no session): GET the PDF; POST aceptar / rechazar.
 * The browser still never talks to Laravel; the client's IP and browser go along as evidence of the signature.
 */
async function handle(req: NextRequest, { params }: { params: Promise<{ token: string; accion?: string[] }> }) {
  const { token, accion = [] } = await params;
  const paso = accion.join("/");
  const permitido = req.method === "GET" ? paso === "pdf" : ["aceptar", "rechazar"].includes(paso);
  if (!/^[a-f0-9]{64}$/.test(token) || !permitido) return NextResponse.json({ message: "No encontrado" }, { status: 404 });

  let body: string | undefined;
  if (req.method === "POST") {
    if (!isSameOrigin(req)) return NextResponse.json({ message: "Origen no permitido" }, { status: 403 });
    body = await req.text();
    if (body.length > 10_000) return NextResponse.json({ message: "Solicitud demasiado grande" }, { status: 413 });
  }
  const headers = new Headers(forwardHeaders(req));
  const ua = req.headers.get("user-agent");
  if (ua) headers.set("User-Agent", ua.slice(0, 300));

  const up = await fetch(`${LARAVEL_API_URL}/api/cotizacion-publica/${token}/${paso}`, { method: req.method, headers, body, cache: "no-store" });
  if (up.ok && up.headers.get("content-type")?.startsWith("application/pdf")) {
    return new NextResponse(await up.arrayBuffer(), { status: 200, headers: {
      "Content-Type": "application/pdf", "Content-Disposition": up.headers.get("content-disposition") ?? "inline", "Cache-Control": "private, no-store",
    } });
  }
  return new NextResponse(await up.text(), { status: up.status, headers: { "Content-Type": "application/json", "Cache-Control": "no-store" } });
}

export { handle as GET, handle as POST };
