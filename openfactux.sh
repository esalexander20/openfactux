#!/bin/sh
# openfactux: one command to install/start the whole stack with Podman (or Docker).
#   ./openfactux.sh                 install (first time) and start
#   ./openfactux.sh invitar EMAIL   create a company + admin, prints the activation link (restablecer EMAIL: new password)
#   ./openfactux.sh detener | logs | estado | actualizar | reconstruir | respaldar
set -eu
cd "$(dirname "$0")"

# Engine: Podman when it works (4.7+ plus docker-compose), otherwise Docker (Debian 12 / Ubuntu 22.04 ship a Podman
# that is too old). Same containers and memory either way; on Linux neither one uses a VM.
ENGINE=
if command -v podman >/dev/null 2>&1; then
  if [ "$(uname -s)" = Linux ]; then
    # Linux (also Ubuntu inside WSL on Windows): Podman runs natively, no VM. docker-compose talks to Podman's
    # API socket; healthchecks need systemd (rootless Podman runs them as systemd timers).
    systemctl --user enable --now podman.socket >/dev/null 2>&1 \
      || echo "Aviso: no se pudo activar podman.socket (¿systemd desactivado?). Vea INSTALAR.md → Linux / Windows." >&2
  # macOS: containers run in a VM. Create a small one (2 GB) the first time.
  elif podman machine list -q >/dev/null 2>&1; then
    if [ -z "$(podman machine list -q)" ]; then
      echo "Creando la máquina virtual de Podman (2 GB RAM)..."
      CONTAINERS_MACHINE_PROVIDER=applehv podman machine init --cpus 2 --memory 2048 --disk-size 30 2>/dev/null \
        || podman machine init --cpus 2 --memory 2048 --disk-size 30
    fi
    podman machine start >/dev/null 2>&1 || true   # already running is fine
    # 2 GB swap file inside the VM (disk, not Mac RAM): npm ci / next build peak ~900 MB and the 2 GB VM has no swap,
    # so without it the kernel kills the frontend build. Idempotent; /etc/fstab keeps it after VM restarts.
    podman machine ssh 'sudo sh -c "test -f /var/swapfile || { fallocate -l 2G /var/swapfile && chmod 600 /var/swapfile && mkswap /var/swapfile; } >/dev/null; swapon --show | grep -q /var/swapfile || swapon /var/swapfile; grep -qs /var/swapfile /etc/fstab || echo \"/var/swapfile none swap defaults 0 0\" >> /etc/fstab"' >/dev/null 2>&1 || true
  fi
  export PODMAN_COMPOSE_WARNING_LOGS=false
  # `podman compose` exists since Podman 4.7 and needs docker-compose (or podman-compose) installed.
  if podman compose version >/dev/null 2>&1; then ENGINE=podman; COMPOSE="podman compose"; fi
fi
# `docker compose version` also fails for podman-docker's fake `docker`, so this only picks a real Docker.
if [ -z "$ENGINE" ] && command -v docker >/dev/null 2>&1 && docker compose version >/dev/null 2>&1; then
  ENGINE=docker
  COMPOSE="docker compose"
  docker info >/dev/null 2>&1 || {
    echo "Docker está instalado pero no responde (¿servicio detenido o su usuario no está en el grupo docker?)." >&2
    echo "  Linux: sudo systemctl enable --now docker && sudo usermod -aG docker \$USER  (luego cierre sesión y vuelva a entrar)" >&2
    echo "  macOS / Windows: abra Docker Desktop" >&2
    exit 1
  }
fi
if [ -z "$ENGINE" ]; then
  if command -v podman >/dev/null 2>&1; then
    echo "Su Podman ($(podman --version 2>/dev/null | awk '{print $NF}')) no sirve: falta docker-compose o es anterior a 4.7." >&2
    echo "  macOS: brew install docker-compose | Ubuntu 24.04+: sudo apt install docker-compose-v2 | Debian 13+: sudo apt install docker-compose | Fedora: sudo dnf install docker-compose" >&2
    echo "  Debian 12 / Ubuntu 22.04: use Docker en su lugar (INSTALAR.md → Debian 12 y Ubuntu 22.04)." >&2
  else
    echo "Instale Podman (o Docker). Vea INSTALAR.md (macOS: brew install podman docker-compose;" >&2
    echo "  Ubuntu/WSL: sudo apt install podman docker-compose-v2; Debian: sudo apt install podman docker-compose; Fedora: sudo dnf install podman docker-compose)" >&2
  fi
  exit 1
fi

