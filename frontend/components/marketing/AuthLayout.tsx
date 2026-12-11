import Image from "next/image";
import { LogoWithText } from "@/utils/icon";

export type Credit = { autor: string; perfil: string; foto: string };

/** Split layout for login/activation: form on the left, self-hosted photo with credit on the right. */
export default function AuthLayout({ children, image, alt, credit, headline }: {
  children: React.ReactNode; image: string; alt: string; credit: Credit; headline: React.ReactNode;
}) {
  return (
    <main className="grid h-full overflow-y-auto bg-card-surface-area lg:grid-cols-2">
      <div className="flex flex-col justify-center px-6 py-10 sm:px-12">
        <div className="mx-auto w-full max-w-sm space-y-8">
          <LogoWithText />
          {children}
        </div>
      </div>
      <div className="relative hidden lg:block">
        <Image src={image} alt={alt} fill priority sizes="50vw" className="object-cover" />
        <div className="absolute inset-0 bg-gradient-to-t from-black/70 via-black/10 to-transparent" />
        <div className="absolute inset-x-0 bottom-0 space-y-3 p-10 text-white">
          <p className="max-w-md text-2xl leading-snug font-semibold">{headline}</p>
          <p className="text-xs text-white/70">
            Foto: <a className="underline" href={credit.perfil} target="_blank" rel="noopener noreferrer">{credit.autor}</a> en{" "}
            <a className="underline" href={credit.foto} target="_blank" rel="noopener noreferrer">Unsplash</a>
          </p>
        </div>
      </div>
    </main>
  );
}
