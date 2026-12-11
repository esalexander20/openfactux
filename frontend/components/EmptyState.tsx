import { FOTOS } from "@/lib/fotos";
import Image from "next/image";

export default function EmptyState({ titulo, texto, children }: { titulo: string; texto: string; children?: React.ReactNode }) {
  return (
    <div className="flex flex-col items-center gap-4 py-10 text-center">
      <div className="relative h-36 w-56 overflow-hidden rounded-2xl">
        <Image src={FOTOS.vacio.src} alt="" fill sizes="224px" className="object-cover" />
      </div>
      <div>
        <p className="text-lg font-semibold text-text-primary">{titulo}</p>
        <p className="mx-auto max-w-md text-sm text-text-tertiary">{texto}</p>
      </div>
      {children}
    </div>
  );
}
