import { EMPRESA_CATS } from "@/components/EmpresaFields";
import Wizard from "@/components/onboarding/Wizard";
import { SUCURSAL_CATS } from "@/components/SucursalFields";
import { apiGet, Company, Me } from "@/lib/api-server";
import { getCatalogos } from "@/lib/catalogos";
import { redirect } from "next/navigation";

export const metadata = { title: "Configuración inicial" };

export default async function BienvenidaPage() {
  const [me, company] = await Promise.all([apiGet<Me>("me"), apiGet<Company & { clasificacion?: string }>("company")]);
  if (me.company?.onboarding === "completed") redirect("/");
  if (me.role !== "admin") {
    return <p className="p-10 text-center text-text-secondary">Un administrador de su empresa debe completar la configuración inicial.</p>;
  }
  const cat = await getCatalogos(...new Set([...EMPRESA_CATS, ...SUCURSAL_CATS]));

  return (
    <main className="h-full overflow-y-auto bg-background-gray-secondary_alt_2">
      <Wizard company={company} clasificacion={(me.company?.clasificacion as "freelance" | "pequena" | null) ?? null} cat={cat} />
    </main>
  );
}
