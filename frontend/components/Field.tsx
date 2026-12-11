type Props = React.InputHTMLAttributes<HTMLInputElement> & { label: string; name: string; ayuda?: string };

/** Labeled input. `ayuda` shows a hint below it and is also the browser's message when the pattern/length fails. */
export default function Field({ label, name, ayuda, ...rest }: Props) {
  return (
    <label className="block">
      <span className="label">{label}</span>
      <input name={name} className="input" title={ayuda} {...rest} />
      {ayuda && <span className="mt-1 block text-xs text-text-tertiary">{ayuda}</span>}
    </label>
  );
}
