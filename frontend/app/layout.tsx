import type { Metadata } from "next";
import { ThemeProvider } from "next-themes";
import { headers } from "next/headers";
import "@fontsource-variable/inter"; // self-hosted: no network fetch at build or runtime
import "./globals.css";

export const metadata: Metadata = {
  title: { template: "%s · openfactux", default: "openfactux · Facturación Electrónica" },
  description: "Gestión de DTE para El Salvador",
  robots: { index: false, follow: false },
};

export default async function RootLayout({ children }: Readonly<{ children: React.ReactNode }>) {
  // Per-request CSP nonce from proxy.ts; next-themes injects an inline script that needs it.
  // (Reading headers() also makes every page dynamic, so Next's own scripts get the nonce.)
  const nonce = (await headers()).get("x-nonce") ?? undefined;

  return (
    <html lang="es" suppressHydrationWarning className="h-full overflow-hidden antialiased">
      <body className="h-full overflow-hidden bg-background-gray-secondary_alt_2">
        <ThemeProvider attribute={["class", "data-theme"]} defaultTheme="light" enableSystem nonce={nonce}>
          {children}
        </ThemeProvider>
      </body>
    </html>
  );
}
