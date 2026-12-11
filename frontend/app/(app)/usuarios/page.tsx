import UsuariosView from "@/components/usuarios/UsuariosView";
import { apiGet, Me, Usuario } from "@/lib/api-server";
import { redirect } from "next/navigation";

export const metadata = { title: "Usuarios" };

export default async function UsuariosPage() {
  const me = await apiGet<Me>("me");
  if (me.role !== "admin") redirect("/");
  const usuarios = await apiGet<Usuario[]>("usuarios");
  return <UsuariosView usuarios={usuarios} yo={me.id} />;
}
