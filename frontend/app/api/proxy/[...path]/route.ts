import { NextRequest, NextResponse } from "next/server";
import { forwardHeaders, isSameOrigin, LARAVEL_API_URL, SESSION_COOKIE } from "@/lib/session";

// Only these Laravel resources are reachable from the browser.
const ALLOWED = new Set([
  "me", "company", "sucursales", "puntos-venta", "dtes", "clientes", "items", "onboarding", "usuarios", "contingencias", "turnos", "inventario", "exportar", "importar", "cotizaciones",
]);
const SEGMENT = /^[A-Za-z0-9-]{1,64}$/;
const MAX_BODY = 1_000_000;

async function handle(req: NextRequest, { params }: { params: Promise<{ path: string[] }> }) {
  const { path } = await params;
  if (!ALLOWED.has(path[0]) || path.length > 4 || !path.every((s) => SEGMENT.test(s))) {
    return NextResponse.json({ message: "No encontrado" }, { status: 404 });
  }
  if (req.method !== "GET" && !isSameOrigin(req)) {
    return NextResponse.json({ message: "Origen no permitido" }, { status: 403 });
  }

  const token = req.cookies.get(SESSION_COOKIE)?.value;
  if (!token) return NextResponse.json({ message: "No autenticado" }, { status: 401 });

  let body: string | undefined;
  if (req.method !== "GET") {
    if (!req.headers.get("content-type")?.startsWith("application/json")) {
      return NextResponse.json({ message: "Content-Type inválido" }, { status: 415 });
    }
    body = await req.text();
    if (body.length > MAX_BODY) return NextResponse.json({ message: "Solicitud demasiado grande" }, { status: 413 });
  }

  const upstream = await fetch(`${LARAVEL_API_URL}/api/${path.join("/")}${req.nextUrl.search}`, {
    method: req.method,
    headers: forwardHeaders(req, token),
    body,
    cache: "no-store",
  });

  // Product photos (re-encoded JPEG from the backend) pass through as images.
  if (upstream.ok && upstream.headers.get("content-type") === "image/jpeg") {
    return new NextResponse(await upstream.arrayBuffer(), {
      status: 200, headers: { "Content-Type": "image/jpeg", "Cache-Control": "private, max-age=300", "X-Content-Type-Options": "nosniff" },
    });
  }

  // Excel exports download as files.
  if (upstream.ok && upstream.headers.get("content-type")?.startsWith("application/vnd.openxmlformats-officedocument.spreadsheetml.sheet")) {
    return new NextResponse(await upstream.arrayBuffer(), {
      status: 200, headers: {
        "Content-Type": "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
        "Content-Disposition": upstream.headers.get("content-disposition") ?? "attachment", "Cache-Control": "private, no-store",
      },
    });
  }

  // PDFs (representación gráfica) are passed through as binary, everything else is JSON.
  if (upstream.ok && upstream.headers.get("content-type")?.startsWith("application/pdf")) {
    return new NextResponse(await upstream.arrayBuffer(), {
      status: 200,
      headers: {
        "Content-Type": "application/pdf",
        "Content-Disposition": upstream.headers.get("content-disposition") ?? "inline",
        "Cache-Control": "private, no-store",
      },
    });
  }

  const res = new NextResponse(upstream.status === 204 ? null : await upstream.text(), {
    status: upstream.status,
    headers: { "Content-Type": "application/json", "Cache-Control": "no-store" },
  });
  if (upstream.status === 401) res.cookies.delete(SESSION_COOKIE);
  return res;
}

export { handle as GET, handle as POST, handle as PUT, handle as DELETE };
