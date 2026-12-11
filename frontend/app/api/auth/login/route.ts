import { NextResponse } from "next/server";
import { forwardHeaders, isSameOrigin, LARAVEL_API_URL, SESSION_COOKIE, sessionCookieOptions } from "@/lib/session";

export async function POST(req: Request) {
  if (!isSameOrigin(req)) return NextResponse.json({ message: "Origen no permitido" }, { status: 403 });

  const body = await req.json().catch(() => null);
  const email = typeof body?.email === "string" ? body.email.slice(0, 255) : "";
  const password = typeof body?.password === "string" ? body.password.slice(0, 255) : "";
  if (!email || !password) return NextResponse.json({ message: "Credenciales requeridas" }, { status: 422 });

  const res = await fetch(`${LARAVEL_API_URL}/api/login`, {
    method: "POST",
    headers: forwardHeaders(req),
    body: JSON.stringify({ email, password }),
    cache: "no-store",
  });

  if (!res.ok) {
    const status = res.status === 429 ? 429 : 401;
    const message = status === 429 ? "Demasiados intentos. Espere un minuto." : "Credenciales inválidas";
    return NextResponse.json({ message }, { status });
  }

  const { token } = await res.json();
  const out = new NextResponse(null, { status: 204 });
  out.cookies.set(SESSION_COOKIE, token, sessionCookieOptions);
  return out;
}
