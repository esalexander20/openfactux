import { NextResponse } from "next/server";
import { forwardHeaders, isSameOrigin, LARAVEL_API_URL, SESSION_COOKIE, sessionCookieOptions } from "@/lib/session";

/** One-time invitation link: sets the password and starts the session (same cookie as login). */
export async function POST(req: Request) {
  if (!isSameOrigin(req)) return NextResponse.json({ message: "Origen no permitido" }, { status: 403 });

  const body = await req.json().catch(() => null);
  const token = typeof body?.token === "string" && /^[a-f0-9]{64}$/.test(body.token) ? body.token : "";
  const password = typeof body?.password === "string" ? body.password.slice(0, 255) : "";
  if (!token) return NextResponse.json({ message: "El enlace de activación no es válido." }, { status: 422 });

  const res = await fetch(`${LARAVEL_API_URL}/api/activar`, {
    method: "POST", headers: forwardHeaders(req), body: JSON.stringify({ token, password }), cache: "no-store",
  });
  const data = await res.json().catch(() => null);
  if (!res.ok) {
    return NextResponse.json({ message: data?.message ?? "No se pudo activar la cuenta.", errors: data?.errors }, { status: res.status === 429 ? 429 : 422 });
  }

  const out = new NextResponse(null, { status: 204 });
  out.cookies.set(SESSION_COOKIE, data.token, sessionCookieOptions);
  return out;
}
