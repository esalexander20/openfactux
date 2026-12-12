# Instalar y probar openfactux

Guía para personas **sin conocimientos técnicos**: diseñadores, creadores de contenido, contadores, gerentes.
Toma unos 20–30 minutos la primera vez. Solo hay que copiar y pegar.

> **Tranquilo:** mientras pruebe, openfactux **no envía nada real a Hacienda**. Puede equivocarse sin consecuencias.

## Lo que necesita

- Una computadora con **8 GB de memoria** o más e Internet:
  - **Mac** (chip Apple M1–M4 o Intel), o
  - **Windows 10 (22H2) u 11** con procesador **Intel o AMD**, o
  - **Linux**: Ubuntu 22.04 o más reciente, Debian 12 o más reciente, o Fedora 40+, procesador Intel o AMD.
- La carpeta **openfactux** (se la entrega su proveedor como archivo ZIP; descomprímala con doble clic o
  "Extraer todo").

> Windows o Linux en procesador ARM (por ejemplo Snapdragon) todavía no es compatible: el programa de firma de
> Hacienda solo existe para Intel/AMD.

**Siga solo la sección de su sistema** y luego continúe con [Al ejecutar sh openfactux.sh](#al-ejecutar-sh-openfactuxsh):

- [Mac](#mac)
- [Windows](#windows)
- [Linux](#linux)

---

## Mac

### Paso 1 · Abrir la Terminal

La Terminal es una ventana donde se pegan instrucciones.

1. Presione **Cmd + Espacio**, escriba **Terminal** y presione **Enter**.
2. Para pegar algo en ella: **Cmd + V** y luego **Enter**.
3. Espere a que termine cada instrucción antes de pegar la siguiente (vuelve a aparecer el cursor).

### Paso 2 · Instalar los programas necesarios (solo la primera vez)

**2.1** Instale Homebrew (el instalador de programas). Pegue esto y presione Enter:

```sh
/bin/bash -c "$(curl -fsSL https://raw.githubusercontent.com/Homebrew/install/HEAD/install.sh)"
```

Le pedirá **la contraseña de su Mac** (al escribirla no se ve nada: es normal). Al final puede indicarle dos o tres
líneas que empiezan con `echo` o `eval`: cópielas y péguelas también.

**2.2** Instale Podman (el programa que ejecuta openfactux):

```sh
brew install podman docker-compose
```

**2.3** Solo si su Mac tiene chip **Apple M1, M2, M3 o M4** ( > Acerca de esta Mac → "Chip"), pegue esto para que
la firma de documentos funcione rápido:

```sh
mkdir -p ~/.config/containers && printf '[machine]\nprovider = "applehv"\nrosetta = true\n' >> ~/.config/containers/containers.conf
```

### Paso 3 · Instalar openfactux

1. Escriba `cd ` (con un espacio al final), **arrastre la carpeta openfactux** desde el Finder a la Terminal y
   presione **Enter**.
2. Pegue `sh openfactux.sh` y siga en [Al ejecutar sh openfactux.sh](#al-ejecutar-sh-openfactuxsh).

---

## Windows

En Windows, openfactux funciona dentro de **Ubuntu**, un sistema que Windows instala con un solo comando (WSL).

### Paso 1 · Instalar Ubuntu (solo la primera vez)

1. Clic derecho en el botón **Inicio** → **Terminal (Administrador)** o **Windows PowerShell (Administrador)** → **Sí**.
2. Pegue (clic derecho pega) y presione **Enter**:

   ```powershell
   wsl --install -d Ubuntu-24.04
   ```

3. Cuando termine, **reinicie la computadora**.
4. Al volver se abre una ventana de **Ubuntu** (si no, búsquela en el menú Inicio). Le pide crear un **usuario**
   (en minúsculas, sin espacios, por ejemplo `ana`) y una **contraseña** (al escribirla no se ve nada: es normal).
   Anótela: la usará en el paso 2.

> Si aparece un error sobre **virtualización**, hay que activarla en la configuración de la computadora (BIOS).
> Pida ayuda a su proveedor.

**Limitar la memoria** (recomendado con 8 GB): abra **Windows PowerShell** normal (sin administrador), pegue y
presione Enter:

```powershell
if (!(Test-Path "$env:USERPROFILE\.wslconfig")) { Set-Content "$env:USERPROFILE\.wslconfig" "[wsl2]`nmemory=3GB`nswap=4GB" }; wsl --shutdown
```

### Paso 2 · Instalar los programas necesarios (solo la primera vez)

Abra **Ubuntu** desde el menú Inicio. Todo lo que sigue se pega **en la ventana de Ubuntu** (clic derecho pega).

```sh
sudo apt update && sudo apt install -y podman docker-compose-v2
```

Le pide la contraseña de Ubuntu del paso 1.

### Paso 3 · Instalar openfactux

1. En Ubuntu pegue `explorer.exe .` (con el punto final). Se abre una carpeta de Windows: **arrastre ahí la carpeta
   openfactux** (la que descomprimió).
2. De vuelta en Ubuntu pegue:

   ```sh
   cd ~/openfactux && sh openfactux.sh
   ```

3. Siga en [Al ejecutar sh openfactux.sh](#al-ejecutar-sh-openfactuxsh). La página se abre en su navegador de Windows.

> Use siempre la copia que está **dentro de Ubuntu** (`~/openfactux`), no la de Descargas: desde `C:` es lento y
> puede fallar.

---

## Linux

### Paso 1 · Abrir la Terminal

Busque **Terminal** en sus aplicaciones (en Ubuntu también **Ctrl + Alt + T**). Para pegar: **Ctrl + Shift + V**.

### Paso 2 · Instalar los programas necesarios (solo la primera vez)

Ubuntu 24.04 o más reciente:

```sh
sudo apt update && sudo apt install -y podman docker-compose-v2
```

Debian 13 o más reciente (en Debian el paquete se llama distinto):

```sh
sudo apt update && sudo apt install -y podman docker-compose
```

> ¿No sabe cuál tiene? Pegue `cat /etc/os-release` y mire la línea `PRETTY_NAME`.

Fedora:

```sh
sudo dnf install -y podman docker-compose
```

<a id="debian-12-y-ubuntu-2204"></a>
Debian 12 o Ubuntu 22.04: su Podman es demasiado antiguo, use **Docker** (consume la misma memoria). Si ya tiene
Docker instalado, salte este paso. Pegue todo el bloque:

```sh
sudo apt update && sudo apt install -y ca-certificates curl
sudo install -m 0755 -d /etc/apt/keyrings
. /etc/os-release
sudo curl -fsSL "https://download.docker.com/linux/$ID/gpg" -o /etc/apt/keyrings/docker.asc
sudo chmod a+r /etc/apt/keyrings/docker.asc
echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/$ID $VERSION_CODENAME stable" | sudo tee /etc/apt/sources.list.d/docker.list
sudo apt update && sudo apt install -y docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
sudo usermod -aG docker $USER
```

Luego **cierre sesión y vuelva a entrar** (o reinicie) para que su usuario pueda usar Docker. No hace falta
desinstalar Podman: `openfactux.sh` usa Docker automáticamente cuando Podman no sirve.

### Paso 3 · Instalar openfactux

1. Escriba `cd ` (con un espacio al final), **arrastre la carpeta openfactux** a la Terminal y presione **Enter**.
2. Pegue `sh openfactux.sh` y siga en [Al ejecutar sh openfactux.sh](#al-ejecutar-sh-openfactuxsh).

---

## Al ejecutar sh openfactux.sh

La primera vez tarda entre 5 y 20 minutos (descarga e instala todo). Al terminar verá:

```
Listo: http://localhost:3000

Vamos a crear su cuenta.
Su correo:
```

1. Escriba **su correo** y Enter, luego **el nombre de su negocio** (o su nombre) y Enter.
2. Se abre el navegador en la página **"Active su cuenta"**. Elija una contraseña (mínimo 12 caracteres, con letras
   y números) y haga clic en **Activar cuenta**.

> Si el navegador no se abre solo, copie el enlace que aparece (empieza con `http://localhost:3000/activar`) y
> péguelo en **Chrome** o **Edge**.

## Paso 4 · Configurar su negocio

El asistente de bienvenida le hace 4 preguntas:

1. **¿Cómo trabaja?** Freelance (independiente) o Pequeña empresa.
2. **Sus datos:** NIT, NRC, nombre, actividad, teléfono, correo, dirección. Para probar puede usar datos inventados.
3. **Hacienda:** **déjelo en blanco** por ahora y continúe.
4. **Establecimiento:** acepte lo que propone.

## Paso 5 · Probar sin Hacienda (modo simulado)

1. En el menú, abra **Mi negocio** (freelance) o **Empresa** (pequeña empresa).
2. En **Ambiente** elija **Local · simulado, sin Hacienda** y haga clic en **Guardar**.
   Aparece un aviso morado **"Modo LOCAL"**: todo lo que emita es de práctica.
3. Vaya a **Emitir**, elija **Factura**, agregue un cliente y una línea (por ejemplo "Diseño de logo", $100).
4. Clic en **Solo validar** (revisa errores sin enviar nada) y luego en **Firmar y enviar (simulado local)**.
5. Verá el documento **PROCESADO** con un sello que empieza con `SIMULADO`, y su **PDF** listo para descargar.
   En modo simulado **no necesita** certificado de firma.

Pruebe también: guardar clientes y servicios, **Emitir de nuevo** desde un documento anterior, crédito fiscal y notas.

## Uso diario

Siempre desde la Terminal (en Windows: la ventana de **Ubuntu**), dentro de la carpeta openfactux:

| Quiero… | Pegue |
|---|---|
| Entrar a la carpeta (Windows) | `cd ~/openfactux` |
| Encender openfactux | `sh openfactux.sh` |
| Apagarlo (libera memoria) | `sh openfactux.sh detener` |
| Hacer una copia de seguridad | `sh openfactux.sh respaldar` |
| Aplicar una versión nueva que le entregaron (carpeta reemplazada) | `sh openfactux.sh` (reconstruye lo que cambió) |
| Dar acceso a otra empresa | `sh openfactux.sh invitar correo@empresa.com "Nombre"` |

Después de encender, abra **http://localhost:3000** en el navegador. Al reiniciar la computadora openfactux queda
apagado: vuelva a encenderlo. En Windows, si cierra la ventana de Ubuntu, openfactux puede apagarse al rato.

### Enviar las facturas a sus clientes por correo
En cada documento puede **Descargar PDF** y **Descargar JSON** (los dos archivos que debe entregar a su cliente) o
usar **Enviar al cliente**. Para enviar por correo, agregue al archivo `.env` (junto a `compose.yaml`) los datos de
su correo y vuelva a encender con `sh openfactux.sh`. Ejemplo con Gmail (use una *contraseña de aplicación*):

```
MAIL_MAILER=smtp
MAIL_HOST=smtp.gmail.com
MAIL_PORT=587
MAIL_USERNAME=sucorreo@gmail.com
MAIL_PASSWORD=la-contraseña-de-aplicación
MAIL_FROM_ADDRESS=sucorreo@gmail.com
```

### Cotizaciones con firma del cliente
Active «Cotizaciones» en Empresa → Módulos opcionales. Al enviar una cotización, su cliente recibe un enlace para revisarla
y firmarla; el enlace usa la dirección de openfactux (`FRONTEND_URL` en el `.env`): si sus clientes la abren desde otra
computadora, esa dirección debe ser accesible para ellos (por ejemplo, el dominio de su servidor).

## Importante

- **Guarde una copia del archivo `.env`** que está dentro de la carpeta openfactux. Sin él no se pueden recuperar
  las contraseñas de Hacienda guardadas. Para verlo: Mac, en el Finder **Cmd + Shift + .**; Windows, en Ubuntu
  `explorer.exe .` dentro de la carpeta; Linux, **Ctrl + H** en el gestor de archivos.
- Las cuentas se crean **solo** con `sh openfactux.sh` o `sh openfactux.sh invitar …`. Invitaciones creadas de otra
  forma (por ejemplo con `php artisan` fuera de Podman) no existen para esta instalación.
- Cada enlace de invitación sirve **una sola vez** y vence en **72 horas**. Si vence, genere otro con `invitar`.
- Para facturar de verdad necesitará su usuario de Hacienda, su certificado de firma y cambiar el Ambiente a
  **00 · Pruebas** (Hacienda pide pruebas antes de autorizarle). Producción está bloqueada hasta que su proveedor
  la habilite.

## Si algo falla

| Lo que pasa | Qué hacer |
|---|---|
| "El enlace de activación no es válido o expiró" | El enlace ya se usó, venció, o se creó fuera de esta instalación. Si ya eligió su contraseña, ingrese en http://localhost:3000/login. Si no, pida uno nuevo: `sh openfactux.sh invitar otrocorreo@… "Nombre"` |
| "Credenciales inválidas" y está seguro del correo, u olvidó su contraseña | `sh openfactux.sh restablecer su@correo.com`, abra el enlace que aparece y **escriba** (no pegue) una contraseña nueva |
| "The email has already been taken" al invitar | Esa cuenta ya existe: ingrese con su contraseña en http://localhost:3000/login, o invite con otro correo |
| La página se ve sin colores (texto plano) | Use **Chrome** o **Edge**. En Safari: Ajustes → Privacidad → Gestionar datos de sitios web → elimine "localhost" y recargue con Cmd + Shift + R |
| "This site can't be reached" / no carga | openfactux está apagado: `sh openfactux.sh` (en Windows, primero abra Ubuntu y `cd ~/openfactux`) |
| `command not found: brew` o `podman` | Repita el Paso 2 de su sistema |
| "Su Podman (…) no sirve" | Repita el Paso 2 de su sistema. En Debian 12 o Ubuntu 22.04 instale Docker ([Linux → Debian 12 o Ubuntu 22.04](#debian-12-y-ubuntu-2204)) |
| `Unable to locate package docker-compose-v2` | Su sistema es Debian: use `sudo apt install -y podman docker-compose` |
| "Docker está instalado pero no responde" | `sudo systemctl enable --now docker && sudo usermod -aG docker $USER`, luego cierre sesión y vuelva a entrar |
| Windows: "no se pudo activar podman.socket" | En Ubuntu pegue `printf '[boot]\nsystemd=true\n' \| sudo tee /etc/wsl.conf`, luego en PowerShell `wsl --shutdown`, abra Ubuntu de nuevo y repita |
| Windows: `$'\r': command not found` | La carpeta pasó por un programa que cambió el formato. Pida a su proveedor el ZIP otra vez y cópielo de nuevo (Paso 3) |
| "El backend no arrancó" | `sh openfactux.sh detener`, luego `sh openfactux.sh`. Si sigue, envíe a su proveedor lo que muestra `sh openfactux.sh logs` (Ctrl + C para salir) |
