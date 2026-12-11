"use client";

import type { CatItem } from "@/lib/catalogos";
import { useRef } from "react";
import { ComboBox, Input, Label, ListBox, ListBoxItem, Popover, type Key } from "react-aria-components";

type Props = {
  label: string; name: string; items: CatItem[]; defaultValue?: string | null; isRequired?: boolean; placeholder?: string;
  /** Name of a sibling form field that receives the selected item's text (e.g. descActividad). */
  fillDescInto?: string;
};

/**
 * Searchable combobox for large catalogs (CAT-019 actividades, CAT-020 países).
 * Filters by code or text; the form receives the selected **code** (formValue="key").
 */
export default function CatalogCombobox({ label, name, items, defaultValue, isRequired, placeholder = "Buscar por código o nombre…", fillDescInto }: Props) {
  const inputRef = useRef<HTMLInputElement>(null);
  const onSelectionChange = (key: Key | null) => {
    if (!fillDescInto) return;
    const desc = inputRef.current?.form?.elements.namedItem(fillDescInto);
    const item = items.find((i) => i.codigo === key);
    if (desc instanceof HTMLInputElement && item) desc.value = item.valor.slice(0, 150);
  };

  return (
    <ComboBox
      name={name}
      formValue="key"
      isRequired={isRequired}
      defaultSelectedKey={defaultValue ?? undefined}
      defaultItems={items.map((i) => ({ id: i.codigo, ...i }))}
      defaultFilter={(text, input) => text.toLowerCase().includes(input.toLowerCase())}
      menuTrigger="focus"
      onSelectionChange={onSelectionChange}
      className="block"
      data-campo={name} // lets validation messages find this field
    >
      <Label className="label">{label}</Label>
      <Input ref={inputRef} className="input" placeholder={placeholder} />
      <Popover className="w-(--trigger-width) overflow-auto rounded-lg border border-card-border bg-card-background shadow-lg max-h-72">
        <ListBox className="p-1 outline-none" renderEmptyState={() => <p className="p-3 text-sm text-text-tertiary">Sin resultados</p>}>
          {(i: CatItem & { id: string }) => (
            <ListBoxItem
              id={i.id}
              textValue={`${i.codigo} ${i.valor}`}
              className="cursor-pointer rounded-md px-3 py-2 text-sm text-text-primary outline-none data-focused:bg-background-gray-primary data-selected:font-medium"
            >
              <span className="font-mono text-xs text-text-tertiary">{i.codigo}</span> · {i.valor}
            </ListBoxItem>
          )}
        </ListBox>
      </Popover>
    </ComboBox>
  );
}
