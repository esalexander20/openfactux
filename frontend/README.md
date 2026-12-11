# openfactux · Frontend

Next.js (App Router) UI for the Laravel DTE API in `../backend`.

## Security model (BFF)
The browser only talks to this Next.js server. Next.js keeps the Sanctum token in an
`httpOnly`, `Secure`, `SameSite=Strict` cookie and forwards allow-listed calls to Laravel
(`app/api/proxy/[...path]`). Hacienda credentials live encrypted in Laravel and never reach the browser.
Strict CSP with per-request nonces is set in `middleware.ts`; other headers in `next.config.ts`.

## UI kit
Layout (sidebar, header, theme toggle) and the components in `components/tailgrids/` come from the free
**NextAdmin** dashboard (github.com/NextAdminHQ/nextjs-admin-dashboard, commit `ccc38d0`, Tailgrids UI on
react-aria-components). Files in `components/tailgrids/` are kept identical to upstream so updates diff cleanly.
**License:** the upstream repo has no LICENSE file (README says "free, open-source"); confirm the terms with
NextAdmin before distributing this product. Invoice/kanban pages are NextAdmin **Pro** and are not included.

## Catálogos de Hacienda
Codes in every form (departamento → municipio/distrito, actividad económica, unidad de medida, forma de pago…)
come from `GET /api/catalogos`, generated from Hacienda's workbook:
`php artisan openfactux:import-catalogos "../docs/catalogos/Catálogos - Facturación Electrónica.xlsx"`.

## Run locally
```bash
# backend
cd ../backend
php artisan openfactux:create-admin admin@empresa.com   # first company + admin
php artisan serve                                     # http://127.0.0.1:8000

# frontend
cd ../frontend
cp .env.example .env.local     # LARAVEL_API_URL=http://127.0.0.1:8000
npm install && npm run dev     # http://localhost:3000
```
Then log in, fill **Empresa** (NIT, NRC, Hacienda credentials), create a **Sucursal** and a
**Punto de venta**, and emit from **Emitir DTE**.

## Production checklist
- Serve over HTTPS only (the session cookie uses the `__Host-` prefix).
- Backend: `APP_DEBUG=false`, `APP_ENV=production`, `FRONTEND_URL`, `TRUSTED_PROXIES` = this server's IP.
- Laravel should not be publicly reachable; only this server needs to reach it.

## Checks
`npm run lint`, `npx tsc --noEmit`, `npx tsx lib/dte.check.ts` (money / total-in-words math).

## Créditos de imágenes
Fotos de [Unsplash](https://unsplash.com) (Unsplash License, uso comercial gratuito), descargadas y servidas
desde `public/images/` (la CSP solo permite imágenes propias):
- `escritorio.jpg` — [Monica Sauro](https://unsplash.com/@monicasauro) · https://unsplash.com/photos/iXepMv9x_mg
- `freelancer.jpg` — [Beatriz Barreto](https://unsplash.com/@biasallee) · https://unsplash.com/photos/AHAGtMgc8Ug
- `pequena-empresa.jpg` — [Vitaly Gariev](https://unsplash.com/@silverkblack) · https://unsplash.com/photos/QGg-vsPYbu8
- `vacio.jpg` — [Jazmin Quaynor](https://unsplash.com/@jazminantoinette) · https://unsplash.com/photos/61HvcGvTzZ0

## Alta de clientes (invitación)
`php artisan openfactux:invite correo@cliente.com --nombre="Nombre"` imprime un enlace de un solo uso (72 h) a
`/activar`. El usuario define su contraseña y completa el asistente `/bienvenida` (freelance o pequeña empresa).
