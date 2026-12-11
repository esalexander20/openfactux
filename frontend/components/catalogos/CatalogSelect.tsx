import type { CatItem } from "@/lib/catalogos";

type Props = Omit<React.SelectHTMLAttributes<HTMLSelectElement>, "children"> & {
  label: string; name: string; items: CatItem[]; placeholder?: string; showCode?: boolean;
};

/** Native select for small Hacienda catalogs (submits the code). */
export default function CatalogSelect({ label, items, placeholder, showCode = true, ...rest }: Props) {
  return (
    <label className="block">
      <span className="label">{label}</span>
      <select className="input" {...rest}>
        {placeholder !== undefined && <option value="">{placeholder}</option>}
        {items.map((i) => <option key={i.codigo} value={i.codigo}>{showCode ? `${i.codigo} · ` : ""}{i.valor}</option>)}
      </select>
    </label>
  );
}
