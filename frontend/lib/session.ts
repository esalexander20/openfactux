import "server-only";

export const LARAVEL_API_URL = (process.env.LARAVEL_API_URL ?? "http://127.0.0.1:8000").replace(/\/$/, "");
const prod = process.env.NODE_ENV === "production";

// "__Host-" prefix (prod) pins the cookie to this exact host, HTTPS and path "/".
export const SESSION_COOKIE = prod ? "__Host-fa_session" : "fa_session";

export const sessionCookieOptions = {
  httpOnly: true,
  secure: prod,
  sameSite: "strict" as const,
  path: "/",
  maxAge: 60 * 60 * 8, // matches SANCTUM_EXPIRATION (480 min)
};

/** Reject cross-site state-changing requests (defence in depth on top of SameSite=Strict). */
export function isSameOrigin(req: Request): boolean {
  const origin = req.headers.get("origin");
  const host = req.headers.get("x-forwarded-host") ?? req.headers.get("host");
  if (!origin || !host) return false;
  try {
    return new URL(origin).host === host;
  } catch {
    return false;
  }
}

/** Headers forwarded to Laravel so its rate limiter sees the real client IP. */
export function forwardHeaders(req: Request, token?: string): HeadersInit {
  const h: Record<string, string> = { Accept: "application/json", "Content-Type": "application/json" };
  const xff = req.headers.get("x-forwarded-for");
  if (xff) h["X-Forwarded-For"] = xff;
  if (token) h.Authorization = `Bearer ${token}`;
  return h;
}
