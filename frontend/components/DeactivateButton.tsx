"use client";

import { useRouter } from "next/navigation";
import { api } from "@/lib/client";

export default function DeactivateButton({ path, label = "Desactivar" }: { path: string; label?: string }) {
  const router = useRouter();
  async function run() {
    if (!confirm("¿Desactivar? No podrá emitir documentos desde aquí.")) return;
    await api(path, "DELETE").catch((e) => alert(e.message));
    router.refresh();
  }
  return <button onClick={run} className="btn-ghost text-red-700">{label}</button>;
}