up() {
  if [ ! -f .env ]; then
    cp .env.docker.example .env
    key="base64:$(openssl rand -base64 32)"
    sed -i.bak "s|^APP_KEY=.*|APP_KEY=$key|" .env && rm -f .env.bak
    chmod 600 .env
    echo "Archivo .env creado. GUARDE una copia: sin APP_KEY no se pueden leer las credenciales guardadas."
  fi
  construir "$@"
  $COMPOSE up -d
  printf "Esperando que el sistema esté listo"
  i=0
  until [ "$($ENGINE inspect -f '{{.State.Health.Status}}' "$($COMPOSE ps -q backend)" 2>/dev/null)" = healthy ]; do
    i=$((i + 1)); [ $i -gt 90 ] && { echo; echo "El backend no arrancó. Revise: ./openfactux.sh logs" >&2; exit 1; }
    printf "."; sleep 2
  done
  echo; echo "Listo: $URL"
  primera_cuenta
}

# One image at a time: building both in parallel (PHP extension compile + npm ci / next build) needs more than
# the 2 GB VM and the kernel kills the build ("container exited on killed").
construir() {
  $COMPOSE build "$@" backend && $COMPOSE build "$@" frontend
}

# Invitations live in the containers' database: creating them with a host `php artisan` does NOT work here.
invitar() {
  $COMPOSE exec -T backend php artisan openfactux:invite "$1" --nombre="${2:-}"
}

# First start with an empty database: ask for the owner's email, create the account and open the link.
primera_cuenta() {
  db=$(grep '^MONGODB_DATABASE=' .env | cut -d= -f2); db=${db:-facturapp}
  n=$($COMPOSE exec -T mongo mongosh --quiet "$db" --eval 'db.users.countDocuments()' 2>/dev/null | tr -dc 0-9)
  [ "${n:-0}" = 0 ] || { echo "Abra $URL e ingrese con su correo y contraseña."; return; }
  if [ ! -t 0 ]; then echo "Cree su cuenta con: ./openfactux.sh invitar su@correo.com \"Su nombre\""; return; fi
  echo; echo "Vamos a crear su cuenta."
  printf "Su correo: "; read -r correo
  printf "Nombre de su negocio (o su nombre): "; read -r nombre
  out=$(invitar "$correo" "$nombre") || { echo "$out" >&2; return 1; }
  link=$(echo "$out" | grep -o 'http[^ ]*activar?token=[0-9a-f]*')
  echo "Abriendo $link"
  echo "Allí elija su contraseña. El enlace sirve una sola vez y vence en 72 horas."
  # macOS | WSL (opens the Windows browser) | Linux desktop
  if command -v open >/dev/null 2>&1; then open "$link"
  elif command -v explorer.exe >/dev/null 2>&1; then explorer.exe "$link"
  else xdg-open "$link"; fi >/dev/null 2>&1 || true
}

# No .env yet on a first install: must not fail here (set -e would end the script silently).
port=$(grep '^FRONTEND_PORT=' .env 2>/dev/null | cut -d= -f2); URL="http://localhost:${port:-3000}"

case "${1:-iniciar}" in
  iniciar | start) up ;;
  invitar) [ $# -ge 2 ] || { echo "Uso: $0 invitar correo@empresa.com [\"Nombre\"]" >&2; exit 1; }
           invitar "$2" "${3:-}" ;;
  # Forgotten password: prints a one-time link to choose a new one.
  restablecer) [ $# -ge 2 ] || { echo "Uso: $0 restablecer correo@empresa.com" >&2; exit 1; }
               $COMPOSE exec -T backend php artisan openfactux:restablecer "$2" ;;
  detener | stop) $COMPOSE down ;;
  logs) $COMPOSE logs -f --tail=100 ;;
  estado | status) $COMPOSE ps; $ENGINE stats --no-stream ;;
  actualizar) git pull --ff-only && up ;;
  # Every start already rebuilds what changed; this ignores the build cache entirely (data is kept).
  # Stops the app containers first to free their RAM for the build; data in the volumes is kept.
  reconstruir) $COMPOSE stop frontend backend && up --no-cache ;;
  respaldar | backup)
    mkdir -p respaldos; d=respaldos/$(date +%Y%m%d-%H%M%S)
    $COMPOSE exec -T mongo mongodump --archive --gzip --quiet > "$d-datos.gz"
    $COMPOSE exec -T backend tar -C /firmador-uploads -cf - . > "$d-certificados.tar"
    echo "Respaldo creado: $d-datos.gz y $d-certificados.tar (guarde también el archivo .env aparte)" ;;
  *) sed -n '2,6p' "$0"; exit 1 ;;
esac
