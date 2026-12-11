# openfactux

**Electronic invoicing (DTE) for freelancers and small businesses in El Salvador.**

> **¿No es técnico? Siga la guía paso a paso en español: [INSTALAR.md](INSTALAR.md)** (instalar y probar en unos
> 20 minutos, sin enviar nada a Hacienda).

openfactux lets a *profesional independiente* or a *pequeña empresa* issue the electronic tax documents (DTE)
required by the **Ministerio de Hacienda**: it builds each document, validates it against Hacienda's official
schemas, rules and catalogs, signs it with the company's certificate and sends it to Hacienda, then keeps the
sealed document and its PDF.

## Why it is useful

- **No tax knowledge needed to fill a document.** One form for every type; the app picks the right totals, IVA and
  withholdings, and explains any problem in plain Spanish *before* anything is sent.
- **Mistakes cost nothing.** Validation runs against Hacienda's rules first; a número de control is only reserved
  when the document is ready, and released again if signing fails.
- **Built for small teams.** Saved clients and services, "Emitir de nuevo" to repeat a past invoice, roles for
  owner / cashier / accountant, several sucursales and cajas.
- **Runs on a modest computer.** The whole system uses about 600 MB of RAM in containers (tested on an 8 GB Mac).

### What it does

| | |
|---|---|
| Documents | Factura (01), Crédito fiscal (03), Nota de crédito (05), Nota de débito (06), Exportación (11), Sujeto excluido (14) |
| Lifecycle | validate → sign → send → sello; PDF with QR; invalidation before Hacienda |
| Business | invite-only accounts, onboarding wizard, clients, products/services, sucursales and puntos de venta |
| Users | `admin` (everything), `emisor` (issues documents), `lectura` (read only) |
| Safety | only Hacienda's **test environment (ambiente 00)** is enabled; production stays locked |

## Install (one command)

