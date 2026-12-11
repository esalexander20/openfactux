import { NextRequest, NextResponse } from "next/server";

const COOKIE = process.env.NODE_ENV === "production" ? "__Host-fa_session" : "fa_session";

export function proxy(req: NextRequest) {
  const { pathname } = req.nextUrl;
  const authed = req.cookies.has(COOKIE);
  // /c/{token}: a client's private link to a quote (no account; the token is the credential).
  const isPublic = pathname === "/login" || pathname === "/activar" || pathname.startsWith("/api/auth/") || pathname.startsWith("/c/");

  if (!authed && !isPublic && !pathname.startsWith("/api/")) {
    return NextResponse.redirect(new URL("/login", req.url));
  }

  // The document PDF is shown inside our own page (viewer): it may be framed by same-origin pages only.
  if (/^\/api\/proxy\/dtes\/[A-Za-z0-9-]{1,64}\/pdf$/.test(pathname)) {
    const res = NextResponse.next();
    res.headers.set("Content-Security-Policy", "frame-ancestors 'self'");
    return res;
  }

  // Per-request nonce so the CSP needs no 'unsafe-inline' for scripts.
  const nonce = btoa(crypto.randomUUID());
  const dev = process.env.NODE_ENV !== "production";
  // Only upgrade when served over HTTPS: on plain http://localhost (Docker/Podman install) the browser
  // would rewrite /_next/static CSS/JS to https:// and the page renders unstyled.
  const https = req.nextUrl.protocol === "https:" || req.headers.get("x-forwarded-proto") === "https";
  const csp = [
    "default-src 'self'",
    `script-src 'self' 'nonce-${nonce}' 'strict-dynamic'${dev ? " 'unsafe-eval'" : ""}`,
    "style-src 'self' 'unsafe-inline'",
    "img-src 'self' data:",
    "font-src 'self'",
    `connect-src 'self'${dev ? " ws:" : ""}`,
    "object-src 'none'",
    "base-uri 'none'",
    "form-action 'self'",
    "frame-ancestors 'none'",
    ...(https ? ["upgrade-insecure-requests"] : []),
  ].join("; ");

  const headers = new Headers(req.headers);
  headers.set("x-nonce", nonce);
  headers.set("Content-Security-Policy", csp);
  const res = NextResponse.next({ request: { headers } });
  res.headers.set("Content-Security-Policy", csp);
  // HSTS only over HTTPS (set in next.config it also went out on http://localhost and Safari pinned localhost to https).
  if (https) res.headers.set("Strict-Transport-Security", "max-age=63072000; includeSubDomains; preload");
  return res;
}

export const config = {
  matcher: [{ source: "/((?!_next/static|_next/image|favicon.ico|images/).*)" }],
};
