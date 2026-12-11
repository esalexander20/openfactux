export type ApiError = { message: string; errors?: Record<string, string[]>; data?: Record<string, unknown> };

/** Browser → Next.js BFF proxy. The browser never talks to Laravel directly. */
export async function api<T = unknown>(path: string, method: "POST" | "PUT" | "DELETE", body?: unknown): Promise<T> {
  const res = await fetch(`/api/proxy/${path}`, {
    method,
    headers: { "Content-Type": "application/json", Accept: "application/json" },
    body: body === undefined ? undefined : JSON.stringify(body),
  });
  if (res.status === 401) {
    // eslint-disable-next-line @next/next/no-location-assign-relative-destination -- full reload resets server-rendered session state
    window.location.assign("/login");
    throw { message: "Sesión expirada" } satisfies ApiError;
  }
  const data = res.status === 204 ? null : await res.json().catch(() => null);
  if (!res.ok) throw { message: data?.message ?? `Error ${res.status}`, errors: data?.errors, data: data ?? undefined } satisfies ApiError;
  return data as T;
}

/** FormData → nested object, using dotted names ("direccion.municipio"). Empty strings become null. */
export function formToObject(form: HTMLFormElement): Record<string, unknown> {
  const out: Record<string, unknown> = {};
  for (const el of Array.from(form.elements) as HTMLInputElement[]) {
    if (!el.name || el.disabled) continue;
    if (el.type === "radio" && !el.checked) continue; // only the selected option of a radio group
    const value = el.type === "checkbox" ? el.checked : el.value.trim() === "" ? null : el.value.trim();
    const keys = el.name.split(".");
    let node = out as Record<string, unknown>;
    keys.slice(0, -1).forEach((k) => (node = (node[k] ??= {}) as Record<string, unknown>));
    node[keys[keys.length - 1]] = value;
  }
  return out;
}

/** GET through the BFF (used by search comboboxes). */
export async function apiGetClient<T>(path: string, signal?: AbortSignal): Promise<T> {
  const res = await fetch(`/api/proxy/${path}`, { headers: { Accept: "application/json" }, signal });
  if (!res.ok) throw new Error(`Error ${res.status}`);
  return res.json();
}