Requirements: [Podman](https://podman.io) (or Docker), 8 GB RAM, ~5 GB disk, internet to reach Hacienda.

```sh
# macOS
brew install podman docker-compose
# Ubuntu 24.04+ (and Windows 10/11 inside WSL2 Ubuntu-24.04)
sudo apt install -y podman docker-compose-v2
# Debian 13+ (Compose v2 is packaged as docker-compose there)
sudo apt install -y podman docker-compose
# Fedora 40+
sudo dnf install -y podman docker-compose
```

Windows: `wsl --install -d Ubuntu-24.04`, then run everything inside Ubuntu from a copy of the project in the Linux
home (`~/openfactux`, not `/mnt/c`). Linux/Windows need an x86_64 CPU (Hacienda's signer image is amd64 only).
Step-by-step for each system: [INSTALAR.md](INSTALAR.md).

On an **Apple Silicon Mac** (M1–M4), do this once *before* the first install so Hacienda's signer runs fast
(otherwise it works, but slowly):

```sh
mkdir -p ~/.config/containers
printf '[machine]\nprovider = "applehv"\nrosetta = true\n' >> ~/.config/containers/containers.conf
```

Then, from the project folder:

```sh
sh openfactux.sh
```

The first run takes 5–15 minutes. On macOS it creates a small Podman virtual machine (2 GB); on Linux/WSL it enables the user's `podman.socket`. It generates the `.env` file with
a secret key, builds and starts everything, then **asks for your email and business name, creates your account and
opens the activation page** in the browser:

```
Listo: http://localhost:3000

Vamos a crear su cuenta.
Su correo: ...
```

> **Back up the `.env` file now** and keep it somewhere safe. Hacienda passwords are stored encrypted with the key
> inside it; without it they cannot be recovered.

## First steps

1. **Activate your account** on the page that opened: choose a password (12+ characters, letters and numbers).
   More companies later: `sh openfactux.sh invitar correo@empresa.com "Nombre"` (one-time link, 72 hours).
2. **Complete the welcome wizard**: freelance or small business, NIT/NRC and address, Hacienda credentials (can be
   left blank for now), first establishment.
3. **Try it without Hacienda**: *Mi negocio / Empresa → Ambiente → Local · simulado, sin Hacienda → Guardar*, then
   *Emitir* → **Solo validar** → **Firmar y enviar (simulado local)**. You get a PROCESADO document with a `SIMULADO`
   seal and its PDF; nothing leaves your computer.
4. **For real documents** (Hacienda's ambiente 00 test service): enter the Hacienda credentials, upload the signing
   certificate (*Certificado de firma*, the `.crt` from Hacienda's portal) and switch Ambiente to **00 · Pruebas**.

> **Accounts only exist inside this installation.** Invitations or demo users created with `php artisan` on the host
> (local development database) do not exist here, and the app answers "El enlace de activación no es válido o
> expiró". Always use `sh openfactux.sh invitar …`.

## Everyday commands

| Command | What it does |
|---|---|
| `sh openfactux.sh` | start (or install the first time) |
| `sh openfactux.sh detener` | stop everything and free the memory |
| `sh openfactux.sh estado` | show the services and the RAM each one uses |
| `sh openfactux.sh logs` | follow the logs (Ctrl+C to exit) |
| `sh openfactux.sh invitar EMAIL "Nombre"` | invite a new company |
| `sh openfactux.sh respaldar` | back up data and certificates into `respaldos/` |
| `sh openfactux.sh actualizar` | download the latest version and restart |

On macOS the Podman machine does not start with the computer; `sh openfactux.sh` starts it when needed.

The old `facturapp:*` Artisan commands remain as aliases of `openfactux:*`.

### Backups

`sh openfactux.sh respaldar` writes `respaldos/<fecha>-datos.gz` (database) and `respaldos/<fecha>-certificados.tar`.
Copy them, **and the `.env` file**, to another disk or cloud storage. To restore the database:

```sh
podman compose exec -T mongo mongorestore --archive --gzip --drop < respaldos/<fecha>-datos.gz
```

## Troubleshooting

| Problem | Solution |
|---|---|
| The page shows plain text without colors in **Safari** | Safari → Settings → Privacy → Manage Website Data → remove `localhost`, then Cmd+Shift+R |
| Login works in Chrome but not from another computer on the network | the session cookie requires `http://localhost` or HTTPS; publish it behind HTTPS (see below) |
| "No se pudo conectar con el firmador" | `sh openfactux.sh estado`; if `firmador` is not running, `sh openfactux.sh detener && sh openfactux.sh` |
| "El firmador no tiene instalado el certificado del NIT…" | upload the certificate again in *Certificado de firma* |
| Startup says "El backend no arrancó" | `sh openfactux.sh logs` and look at the `backend` lines |

## How it is built

```
Browser ──► frontend (Next.js, :3000) ──► backend (Laravel API) ──► Hacienda (ambiente 00)
                 only public port              │        └──► firmador (Hacienda's signer)
                                               └──► MongoDB
```

- `frontend/` Next.js 16. The browser only talks to it; it keeps the session in an httpOnly cookie and forwards
  allowed calls to the API.
- `backend/` Laravel 12 + MongoDB. Validation, signing, sending to Hacienda, PDFs.
- `compose.yaml` + `openfactux.sh` run the four services (frontend, backend, MongoDB, firmador). Only port 3000 is
  published; certificates live in a volume shared read-only with the firmador.

To publish it on the internet, put an HTTPS reverse proxy (Caddy, Nginx, Cloudflare Tunnel…) in front of port 3000
and set `FRONTEND_URL` in `.env` to the public address.

## For developers

- Rules for anyone changing the code (people or AI agents): [`CLAUDE.md`](CLAUDE.md).
- **Changed the code? Rebuild:** `sh openfactux.sh` (rebuilds only what changed), then Cmd+Shift+R in the browser.
  Stale cache: `sh openfactux.sh reconstruir`. Settings go in the root `.env`, not `backend/.env`.
- Tests: `cd backend && php artisan test` · `cd frontend && npm run lint && npx tsc --noEmit`.
- API for other systems: the OpenAPI spec served at `/openapi.yaml` by the backend; `php artisan openfactux:postman` generates a Postman collection.

**Production (ambiente 01) is disabled on purpose.** Enabling it is a business decision of the owner, not a
configuration step; see `CLAUDE.md`.

## License

[Apache License 2.0](LICENSE) with the [Commons Clause](https://commonsclause.com/) condition.

- You may install it, use it to invoice in your own business, change it and share it for free.
- You may **not** sell it, nor charge for hosting it or for installation/support whose value comes mainly
  from openfactux. Only the copyright holder, Garappge Development SA, may do that.

*En resumen: puede instalarlo y usarlo gratis en su negocio, modificarlo y compartirlo sin costo; no puede
venderlo ni cobrar por ofrecerlo como servicio.*

This is a *source-available* license, not an OSI "open source" one. Third-party parts keep their own
licenses (Laravel, Next.js and the other dependencies: see `composer.json` / `package.json`).
More: https://openfactux.com
