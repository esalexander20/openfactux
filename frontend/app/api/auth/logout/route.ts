import { NextRequest, NextResponse } from "next/server";
import { forwardHeaders, isSameOrigin, LARAVEL_API_URL, SESSION_COOKIE } from "@/lib/session";

export async function POST(req: NextRequest) {
  if (!isSameOrigin(req)) return NextResponse.json({ message: "Origen no permitido" }, { status: 403 });

  const token = req.cookies.get(SESSION_COOKIE)?.value;
  if (token) {
    // Revoke server-side; ignore network errors, the cookie is cleared anyway.
    await fetch(`${LARAVEL_API_URL}/api/logout`, { method: "POST", headers: forwardHeaders(req, token), cache: "no-store" }).catch(() => {});
  }

  const out = new NextResponse(null, { status: 204 });
  out.cookies.delete(SESSION_COOKIE);
  return out;
}
