"use client";

import { MoonIcon, SunIcon } from "@/components/common/header/icons";
import { Button } from "@/components/tailgrids/core/button";
import { useTheme } from "next-themes";

export default function ThemeToggle() {
  const { resolvedTheme, setTheme } = useTheme();

  // Icon chosen by CSS (dark: variant), so no "mounted" state is needed to avoid hydration mismatch.
  return (
    <Button
      iconOnly
      appearance="outline"
      aria-label="Cambiar tema claro/oscuro"
      onClick={() => setTheme(resolvedTheme === "dark" ? "light" : "dark")}
      className="size-10 rounded-lg border border-card-border bg-card-background text-icon-primary shadow-xs outline-none focus-visible:border-input-primary-focus-border focus-visible:ring-4 focus-visible:ring-input-primary-focus-border/20 [&>svg]:size-auto"
    >
      <span className="hidden dark:inline"><SunIcon /></span>
      <span className="dark:hidden"><MoonIcon /></span>
    </Button>
  );
}
