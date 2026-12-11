import { AuthIcon, HomeIcon, InvoiceIcon, LetterIcon, TableIcon, TaskIcon, UserGroupIcon, Widget4Icon } from "./icon";

type NavItem = { title: string; url?: string; icon: React.ReactNode; items: { title: string; url: string }[] };
type NavSection = { label: string; items: NavItem[] };

/** Navigation adapted to the company classification. */
/** Navigation adapted to classification, role and the optional modules the company turned on (Cobro rápido, Caja, Inventario, Cotizaciones). */
export function navFor(clasificacion?: string | null, rol?: string | null, servicios = false, caja = false, inventario = false, cotizaciones = false): NavSection[] {
  const freelance = clasificacion === "freelance";
  const admin = rol === "admin";
  const emite = rol === "admin" || rol === "emisor";
  return [
    {
      label: "FACTURACIÓN",
      items: [
        { title: "Inicio", url: "/", icon: <HomeIcon />, items: [] },
        ...(emite && servicios ? [{ title: "Cobro rápido", url: "/cobro", icon: <Widget4Icon />, items: [] }] : []),
        ...(emite ? [{ title: "Emitir DTE", url: "/emitir", icon: <InvoiceIcon />, items: [] }] : []),
        ...(cotizaciones ? [{ title: "Cotizaciones", url: "/cotizaciones", icon: <LetterIcon />, items: [] }] : []),
        { title: "Documentos", url: "/dtes", icon: <TableIcon />, items: [] },
        ...(caja ? [{ title: "Caja", url: "/caja", icon: <InvoiceIcon />, items: [] }] : []),
        { title: "Contingencia", url: "/contingencia", icon: <TaskIcon />, items: [] },
      ],
    },
    {
      label: freelance ? "MI TRABAJO" : "CATÁLOGOS",
      items: [
        { title: "Clientes", url: "/clientes", icon: <LetterIcon />, items: [] },
        { title: freelance ? "Servicios" : "Productos y servicios", url: "/items", icon: <TaskIcon />, items: [] },
        ...(inventario ? [{ title: "Inventario", url: "/inventario", icon: <TableIcon />, items: [] }] : []),
      ],
    },
    {
      label: "CONFIGURACIÓN",
      items: [
        ...(freelance
          ? [{ title: "Mi negocio", url: "/empresa", icon: <Widget4Icon />, items: [] }]
          : [
              { title: "Sucursales", url: "/sucursales", icon: <UserGroupIcon />, items: [] },
              { title: "Empresa", url: "/empresa", icon: <Widget4Icon />, items: [] },
            ]),
        ...(admin ? [{ title: "Usuarios", url: "/usuarios", icon: <AuthIcon />, items: [] }, { title: "Bitácora", url: "/bitacora", icon: <TableIcon />, items: [] }] : []),
      ],
    },
  ];
}

/** Used by sidebar/utils.ts (active-group lookup); groups have no children, so any variant works. */
export const NAV_DATA = navFor(null, "admin");
