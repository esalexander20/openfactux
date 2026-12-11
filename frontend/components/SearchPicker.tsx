"use client";

import { apiGetClient } from "@/lib/client";
import { useEffect, useState } from "react";
import { ComboBox, Input, Label, ListBox, ListBoxItem, Popover } from "react-aria-components";

/**
 * Async search over a company directory (clientes, items) through the BFF.
 * Not a form field: it only reports the picked record via onPick.
 */
export default function SearchPicker<T extends { id: string }>({ label, path, placeholder, onPick, render, textOf, className, hideLabel }: {
  label: string; hideLabel?: boolean; path: string; placeholder: string;
  onPick: (r: T) => void; render: (r: T) => React.ReactNode; textOf: (r: T) => string; className?: string;
}) {
  const [q, setQ] = useState("");
  const [rows, setRows] = useState<T[]>([]);

  useEffect(() => {
    const ctrl = new AbortController();
    const t = setTimeout(() => {
      apiGetClient<T[]>(`${path}?q=${encodeURIComponent(q.slice(0, 50))}`, ctrl.signal).then(setRows).catch(() => {});
    }, 200); // debounce typing
    return () => { clearTimeout(t); ctrl.abort(); };
  }, [q, path]);

  return (
    <ComboBox
      className={className}
      items={rows}
      inputValue={q}
      onInputChange={setQ}
      menuTrigger="focus"
      onSelectionChange={(key) => {
        const r = rows.find((x) => x.id === key);
        if (r) { onPick(r); setQ(""); }
      }}
    >
      <Label className={hideLabel ? "sr-only" : "label"}>{label}</Label>
      <Input className="input" placeholder={placeholder} />
      <Popover className="max-h-72 w-(--trigger-width) overflow-auto rounded-lg border border-card-border bg-card-background shadow-lg">
        <ListBox className="p-1 outline-none" renderEmptyState={() => <p className="p-3 text-sm text-text-tertiary">Sin resultados</p>}>
          {(r: T) => (
            <ListBoxItem id={r.id} textValue={textOf(r)}
              className="cursor-pointer rounded-md px-3 py-2 text-sm text-text-primary outline-none data-focused:bg-background-gray-primary">
              {render(r)}
            </ListBoxItem>
          )}
        </ListBox>
      </Popover>
    </ComboBox>
  );
}
