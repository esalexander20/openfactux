"use client";

import { useRouter } from "next/navigation";
import { useState } from "react";
import { api, ApiError, formToObject } from "@/lib/client";

type Props = {
  path: string;
  method: "POST" | "PUT";
  children: React.ReactNode;
  submitLabel?: string;
  /** Hide the submit button (read-only users). */
  readOnly?: boolean;
  redirectTo?: string;
  /** Fixed fields merged into the payload (must be serializable: passed from server components). */
  extra?: Record<string, unknown>;
  resetOnSuccess?: boolean;
  /** Called after a successful save (e.g. close a dialog). */
  onSaved?: () => void;
};

export default function JsonForm({ path, method, children, submitLabel = "Guardar", readOnly, redirectTo, extra, resetOnSuccess, onSaved }: Props) {
  const router = useRouter();
  const [error, setError] = useState<ApiError | null>(null);
  const [ok, setOk] = useState(false);
  const [busy, setBusy] = useState(false);

  async function onSubmit(e: React.FormEvent<HTMLFormElement>) {
    e.preventDefault();
    const form = e.currentTarget;
    setBusy(true); setError(null); setOk(false);
    try {
      await api(path, method, { ...formToObject(form), ...extra });
      setOk(true);
      if (resetOnSuccess) form.reset();
      onSaved?.();
      if (redirectTo) router.push(redirectTo);
      router.refresh();
    } catch (err) {
      setError(err as ApiError);
    } finally {
      setBusy(false);
    }
  }

  return (
    <form onSubmit={onSubmit} className="space-y-4">
      {children}
      {error && (
        <div role="alert" className="rounded-md border border-red-200 bg-red-50 p-3 text-sm text-red-700">
          <p className="font-medium">{error.message}</p>
          {error.errors && <ul className="mt-1 list-disc pl-5">{Object.values(error.errors).flat().map((m) => <li key={m}>{m}</li>)}</ul>}
        </div>
      )}
      {ok && <p role="status" className="text-sm text-green-700">Guardado correctamente.</p>}
      {!readOnly && <button className="btn" disabled={busy}>{busy ? "Guardando…" : submitLabel}</button>}
    </form>
  );
}
