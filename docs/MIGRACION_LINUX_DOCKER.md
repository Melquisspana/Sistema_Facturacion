# Migración del servidor a Linux con Docker

> Plan de trabajo del 08/11/2026. **El cambio se hizo el 11/11/2026:** producción corre en Linux con Docker. Lo que se hizo y lo que cambió frente al plan está al final de las fases D, E y F (sección 5). La guía vigente para desplegar es `docs/DESPLIEGUE_LINUX.md`.
> Este documento se armó con mapas del repositorio hechos en modo lectura. Cuando algo no se puede ver en el repo, aparece como **pregunta abierta** (sección 6) y no como algo seguro.
> Por ser un repositorio público, aquí no van datos de clientes ni de personas, IP reales, dominios reales ni secretos. Los secretos aparecen solo por su **nombre de variable**.

---

## 1. Objetivo y principio

**Objetivo.** El sistema pasa del servidor Windows con Laragon a Linux con `docker compose` y sigue haciendo exactamente lo mismo: facturación DTE con firma local, cola, tareas programadas, respaldos, lectores de asistencia ESP32, acceso por Cloudflare y por Tailscale. A cambio:

- el servidor se puede reconstruir desde git;
- se termina el despliegue archivo por archivo;
- se acaban las diferencias entre lo que hay en git y lo que hay en el servidor.

**Principios:**

1. **Producción no se toca hasta el ensayo.** Las fases A, B, C y D trabajan en el repo, en otra máquina o en un entorno aislado. El servidor de producción solo se **lee** (inventario y comparación) hasta el día del cambio.
2. **Mismo disco, sin arranque doble** (decisión de Melqui, 08/11). Linux reemplaza a Windows en el único disco. **No hay vuelta atrás rápida**: volver a Windows es reinstalarlo o restaurar una imagen, que lleva horas. Por eso:
   - la fase C tiene que salir completa antes del día del cambio;
   - lo que no se puede perder se copia dos veces (Drive y un medio externo): certificados y `resources/firmador/`, `.env`, base, `storage/app/private`, `storage/app/templates` y `backups/`;
   - **recomendado**: una imagen completa del disco de Windows en un disco USB, para poder restaurarlo tal cual si el cambio falla.
   - Melqui ya tiene el instalador (ISO) de Windows (08/11). Sirve para reinstalar Windows **limpio**, pero no guarda los programas, la configuración ni los datos del servidor: no reemplaza la imagen ni las copias.
3. **Nunca dos sistemas emitiendo a la vez.** En ningún momento pueden estar activos, al mismo tiempo, dos instancias con el mismo certificado, la transmisión a Hacienda encendida y el mismo túnel de Cloudflare. Eso duplica documentos y números correlativos.
4. **Ninguna migración de base nueva** forma parte de este trabajo. El contenedor no corre `migrate` solo al arrancar.
5. **Sin monitor, sin teclado y sin iniciar sesión** (pedido de Melqui, 08/11). Con Linux el servidor queda sin pantalla. Todo arranca solo al encender: Docker con `restart: always` y los servicios del host por systemd, sin escritorio gráfico ni sesión abierta. Se administra por SSH sobre Tailscale. En Windows no se cambia nada: esto queda para Linux.
6. Siguen todas las reglas del proyecto: rama y PR, sin commit ni push directo a `master` y la guía de pantallas para cualquier vista que se toque.

---

## 2. Inventario

### 2.1 Servicios que tienen que estar siempre activos

| Servicio | Hoy en Windows | Fuente |
|---|---|---|
| Web (Apache + PHP 8.3) | Laragon, vhost `facturacion.test` y dominio público | `docs/apache/facturacion.conf.example`, `public/.htaccess` |
| Worker de la cola | `scripts/windows/queue-worker-auto.bat` con la tarea «DTE Queue Worker» (SYSTEM) | `scripts/windows/registrar-tareas-windows.ps1` |
| Programador (`schedule:run`) | **No se sabe si corre** (ver P1) | `docs/DESPLIEGUE_SERVIDOR.md §7.1` |
| MySQL | Laragon | `config/database.php` |
| Firmador del MH, puerto 8080 | `firmador-auto.bat` (Java con el JDK 21 que trae el paquete) | `docs/FIRMADOR_LOCAL.md` |
| Segundo firmador, puerto 8119 | `signer-mh`, desde la carpeta Inicio. **No se migra**: Melqui no lo usa (P2) | `tests/Feature/Alertas/SaludPublicaTest.php:23`, `SALUD_FIRMADORES` |
| cloudflared (túnel) | Instalado en el servidor | `docs/apache/facturacion.conf.example` |
| Tailscale (Serve y SSH) | Instalado en el servidor | `bootstrap/app.php`, `docs/DESPLIEGUE_SERVIDOR.md:9` |
| Respaldo diario de la base | Tarea «DTE Backup Diario» a las 02:00 | `scripts/windows/backup-diario.bat` |
| rclone hacia Drive | Fuera del repo, en `C:\rclone` (no se toca) | `ARQUITECTURA.md:622` |
| Endpoint de los lectores ESP32 | Rutas `/api/asistencia/*` por HTTP en la red local | `routes/api.php` |

### 2.2 PHP y extensiones

- **Versión: PHP 8.3**, la misma de Laragon (8.3.30). El `composer.lock` ya la obliga: `spatie/laravel-backup 10.3.0`, `spatie/db-dumper 4.1.1` y `spatie/laravel-permission 8.0.0` piden `^8.3`. No conviene 8.4 todavía, porque desde esa versión `ext-imap` ya no viene con PHP.
- **Imagen base: Debian bookworm**, sin Alpine:
  - el `iconv` de Alpine (musl) falla con `Windows-1252`, y eso lo usan `app/Services/Ppq/JsonAdjuntoDecoder.php`, `app/Services/Ppq/ConciliacionTxtParser.php` y `app/Console/Commands/PersonalCargarCommand.php`;
  - `ext-imap` necesita `libc-client-dev`, que trixie ya no trae (falta confirmarlo al armar la imagen).

| Extensión | Por qué hace falta |
|---|---|
| ctype, filter, hash, mbstring, openssl, session, tokenizer, json, pcre | laravel/framework |
| dom, xml, xmlreader, xmlwriter, simplexml, libxml, iconv, fileinfo | phpoffice/phpspreadsheet, dompdf |
| **gd** | phpspreadsheet, setasign/fpdf |
| **zip** | phpspreadsheet, spatie/laravel-backup |
| zlib | fpdf, fpdi, smalot/pdfparser, zipstream |
| **bcmath** | Dinero e inventario: `app/Support/Dinero.php`, `app/Support/Planta/SumaInventario.php`, `app/Services/Planta/*`, `app/Ajustes/ConversorValor.php`. **No está declarada en composer.json.** |
| **imap** | Compras por IMAP: `app/Services/DocumentosRecibidos/ImapMailboxClient.php`. Si falta, la app no se cae, pero esa lectura se apaga sola (`function_exists('imap_open')`). |
| pdo_mysql | Base MySQL |
| curl | Cliente HTTP (firmador, Hacienda) y google/apiclient |
| pcntl, posix | Para que la cola respete los límites de tiempo (ver 2.5) |
| opcache | Activarlo (hoy está apagado en Laragon local; en producción se informa activo) |
| intl | Opcional, pero conviene |

No se usan soap, sodium, imagick, exif, redis ni memcached.

### 2.3 php.ini mínimo

| Ajuste | Valor propuesto | Motivo |
|---|---|---|
| `upload_max_filesize` | ≥ 10M (se propone 12M) | 10 MB por archivo: `config/gastos.php:66`, `app/Models/SalidaRutaGasto.php:11` |
| `post_max_size` | ≥ 110M | Gastos acepta hasta 10 archivos de 10 MB |
| `memory_limit` | 512M | El mismo que hoy en Laragon |
| `max_execution_time` | Revisar (ver P10) | Hoy está en 0 (sin límite); en PHP-FPM o Apache el valor por defecto es 30 s |
| `date.timezone` | `America/El_Salvador` | La app ya la fija en `config/app.php:69`; esto alinea al CLI |
| opcache | Activo, `validate_timestamps=0` | Dentro de la imagen el código no cambia; hay que reiniciar los contenedores en cada despliegue |
| certificados TLS | Paquete `ca-certificates` | Reemplaza `openssl.cafile`/`curl.cainfo` de Windows (`docs/CORREO_DTE.md:29`) |

Los valores por defecto de Docker (2M de subida y 8M de envío) **romperían las subidas** de archivos.

### 2.4 Tareas programadas (`routes/console.php`)

Todas necesitan **un solo** programador que corra `schedule:run` cada minuto. Los bloqueos (`withoutOverlapping`, `Cache::lock`) usan la caché en la base (`CACHE_STORE=database`), así que funcionan entre contenedores. No se usa `onOneServer()`.

| Comando | Frecuencia | Interruptor |
|---|---|---|
| `dte:contingencia-reconexion` | cada N minutos (entre 1 y 15) | `dte.contingencia.enabled` |
| `dte:contingencia-lotes` | cada 5 min | `dte.contingencia.enabled` |
| `backup:clean` / `backup:run` (spatie) | 01:00 / 01:30 | ninguno |
| `ppq:sincronizar-albaranes --aplicar --solape=1` | cada 5 min | ajuste `ppq.albaranes.sincronizacion_automatica` |
| `ordenes:sincronizar` | cada 10 min | Gmail habilitado |
| `compras:sincronizar --aplicar --solape=2` | cada 15 min | `DOCUMENTOS_RECIBIDOS_AUTO_SYNC` |
| `gastos:generar-recurrentes --aplicar` | 05:30 | módulo Gastos y su ajuste |
| `gastos:avisos --aplicar` | 06:00 | módulo Gastos y su ajuste |
| `cobros:sincronizar --aplicar --vincular` | cada 10 min | `cobros.alta.automatica` |
| `cobros:leer-correos --aplicar` | cada 30 min | Gmail y ajustes de cobros |
| `alertas:revisar` | cada 5 min | `ALERTAS_ENABLED` |
| `rutas:finalizar-automaticas` | 04:00 | ninguno |
| `planilla:recordatorio` | cada hora, de 07:00 a 18:00 (manda uno por quincena) | módulo Planilla |
| **`backup:mysql-diario --origen=automatico`** | 02:00 | **no está en `routes/console.php`**: hoy lo dispara una tarea de Windows |

Las horas fijas dependen de la zona `America/El_Salvador`. Los registros van a `storage/logs/*.log`.

### 2.5 Cola

- Conexión `database` (tabla `jobs`), cola `default` y `retry_after` = `DB_QUEUE_RETRY_AFTER` (hoy 1320 s), según `config/queue.php:45`.
- Trabajos en `app/Jobs`:
  - `EnviarDteCorreo` y `EnviarDocumentoRecibidoContabilidad`: 1 intento, sin límite propio (toman el `--timeout` del worker);
  - `GenerarPaqueteContabilidad` y `EnviarPaqueteContabilidad`: 1 intento, 1200 s;
  - `RecuperarPeriodoCompras`: 1 intento, **3600 s**.
- **Cambia en Linux:** con `pcntl` los límites de tiempo se cumplen de verdad (en Windows nunca se cortan). Como `RecuperarPeriodoCompras` dura más que `retry_after`, con dos workers el mismo trabajo podría correr dos veces. Se resuelve con **un solo worker** y `DB_QUEUE_RETRY_AFTER` por encima de 3600 (por ejemplo 3700).
- Señal de vida: `WorkerHeartbeat::pulse()` escucha el evento `Looping` (`AppServiceProvider:173`). Ya funciona en Docker sin cambios.

### 2.6 Firmadores

- La app firma por **una sola dirección**: `DTE_FIRMADOR_URL`, que por defecto es `http://localhost:8080/firmardocumento` (`config/dte.php:117-119`). El cliente es `app/Services/Dte/DteFirmaService.php`: `POST {url}/` para firmar y `GET {url}/status` para el estado. Espera hasta `DTE_FIRMA_TIMEOUT` (10 s).
- **8080:** es el firmador oficial del MH, `svfe-api-firmador-2.0.0-exec.jar`, con el perfil `nonssl`. Busca el certificado `<NIT>.crt` en `uploads/` (carpeta de trabajo) o en `CERTIFICATE_HOME` (`docs/FIRMADOR_LOCAL.md §2`). Ni el JAR, ni el JDK, ni los certificados están en git (`.gitignore:26-34`): **existen solo en el servidor**.
- **8119:** solo lo vigila `/salud` (`SALUD_FIRMADORES`); ningún servicio lo usa para firmar. **No se migra** (decisión de Melqui, 08/11: no lo usa). En Linux, `SALUD_FIRMADORES` lleva solo el del 8080.
- En la documentación aparece el puerto 8113 (`ARQUITECTURA.md`). Está **desactualizado**: el JAR trae 8113 por defecto, pero `firmador-auto.bat` lo fuerza a 8080.

### 2.7 Almacenamiento y volúmenes

| Ruta | Contenido | Persistente |
|---|---|---|
| `storage/app/private` (disco `local`) | DTE (`dte/json`, `dte/firmados`, `dte/respuestas`, invalidación, contingencia), PPQ (órdenes, albaranes, gmail, conciliaciones, NC), cobros, documentos recibidos, gastos, planilla firmada, fotos de gastos de ruta, paquetes de contabilidad, ZIP de spatie (`<APP_NAME>/`) | **Sí** |
| `storage/app/templates` | `exportaciones/lista_empaque.xlsx` (no está en git) | Sí |
| `storage/logs` | `laravel.log` (no rota) y los registros del programador | Sí |
| `storage/framework` | Vistas compiladas y modo mantenimiento (`APP_MAINTENANCE_DRIVER=file`) | Sí (dentro del mismo volumen) |
| `storage/fonts` | Caché de fuentes de dompdf | Se puede regenerar |
| `backups/` (`BACKUP_DIARIO_ROOT`) | Volcados `.sql` del respaldo diario | **Sí, carpeta del host** |
| `/var/lib/mysql` | Datos de MySQL | **Sí** |
| Carpeta de certificados del firmador | `<NIT>.crt` de producción | Sí, carpeta del host, solo lectura |
| `bootstrap/cache`, `public/build` | Se generan | **No**: van dentro de la imagen o se crean al arrancar |

La base guarda rutas **relativas al disco**, así que no hay rutas `C:\` que reescribir en los datos. El enlace `public/storage` se crea con `storage:link`; hoy no sirve archivos, pero `PanelSistema` lo revisa.

### 2.8 Puertos y red

| Puerto | Uso | En Linux |
|---|---|---|
| 80/tcp, red local | Web para la oficina y los ESP32 (HTTP plano con `Host: facturacion.test`) | **Publicado** en la red local |
| 443/tcp, red local | HTTPS para entrar sin internet (decisión 0006 §1.1, P8) | **Publicado solo en la IP local** del servidor (3.7) |
| 3306 | MySQL | Solo red interna de compose |
| 8080 | Firmador | Solo red interna, **nunca** publicado |
| 22 | SSH de despliegue | Solo por Tailscale |
| Salida 443 | Hacienda (`apitest`/`api.dtes.mh.gob.sv`), Gmail API, Drive, certificados de Cloudflare Access, sonda de contingencia | Desde la web, el worker y el programador |
| Salida 587 / 993 | SMTP de Gmail (STARTTLS) / IMAP SSL | Desde el worker y el programador |
| Salida del túnel | cloudflared | Desde su contenedor |

Los lectores ESP32 apuntan a una **IP fija de la red local** en el puerto 80 (`firmware/asistencia/secretos.h.example`). Por eso el servidor Linux tiene que quedarse con la misma IP y aceptar ese Host. El firmware no se toca.

### 2.9 Secretos y datos sensibles que hay que trasladar (solo nombres)

**Del `.env` de Laravel:**
- `APP_KEY`: **tiene que ser la misma**. Cifra `gmail_cuentas` (tokens de OAuth) y `ajustes_sistema.valor` (`app/Ajustes/Rotacion/RotacionAppKey.php`). Si cambia, hay que reconectar Gmail y volver a cargar los secretos.
- `DB_USERNAME`, `DB_PASSWORD`.
- `DTE_CERT_PASSWORD`, `DTE_FIRMA_NIT`, `DTE_PROD_USER`, `DTE_PROD_PASSWORD`, `DTE_TEST_USER`, `DTE_TEST_PASSWORD`.
- `GMAIL_CLIENT_ID`, `GMAIL_CLIENT_SECRET`, `GMAIL_REDIRECT_URI`.
- `MAIL_*` (SMTP, con la contraseña de aplicación).
- `DOCUMENTOS_RECIBIDOS_MAIL_*` y `MAIL2_*` (buzones IMAP).
- `BACKUP_ARCHIVE_PASSWORD`.
- `CLOUDFLARE_ACCESS_*` (activación, dominio del equipo, AUD, host permitido; los nombres exactos están en `config/cloudflare_access.php`).

**Fuera de Laravel:**
- El token del túnel de cloudflared (va en el `.env` de compose, **no** en el de Laravel).
- La autenticación de Tailscale en el host.
- La configuración de rclone, que tiene el token de Drive (hoy en `C:\rclone`).
- Los archivos `<NIT>.crt` de producción y de pruebas, y el `.p12` si se usa el perfil `ssl`.

**Lo que viaja con la base y no hay que copiar aparte:** los tokens de los lectores (guardados como hash en `asistencia_dispositivos`), los tokens de Gmail y los ajustes cifrados (sirven solo con la misma `APP_KEY`).

Los certificados y el `.env` los mueve **Melqui a mano**. No entran al repo, a la imagen ni a esta conversación.

---

## 3. Arquitectura propuesta

### 3.1 Contenedores

Todos los contenedores con código PHP usan **una sola imagen propia**. Cambia solo el comando con que arranca cada uno.

| Servicio | Imagen | Comando y notas |
|---|---|---|
| `web` | propia, `php:8.3-apache-bookworm` | Apache con el vhost actual y `.htaccess` sin cambios: es el camino con menos cambios. La alternativa nginx + php-fpm queda abierta (P11). Sirve la web y la API de los lectores. |
| `worker` | la misma | `php artisan queue:work --tries=3 --sleep=3 --timeout=60 --max-time=3600`, **una sola réplica**. |
| `scheduler` | la misma | `php artisan schedule:work`, **una sola instancia**. |
| `mysql` | `mysql:8.4` | Volumen de datos; red interna solamente. |
| `firmador` | `eclipse-temurin:21-jre` + el JAR del MH montado | `java -Dspring.profiles.active=nonssl -jar svfe-api-firmador-2.0.0-exec.jar --server.port=8080`; certificado montado `:ro`. |
| `cloudflared` | `cloudflare/cloudflared` | `tunnel run`; el destino del túnel cambia de `127.0.0.1:80` a `http://web:80`. |

**Imagen de la app, en varias etapas:**
1. `node:22` corre `npm ci && npm run build`, como en `.github/workflows/ci.yml`. Así `public/build` sale siempre del repo y se acaba el CSS propio de producción.
2. `composer:2` corre `composer install --no-dev --optimize-autoloader`.
3. La final, `php:8.3-apache-bookworm`, lleva:
   - las extensiones de 2.2;
   - el **cliente MySQL 8.4** oficial (el `default-mysql-client` de Debian es MariaDB);
   - `curl` para el healthcheck;
   - el php.ini de 2.3;
   - todo el código con dueño `www-data` (uid 33).

**Arranque (entrypoint):**
- se ejecuta en cada contenedor PHP;
- corre `config:cache`, porque el `.env` se monta al arrancar y no existe al construir la imagen. `route:cache` y `view:cache` pueden ir al construir la imagen;
- corre `storage:link` si falta;
- **no** corre `migrate`.

**Comandos:** los `docker compose` de este documento van con `--env-file .env.compose` (o con `COMPOSE_ENV_FILES=.env.compose` en el entorno del host): compose exige las variables de MySQL y por defecto solo lee `.env`.

**Mismo usuario en todo:** web, worker, programador y comandos a mano corren como `www-data`. Por ejemplo: `docker compose exec -u www-data web php artisan ...`. Flysystem crea los archivos con 0600; si el worker corriera como root, la web no podría leer lo que él escribe.

**Zona horaria:** `TZ=America/El_Salvador` en todos los contenedores. El host sincroniza el reloj por NTP.

### 3.2 Redes

- **`backend`** (`internal: true`, sin salida a internet): `mysql` y el `firmador` (8080). Los contenedores `web`, `worker` y `scheduler` también están en esta red. El firmador no necesita internet para firmar.
- **`frontend`**: `web`, `worker`, `scheduler` y `cloudflared`. Tiene salida a internet y una **subred fija** (`172.30.0.0/24`) para darle a cloudflared una **IP fija** (172.30.0.10), que es lo único que va en `TRUSTED_PROXIES`. No se confía en toda la subred ni en su puerta de enlace (ver 3.6).
- **`consultas`** (se llama `consultas_base`; `internal: true`): solo `mysql`. Es para un servicio de solo lectura que vive en otro proyecto de compose y entra con su propio usuario de MySQL, que solo puede leer vistas. Va aparte de `backend` para que no alcance al firmador ni a la aplicación. Agregarla vuelve a crear el contenedor de `mysql`: unos segundos sin base, así que se despliega de noche.
- **`claude`** (`facturacion-claude`, `internal: true`, subred fija `172.30.1.0/24`): solo `web` y el puente de Claude, con la **IP fija** 172.30.1.10. Es la única que entra a `POST /api/claude/borradores` y `compose.yaml` se la pasa a `web` en `CLAUDE_PUENTE_IP`. Ahí `web` se llama también `facturacion.test`, porque Apache contesta 404 a otro nombre. Agregarla vuelve a crear `web`: unos segundos de corte.
- El puente vive en su propio compose y se une a `consultas` y a `claude` como redes externas (`external: true`): este compose se levanta primero, porque es el que las crea. El contenedor de Claude no entra en ninguna, y ni el firmador ni el túnel están ahí. Ver la [decisión 0012](decisiones/0012-borradores-que-deja-claude.md).
- Publicado en el host: **solo `80:80`**, y el `443` solo en la IP local del servidor (3.7). MySQL y el firmador van **sin `ports:`**.

### 3.3 Volúmenes

| Volumen | Montado en | Tipo |
|---|---|---|
| `app-storage` → `/var/www/html/storage` | web, worker, scheduler (**el mismo** en los tres) | volumen de Docker o carpeta del host |
| `/srv/facturacion/backups` → `/var/www/html/backups` | scheduler (y web, que muestra el estado) | **carpeta del host**, para que rclone la lea directo |
| `mysql-data` → `/var/lib/mysql` | mysql | volumen de Docker |
| `/srv/facturacion/certificados/produccion` → carpeta `uploads/` del firmador | firmador | carpeta del host, 0700, `:ro` |
| `.env` → `/var/www/html/.env` | web, worker, scheduler | archivo del host `:ro`, nunca dentro de la imagen; dueño `root:33` y `0640` |

Las rutas `/srv/facturacion/...` son una propuesta.

**Permisos del `.env` de Laravel en el host:** `chown root:33 /srv/facturacion/env/laravel.env && chmod 0640 /srv/facturacion/env/laravel.env`, y la carpeta `env/` con `chown root:33` y `chmod 0750`. **Nunca 0644**: dejaría `APP_KEY`, la clave de la base y los tokens legibles para cualquier usuario del host. Con `0600 root:root`, `www-data` (uid 33) no lo puede leer y Laravel arrancaría callado con la configuración por defecto; por eso el entrypoint corta el arranque y deja el motivo en `docker compose logs`.

### 3.4 Healthchecks y reinicio

- Todos los servicios con `restart: always`. Esto reemplaza los bucles de los `.bat` y las tareas de Windows. **No** `unless-stopped`: ante un corte, NUT corre `docker compose stop` y apaga, y con `unless-stopped` nada volvería a arrancar con el host. Para dejar algo parado a propósito durante un reinicio se usa `docker compose down`.
- **Comprobaciones de salud:**
  - `mysql`: `mysqladmin ping`;
  - `firmador`: `GET http://localhost:8080/firmardocumento/status`. La imagen JRE puede no traer `curl`; hay que comprobarlo o agregarlo;
  - `web`: `curl -fsS http://localhost/up`;
  - `worker` y `scheduler`: no hay un comando de salud propio en el repo. Su señal de vida ya la vigilan `SaludPublica::cola()` y la alerta `TrabajosFallidos`; no se inventa nada nuevo.
- `web`, `worker` y `scheduler` arrancan con `depends_on: condition: service_healthy` de `mysql` y `firmador`.
- `stop_grace_period`: amplio en `mysql` (por ejemplo 60 s) para que se apague limpio. En `worker`, el trabajo que se esté ejecutando puede cortarse; como tiene un solo intento, queda como fallido y se relanza a mano.

### 3.5 `compose.yaml`

El archivo real está en la raíz del repo (`compose.yaml`), con `compose.local.yaml` para una máquina de prueba. Lo que sigue es el borrador original, que se deja como referencia del diseño; donde difieran, manda el archivo.

```yaml
services:
  web:
    image: facturacion-app:${APP_IMAGE_TAG}
    restart: always
    ports: ["80:80"]
    env_file: .env.compose        # solo variables de compose; el .env de Laravel va montado
    environment: { TZ: America/El_Salvador }
    volumes:
      - app-storage:/var/www/html/storage
      - /srv/facturacion/backups:/var/www/html/backups
      - /srv/facturacion/env/laravel.env:/var/www/html/.env:ro
    networks: [frontend, backend]
    depends_on:
      mysql: { condition: service_healthy }
      firmador: { condition: service_healthy }
    healthcheck: { test: ["CMD", "curl", "-fsS", "http://localhost/up"], interval: 30s }

  worker:
    image: facturacion-app:${APP_IMAGE_TAG}
    command: php artisan queue:work --tries=3 --sleep=3 --timeout=60 --max-time=3600
    user: www-data
    # mismos volumes, environment, networks y depends_on que web; sin ports

  scheduler:
    image: facturacion-app:${APP_IMAGE_TAG}
    command: php artisan schedule:work
    user: www-data
    # mismos volumes, environment, networks y depends_on que web; sin ports

  mysql:
    image: mysql:8.4
    restart: always
    volumes: [mysql-data:/var/lib/mysql]
    networks: [backend]
    stop_grace_period: 60s
    healthcheck: { test: ["CMD", "mysqladmin", "ping", "-h", "localhost"], interval: 15s }

  firmador:
    image: eclipse-temurin:21-jre
    restart: always
    working_dir: /firmador
    command: java -Dspring.profiles.active=nonssl -jar svfe-api-firmador-2.0.0-exec.jar --server.port=8080
    volumes:
      - /srv/facturacion/firmador/jar:/firmador:ro
      - /srv/facturacion/certificados/produccion:/firmador/uploads:ro
    networks: [backend]

  cloudflared:
    image: cloudflare/cloudflared:<versión fija>
    restart: always
    command: tunnel run
    environment: { TUNNEL_TOKEN: ${CLOUDFLARED_TOKEN} }
    networks: [frontend]

networks:
  frontend: { ipam: { config: [{ subnet: 172.30.0.0/24 }] } }
  backend: { internal: true }

volumes:
  app-storage:
  mysql-data:
```

Resuelto en `compose.yaml`:
- el JAR va en `/opt/firmador` (`:ro`) y la carpeta de trabajo es `/trabajo`, del contenedor; el certificado se monta en `/trabajo/uploads` (`:ro`). Así el firmador puede escribir registros sin tocar lo montado. Falta probarlo con el JAR real (fase C);
- cloudflared fijo en `2026.10.0`, con IP fija 172.30.0.10;
- la imagen `eclipse-temurin:21-jre` trae `curl`, así que el healthcheck del firmador funciona sin agregar nada.

### 3.6 Lo que queda en el host Linux, fuera de Docker

- **Tailscale:** SSH de despliegue en el host. Tailscale Serve **no** puede seguir hacia `127.0.0.1:80` como proxy de confianza: lo que entra por el puerto publicado llega a Apache con la IP de la puerta de enlace de Docker (172.30.0.1), y por esa misma IP pueden llegar equipos de la red local cuando pasa por `docker-proxy`. Confiar en ella dejaría a cualquiera de la oficina inventarse la IP (y saltarse el límite de intentos) o fingir HTTPS. Por eso `TRUSTED_PROXIES` lleva **solo** la IP fija de cloudflared. La única salida válida (P16):
  - **Recomendada:** contenedor `tailscale/tailscale` en la red `frontend` con IP fija (por ejemplo 172.30.0.11), `TS_SERVE_CONFIG` hacia `http://web:80`, y esa IP agregada a `TRUSTED_PROXIES`. Es un nodo nuevo de Tailscale, aparte del SSH del host. Su nombre `.ts.net` va en `APACHE_HOSTS_EXTRA`.
  - **Mínima (no sirve sola):** dejar Tailscale Serve del host hacia `127.0.0.1:80` sin confiar en él no alcanza. Laravel ve el pedido como HTTP y arma en `http://` las direcciones del CSS y el JS de Vite, de los formularios y de las redirecciones. El navegador las bloquea dentro de la página https y la app se ve rota. Solo andaría forzando la URL raíz o `ASSET_URL` a `https://<nombre>.ts.net`, lo que rompe la entrada por la red local y por el dominio público. No se recomienda.
  - Confiar en la puerta de enlace solo valdría con `userland-proxy: false` en el daemon y comprobando que una conexión desde otro equipo de la red local llega con su propia IP. No se recomienda.
- **rclone, por cron del host:**
  - sube `/srv/facturacion/backups`;
  - sube `storage/app/private`, sin `paquetes/`, `backup-temp/` ni `diagnostico-concurrencia/`;
  - sube `storage/app/templates`;
  - la configuración y el remoto se vuelven a crear en Linux; lo hace Melqui.
- **UPS con NUT:** ante un corte largo, `upsmon` corre `docker compose stop` (para que MySQL se apague limpio) y después apaga el equipo. Al volver la luz, `restart: always` levanta todo cuando arranca Docker, sin entrar a nadie. Con el 443 de la red local, eso vale solo con el paso 0 de 3.7: sin él, si el router vuelve más tarde que el servidor, `web` no arranca, con el 80 incluido. Falta confirmar el modelo de UPS y si tiene conexión USB (P14).
- **Reloj:** NTP del sistema. Hay que confirmar la hora antes del primer DTE (riesgo R9).
- **Rotación de logs:** si se cambia `LOG_CHANNEL` a `daily` no hace falta en el host. Si no, `logrotate` sobre `storage/logs`.
- **Cortafuegos:** solo el 80 y el 443 en la red local. Docker escribe sus propias reglas de iptables y puede saltarse las de `ufw`, así que hay que revisar el resultado con un escaneo desde otra máquina.

### 3.7 HTTPS de la red local (contingencia sin internet)

Sin internet, las PC de la oficina entran al servidor por `https://<IP local>`, que es `CONTINGENCIA_URL_LOCAL` (decisión 0006 §1.1). Por `http://` el navegador no guarda la cookie de sesión segura y no se puede iniciar sesión. En Windows lo resuelve un vhost de Apache con un certificado autofirmado y una regla del cortafuegos. En Linux lo hace el contenedor `web` en el 443.

**Cómo funciona:**

- La imagen trae `mod_ssl`, pero **ningún certificado**. El certificado y la llave están solo en el host y se montan de solo lectura en `web`; el worker y el programador no los ven.
- El 443 se abre solo si están las cuatro cosas: `lan.crt` y `lan.key` en `LAN_TLS_DIR`, `WEB_IP_LAN` y `LAN_SUBNET`. Lo decide el entrypoint de `web` cada vez que arranca. Además comprueba que la llave sea la del certificado, que no tenga contraseña y que Apache acepte la configuración.
- **Si falta algo o algo está mal, el 443 queda cerrado y el 80 arranca igual.** El motivo sale en `docker compose logs web` como «HTTPS de la red local apagado». Sin certificado ni variables no avisa nada: es lo normal en una máquina de prueba.
- compose publica el 443 **solo en `WEB_IP_LAN`**. Sin esa variable lo deja en un puerto al azar de `127.0.0.1` del servidor: nadie de la red llega y no choca con otro programa del servidor que use el 443. compose no tiene puertos que existan solo con una variable, salvo con otro archivo; así no hace falta acordarse de un `-f` más en cada comando.
- Apache atiende el 443 solo para la red de la oficina (`LAN_SUBNET`): desde otra IP responde 403. Acepta la misma lista de `Host` que el 80 más la IP local (`WEB_IP_LAN`); con otro Host responde 404.
- **Laravel no cambia.** El pedido llega por HTTPS directo a Apache, sin proxy: `isSecure()` es verdadero, la cookie `Secure` se guarda y el CSRF anda. Los enlaces se arman con la IP por la que se entró. En el `.env` de Laravel, `SESSION_DOMAIN` tiene que estar vacío: una cookie atada al dominio público no se guarda al entrar por IP.

**En el servidor, una vez** (192.0.2.10 y 192.0.2.0/24 son ejemplos; van la IP y la red reales):

```sh
# 0. OBLIGATORIO antes de poner WEB_IP_LAN: que Docker pueda publicar el 443 en esa IP
#    aunque el servidor todavía no la tenga. Después de un corte de luz, el router puede
#    volver más tarde que el servidor. Sin esto, Docker no publica el puerto, web no
#    arranca (con el 80 incluido) y no lo vuelve a intentar hasta que alguien entre.
#    Solo deja escuchar en una IP que todavía no llegó; no abre ningún puerto.
echo 'net.ipv4.ip_nonlocal_bind = 1' | sudo tee /etc/sysctl.d/90-facturacion-ip-lan.conf
sudo sysctl --system > /dev/null
cat /proc/sys/net/ipv4/ip_nonlocal_bind               # 1

# 1. Certificado autofirmado con la IP en subjectAltName, válido por 825 días. La llave
#    va sin contraseña: Apache arranca solo, sin nadie que la escriba. Las tres últimas
#    líneas de openssl lo marcan como certificado de servidor y no de autoridad (sin
#    ellas, OpenSSL 3 lo hace de autoridad, Apache avisa y algún navegador puede negarse).
#    Con rutas completas y sin cd: la carpeta queda de root y sin root no se entra.
D=/srv/facturacion/tls                                # la carpeta de LAN_TLS_DIR
sudo install -d -m 0750 "$D"
sudo openssl req -x509 -newkey rsa:3072 -sha256 -days 825 -noenc \
    -keyout "$D/lan.key" -out "$D/lan.crt" \
    -subj "/CN=192.0.2.10" -addext "subjectAltName=IP:192.0.2.10" \
    -addext "basicConstraints=critical,CA:FALSE" \
    -addext "keyUsage=critical,digitalSignature,keyEncipherment" \
    -addext "extendedKeyUsage=serverAuth"
sudo chmod 0600 "$D/lan.key"
sudo chmod 0644 "$D/lan.crt"
sudo openssl x509 -noout -enddate -in "$D/lan.crt"    # anotar el vencimiento

# 2. En .env.compose:
#      WEB_IP_LAN=192.0.2.10
#      LAN_SUBNET=192.0.2.0/24
#    LAN_TLS_DIR solo si la carpeta no es /srv/facturacion/tls.

# 3. Desde la carpeta de compose.yaml y .env.compose: recrear web y revisar.
ip -4 -o addr | grep -w 192.0.2.10                    # la IP tiene que ser del servidor
docker compose --env-file .env.compose up -d web
docker compose --env-file .env.compose logs web | grep 'red local'   # sin avisos
docker compose --env-file .env.compose ps web         # con 192.0.2.10:443->443/tcp
```

- La llave queda de `root` con `0600`. Apache la lee al arrancar, como root, antes de pasar a `www-data`. Nunca va al repo ni a la imagen: `.gitignore` y `.dockerignore` excluyen `*.crt` y `*.key`.
- Apache avisa `AH01909` al arrancar: el certificado nombra la IP y no `facturacion.test`. Es normal.
- **Renovarlo** antes del vencimiento: repetir el paso 1 y `docker compose restart web`. Un certificado nuevo hace que cada PC tenga que aceptar el aviso otra vez.

**En las 3 PC de la oficina, una vez:** abrir el favorito «Facturación (sin internet)» (`https://<IP local>`). El navegador avisa que el certificado no es de confianza: «Avanzado → Continuar». Después se inicia sesión como siempre. El aviso puede volver al reiniciar el navegador o con el tiempo, y se acepta igual. Conviene hacerlo en las 3 antes de necesitarlo, en el ensayo de la decisión 0006.

**Cuidado:**

- **Sin el paso 0, `WEB_IP_LAN` puede tumbar el 80.** Si el servidor no tiene esa IP cuando arranca Docker, Docker no puede publicar el puerto y **`web` no arranca, con el 80 incluido**. `restart: always` no lo reintenta: solo levanta un contenedor que se cayó después de arrancar. Pasa si el router vuelve más tarde que el servidor después de un corte, si el DHCP le dio otra IP o si está mal escrita.
- Con el paso 0, una IP equivocada ya no tumba el 80, pero el 443 no responde; por eso el `grep` y el `ps` del paso 3. La reserva de DHCP, que ya hace falta por los ESP32 (R10), evita que la IP cambie.
- Si `web` alguna vez no arrancó por el puerto, se levanta con `docker compose --env-file .env.compose up -d --force-recreate web`. Un `up -d` o un `restart` sin `--force-recreate` lo dejan corriendo **sin ningún puerto publicado**, ni siquiera el 80. El healthcheck se hace dentro del contenedor y sigue sano: en `ps` lo que falta es `0.0.0.0:80->80/tcp`.
- Con `WEB_IP_LAN`, el 443 de esa IP tiene que estar libre: si otro programa del servidor ya escucha en el 443, `web` no arranca. Se ve en el primer `up`.
- `LAN_SUBNET` **nunca** incluye una red de Docker (172.16.0.0/12). Por la puerta de enlace de `frontend` (172.30.0.1) llega lo que pasa por el proxy de Docker, por ejemplo una conexión desde el propio servidor. Con Docker Engine en Linux, las PC de la oficina deberían llegar con su propia IP; falta confirmarlo desde una PC. Si una recibe 403, la IP con que llegó está en `docker compose logs web`.
- En Docker Desktop todo llega con la IP de la puerta de enlace. Para probar ahí, `LAN_SUBNET` es esa IP (ver «Cómo levantarlo en una máquina de prueba»).

**Comprobado el 09/11/2026** en Docker Desktop, con `compose.local.yaml`, un MySQL nuevo y vacío (migraciones y el administrador inicial) y un certificado de prueba en `tmp/`:

- `https://localhost:<puerto>/up` da 200, y también entrando por IP sin SNI, como un navegador (`Host: 192.0.2.10`).
- `/login` deja las cookies de sesión y `XSRF-TOKEN` con `secure`. El formulario apunta a `https://192.0.2.10/login`. Sin token, el POST da 419. Con token y clave, 302 a `/dashboard`, que con esa sesión da 200 y carga el CSS desde `https://192.0.2.10`.
- Desde una IP fuera de `LAN_SUBNET` da 403: la del equipo cuando no está en la lista y la de otro contenedor. Con un `Host` que no está en la lista da 404, igual que el 80. TLS 1.1 no conecta; 1.2 y 1.3 sí.
- Sin certificado, sin `LAN_SUBNET`, con la llave de otro certificado, con la llave con contraseña o con `LAN_SUBNET` inválida, el 443 queda cerrado, el motivo sale en los registros y el 80 responde 200 con `web` sano. Sin nada configurado, no avisa. Sin el control del entrypoint, Apache no arrancaba con esa llave ni con la de contraseña, aunque `apache2ctl -t` decía «Syntax OK».
- El 80 sigue igual: mismos vhost (`apache2ctl -S`), `/up` y `/login` en 200, Host ajeno en 404. La imagen no trae `/etc/facturacion` ni certificados, y el worker no ve la carpeta del certificado.
- Por el 443, `/.htaccess` da 403, igual que por el 80, y `/robots.txt` da 200. Lo cierra `AuthMerging And`. Sin esa línea, el `Require ip` reemplaza el `Require all denied` de los `.ht*` de `apache2.conf`, y `/.htaccess` da 200 desde la red de la oficina.
- El paso 0, en un Docker Engine 29.9.3 de Linux aislado (Docker dentro de Docker), con los puertos de `compose.yaml` y un servidor mínimo en lugar de la app:
  - sin el paso 0 y sin la IP, `up` falla con «cannot assign requested address». Después de reiniciar el motor sin la IP, `web` queda detenido y el 80 no responde: ni un minuto después ni cuando llega la IP;
  - después de esa falla, `up -d` y `restart` dejan a `web` corriendo sin ningún puerto; `up -d --force-recreate` lo arregla;
  - con el paso 0, `web` arranca sin la IP con el 80 y vuelve solo después de reiniciar el motor. Cuando llega la IP, el 443 responde en ella desde otro equipo; en otra IP del servidor sigue cerrado.
- El paso 1 de 3.7, corrido como root en un contenedor Linux y desde otra carpeta, deja `lan.crt` y `lan.key` (pareja, la llave en `0600`) solo en `/srv/facturacion/tls`. En Git Bash de Windows, con `MSYS_NO_PATHCONV=1`, genera el certificado de prueba.

---

## 4. Qué cambia en el repo y qué es solo configuración

### 4.1 Cambios de código necesarios

| Archivo | Cambio | Motivo |
|---|---|---|
| `bootstrap/app.php` (l. 53-60) | **Hecho.** La lista sale de `TRUSTED_PROXIES` (`config/trustedproxy.php`, `App\Support\Sistema\ProxiesDeConfianza`): por defecto `127.0.0.1`, como hoy; comodines, redes /0 o valores inválidos vuelven al defecto. En Linux: solo la IP fija de cloudflared | En Docker, cloudflared y Tailscale Serve llegan desde otra IP. Si no se cambia, `isSecure()` da falso y se apaga el login de Cloudflare Access; el límite de intentos de login y de los lectores trata a todos como una sola IP, y el lector queda anotado con una IP equivocada |
| `tests/Feature/Seguridad/SesionesYAccesoTest.php` (l. 173 en adelante) | **Hecho.** Casos de proxy de confianza, origen no confiable y comodín rechazado | Lo exige la regla de pruebas para seguridad |
| `routes/console.php` | **Hecho.** `backup:mysql-diario --origen=automatico` a las 02:00, registrado solo con `BACKUP_DIARIO_PROGRAMADO=true` (P5) | Hoy lo dispara una tarea de Windows, que en Linux no existe |
| `app/Http/Controllers/Facturacion/PreparacionProduccionController.php` (l. 124-125) | **Hecho.** El texto nombra `start-queue.bat` (Windows) y `docker compose` (Linux) | Solo es un mensaje, pero en Linux confunde |
| `scripts/backup-restore-test.bat` | **Hecho:** `scripts/linux/backup-restore-test.sh` (se corre dentro del contenedor web) | El actual usa `mysql.exe` y PowerShell; la prueba de restauración tiene que existir en Linux |
| `app/Console/Commands/BackupMysqlDiarioCommand.php` (l. 124-141) | **Solo si falla:** pasar la contraseña con `--defaults-extra-file` temporal en lugar de `MYSQL_PWD` | `MYSQL_PWD` está obsoleta en MySQL 8; hay que comprobar en la fase C si el cliente 8.4 todavía la acepta |

### 4.2 Archivos nuevos del repo (Docker)

- `Dockerfile` (varias etapas, 3.1) y `.dockerignore` (excluir `.env`, `storage/`, `backups/`, `resources/firmador/`, `node_modules/`, `vendor/`, `*.crt`, `*.p12`, `*.key`, `*.pem`).
- `compose.yaml`, más `.env.compose.example` con nombres de variables y sin valores.
- `docker/apache/facturacion.conf`, a partir de `docs/apache/facturacion.conf.example`:
  - `ServerName facturacion.test`;
  - el dominio público como `ServerAlias`;
  - un vhost por defecto para la IP de la red local y Tailscale;
  - el HTTPS de la red local en el 443 (3.7).
- `docker/apache/rendimiento.conf`: KeepAlive de 2 s en vez de 5, para que una conexión quieta no deje ocupado un proceso de Apache (prueba de carga del 16/11/2026).
- `docker/php/php.ini` (valores de 2.3).
- `docker/entrypoint.sh` (`config:cache` y `storage:link`, sin `migrate`).
- `docs/MIGRACION_LINUX_DOCKER.md` (este archivo) y una guía de despliegue en Linux que reemplace a `docs/DESPLIEGUE_SERVIDOR.md` y `docs/ARRANQUE_WINDOWS.md` cuando termine el cambio.

### 4.3 Cambios convenientes, no obligatorios

Se dejan anotados para no hacer de más:

| Archivo | Cambio | Motivo |
|---|---|---|
| `composer.json` | `"php": "^8.3"` y agregar `ext-bcmath`; `ext-imap` en `suggest` | Que la imagen falle al construir si falta una extensión, en vez de fallar en uso |
| `config/backup.php` | Destino de spatie al disco `backups` y quitar la entrada de ejemplo de `monitor_backups` (disco `s3`) | Hoy el ZIP queda dentro del mismo volumen que respalda |
| `package.json` | Quitar `@tailwindcss/vite` | Nadie lo usa (el proyecto está en Tailwind 3) |
| `ARQUITECTURA.md` | Cambiar 8113 por 8080 | Puertos viejos que llevan a configurar mal |

El filtro del Host lo hace Apache: en `docker/apache/facturacion.conf` el primer vhost responde 404 a todo Host que no sea `facturacion.test`, `localhost`, `APACHE_DOMINIO_PUBLICO` o los de `APACHE_HOSTS_EXTRA` (IP de la red local y nombre de Tailscale). Así nadie de la oficina puede mandar un Host ajeno para que Laravel arme enlaces hacia otro dominio. Como segunda barrera, el enlace de «olvidé mi contraseña» sale siempre con `APP_URL` (`AppServiceProvider`, con su prueba). `trustHosts` de Laravel queda descartado: no actúa en `local` ni en pruebas y repetiría la lista de Apache.

### 4.4 Solo configuración (`.env`, compose y host)

| Variable o ajuste | Valor en Linux |
|---|---|
| `DB_HOST` | `mysql` (nombre del servicio) |
| `DB_DUMP_PATH` | `/usr/bin` (en Windows era la carpeta de MySQL de Laragon; `BackupMysqlDiarioCommand` ya quita el `.exe` cuando no es Windows) |
| `BACKUP_DIARIO_ROOT` | `/var/www/html/backups` |
| `DTE_FIRMADOR_URL` | `http://firmador:8080/firmardocumento` |
| `SALUD_FIRMADORES` | solo `http://firmador:8080/firmardocumento/status` (el 8119 no se migra). Con las URL de Windows, `/salud` da 503 |
| `DTE_PDF_LOGO_PATH` | vacío (usa `public_path`) o una ruta Linux |
| `DB_QUEUE_RETRY_AFTER` | mayor que 3600 (por ejemplo 3700) |
| `TRUSTED_PROXIES` | `172.30.0.10` (cloudflared); más la IP fija del contenedor de Tailscale si se usa (3.6). Nunca la puerta de enlace ni la red de la oficina |
| `BACKUP_DIARIO_PROGRAMADO` | `true` (en Windows queda en `false`: lo corre su tarea de las 02:00) |
| `LOG_CHANNEL` / `LOG_STACK` | `daily`, porque hoy `laravel.log` no rota. **Pendiente:** el 11/11 quedó como estaba (`stack`) |
| SMTP (`MAIL_*`) | el que vale está en el Centro de Configuración (base), no en el `.env`. Un script propio que mande correo tiene que llamar a `ConfiguracionCorreoRuntime::aplicar()` |
| DNS del host y de Docker | resolutores que funcionen desde la oficina (el router no resolvía); en `/etc/docker/daemon.json`, `"dns"` |
| `APP_MAINTENANCE_DRIVER` | `cache` (va a la base y afecta a todos los contenedores) o dejar `file`, que ya se comparte en el volumen |
| `TZ` | `America/El_Salvador` en todos los contenedores |
| `APP_URL`, `SESSION_SECURE_COOKIE`, `GMAIL_REDIRECT_URI`, `CLOUDFLARE_ACCESS_*` | **los mismos de producción** si el dominio no cambia (P9). `APP_URL` tiene que ser el dominio público (`https://…`): el enlace de «olvidé mi contraseña» sale con él, y desde la red local se llega por Cloudflare |
| `SESSION_DOMAIN` | vacío: una cookie atada al dominio público no se guarda al entrar por la IP local (3.7) |
| `APACHE_DOMINIO_PUBLICO`, `APACHE_HOSTS_EXTRA` (`.env.compose`) | el dominio público; y la IP de la red local y el nombre `.ts.net`, separados por espacios. Otro Host recibe 404 |
| `WEB_IP_LAN`, `LAN_SUBNET`, `LAN_TLS_DIR` (`.env.compose`) | la IP del servidor en la red local, la red de la oficina y la carpeta con `lan.crt` y `lan.key` (3.7) |
| Destino del túnel en Cloudflare | `http://web:80` |
| Tailscale Serve | contenedor `tailscale` con IP fija hacia `http://web:80`, en `TRUSTED_PROXIES` (3.6); no `127.0.0.1:80` del host |
| Reserva de DHCP | la misma IP para el equipo (los ESP32 la tienen fija). El 11/11 se fijó en el host, sin reserva |

---

## 5. Fases

### Fase A — Preparar en el repo, sin tocar producción

1. Rama y PR propios, con issue en el tablero.
2. Escribir los archivos de 4.2 y el cambio de `trustProxies` con su prueba (4.1).
3. Decidir dónde va el respaldo diario (P5) y aplicarlo.
4. Construir la imagen y comprobar dentro de ella:
   - `php -m` muestra bcmath, gd, zip, imap, intl, pdo_mysql, pcntl, opcache y curl;
   - `iconv` convierte `Windows-1252` (prueba de una línea);
   - `mysqldump --version` es 8.4 y acepta `MYSQL_PWD`;
   - `php -i` muestra los límites de subida y la zona horaria esperados.
5. Correr la suite completa de PHPUnit **dentro del contenedor**, de una vez y sin banderas. Así se ven diferencias de mayúsculas o de comportamiento de Linux que no aparecen en Windows. Revisión previa: 928 clases contra PSR-4, los `use App\...` y 360 llamadas a vistas, sin problemas.
6. Se entrega sin desplegar.

**Estado (08/11/2026, rama `feat/docker-fase-a`):**

- Pasos 2 y 3 **hechos**: archivos de 4.2 (`Dockerfile`, `.dockerignore`, `compose.yaml`, `compose.local.yaml`, `.env.compose.example`, `docker/`), los cambios de 4.1 y P5 decidida. También `ext-bcmath` en `composer.json` (en el lock cambia solo `content-hash` y `platform`, sin tocar versiones) y `storage/framework/views` fuera del `content` de Tailwind.
- Paso 4 **comprobado** en la imagen final (PHP 8.3.36, Apache 2.4.68):
  - `php -m`: bcmath, gd, zip, imap, intl, pdo_mysql, pcntl, posix, Zend OPcache y curl. `composer check-platform-reqs` corre al construir: si falta una extensión, la imagen no se construye;
  - `iconv('Windows-1252', 'UTF-8', …)` convierte bien `ñ`, `é` y `€`;
  - `mysqldump` 8.4.13 (cliente oficial de MySQL, con huella de la clave comprobada). `MYSQL_PWD` **sigue funcionando** contra `mysql:8.4`: `backup:mysql-diario` dejó su `.sql` con «Dump completed» y su SHA-256. `BackupMysqlDiarioCommand` no se cambió;
  - `upload_max_filesize` 12M, `post_max_size` 110M, `memory_limit` 512M, `date.timezone` America/El_Salvador, opcache activo sin `validate_timestamps`;
  - el código es de `root` y `www-data` no lo puede escribir (`touch public/index.php` da «Permission denied»); `www-data` solo escribe en `storage/`, `backups/`, `bootstrap/cache` y `bootstrap/views`. La imagen no trae `.env`, `storage/`, certificados, `auth.json` ni Composer, tampoco en subcarpetas (los patrones de secretos de `.dockerignore` llevan `**/`);
  - el entrypoint corta el arranque si `www-data` no puede leer el `.env`; Apache responde 404 a un Host que no está en la lista; todo con `restart: always`.
- Probado con `compose.local.yaml` (MySQL propio y vacío, firma simulada): `/up` y `/login` responden 200; worker y programador corren como `www-data` (uid 33); un archivo que escribe el worker lo lee la web; `schedule:list` muestra el respaldo solo con `BACKUP_DIARIO_PROGRAMADO=true`; `scripts/linux/backup-restore-test.sh` restauró un `.sql` y un `.zip` en una base `_restore_test` y la borró.
- Comprobado en Docker Desktop: lo que entra por el puerto publicado desde el propio equipo llega a Apache con la IP de la puerta de enlace (172.30.0.1). Por eso no se confía en ella (3.6).
- Paso 5 **pendiente**: la suite completa la corre la sesión coordinadora. Por ahora pasaron dentro del contenedor las pruebas tocadas y vecinas (126 pruebas).
- `php artisan tinker` como `www-data` necesita `-e HOME=/tmp` (psysh quiere escribir en `/var/www/.config`).

#### Cómo levantarlo en una máquina de prueba

En una máquina con Docker, sin firmador real, sin túnel y sin datos reales. Los archivos de `tmp/` no se versionan.

```sh
# 1. Variables de compose y .env de Laravel solo para esta prueba.
mkdir -p tmp/docker-local
cp .env.compose.example tmp/docker-local/compose.env
cp .env.example tmp/docker-local/laravel.env
#    compose.env: LARAVEL_ENV_FILE=./tmp/docker-local/laravel.env, WEB_PUERTO_LOCAL (8088
#    si el 80 está ocupado) y MYSQL_DATABASE/USER/PASSWORD/ROOT_PASSWORD inventadas.
#    laravel.env: APP_KEY (php artisan key:generate --show o `openssl rand -base64 32`
#    con el prefijo base64:), DB_HOST=mysql y DB_DATABASE/USERNAME/PASSWORD iguales a
#    las de MySQL, BACKUP_DIARIO_ROOT=/var/www/html/backups, DB_QUEUE_RETRY_AFTER=3700.

# 2. Construir y levantar (web, worker, programador y MySQL).
C="docker compose -p facturacion-local --env-file tmp/docker-local/compose.env -f compose.yaml -f compose.local.yaml"
$C up -d --build

# 3. Crear las tablas en ESE MySQL (base nueva y aislada; nunca contra otra base).
$C exec -u www-data web php artisan migrate

# 4. Comprobar.
curl -I http://localhost:8088/up
$C exec scheduler php artisan schedule:list
$C run --rm -e BACKUP_DIARIO_PROGRAMADO=true scheduler php artisan schedule:list

# 5. (Opcional) HTTPS de la red local (3.7), en https://localhost:8443 de este equipo.
#    El certificado va en tmp/docker-local/tls (no se versiona): el paso 1 de 3.7 con
#    D=tmp/docker-local/tls y sin sudo. El paso 0 acá no hace falta. En Git Bash de
#    Windows, antes: export MSYS_NO_PATHCONV=1 (si no, Git Bash cambia "/CN=192.0.2.10"
#    por una ruta de Windows y openssl falla); en WSL o Linux no hace falta. En Windows,
#    install avisa que no puede cambiar los permisos de la carpeta: no importa.
#    compose.env: WEB_IP_LAN=192.0.2.10 (acá solo cuenta como Host: el 443 va a
#    127.0.0.1:8443) y LAN_SUBNET con la IP con que llega curl a Apache. En Docker
#    Desktop es la puerta de enlace de la red frontend, 172.30.0.1.
$C up -d web
curl -k https://localhost:8443/up                              # 200
curl -k https://127.0.0.1:8443/up -H 'Host: 192.0.2.10'        # 200, como un navegador por IP
curl -k https://127.0.0.1:8443/up -H 'Host: otro.example'      # 404

# Pruebas filtradas dentro del contenedor (SQLite en memoria, como la CI).
docker build --target test -t facturacion-app:test .
docker run --rm facturacion-app:test php vendor/bin/phpunit --filter SesionesYAccesoTest

# Bajar todo; -v borra también los volúmenes de esta prueba.
$C down -v
```

### Fase B — Reconciliar el servidor con git (solo lectura en producción)

**Ya hecho el 08/11/2026** (inventario de solo lectura contra `4409fa6b`; el detalle con datos reales queda fuera del repo):

- **Código.** De 1635 archivos versionados, 1579 son iguales, 38 distintos y faltan 18.
  - `firmador-auto.bat` **va adelante de git**: tiene el arreglo AF_UNIX (`SOCK_DIR` y `-Djdk.net.unixdomain.tmpdir`). Hay que traerlo a git antes de igualar.
  - Las vistas `exportaciones/clientes/index` y `show` del servidor llaman a un método que ya no existe, pero son código muerto: esas rutas redirigen a la ficha del cliente y responden bien (comprobado con GET el 08/11). Se igualan con git sin apuro.
  - La función de importar y auditar correos enviados de Cobros (13 archivos y la migración `2026_09_25_120000`) **nunca se desplegó**. Decisión de Melqui: desplegarla o quitarla de git.
  - El resto son textos con datos reales que git ya limpió, copias `.backup` y scripts sueltos para descartar.
- **CSS.** A producción no le falta nada que git necesite. Tiene 84 clases de más que salen de vistas compiladas viejas, porque `tailwind.config.js` incluye `storage/framework/views`. **Un build limpio desde git sirve.** Conviene sacar esa ruta del `content` de Tailwind.
- **Variables.** El servidor usa `COBROS_INICIO_SEGUIMIENTO`, `DTE_NC_VERSION`, `LOG_DAILY_DAYS`, `PPQ_CLIENTE_DEFAULT_ID`, `PPQ_QUEDAN_SALAS_CONFIRMADAS` y `RUTAS_ENTREGAS_DESDE`, que faltan en `.env.example`. Varias rutas por defecto de config/ son de Windows (`BACKUP_DIARIO_ROOT`, `COBROS_TXT_CARPETA`, `*_STORAGE_DIR`).
- **Procesos.** Todos corren como tareas de Windows con SYSTEM, no como servicios:
  - **el programador sí corre** (`schedule:run` cada minuto; responde P1, así que R1 no aplica);
  - el worker es `scripts\windows\queue-worker-auto.bat` (responde P3);
  - el firmador del 8080 arranca con `firmador-auto.bat`;
  - el respaldo diario es a las 02:00 y rclone a las 02:30.
- **Firmadores.** El de 8119 (`signer-mh`, javaw) arranca desde la carpeta Inicio del usuario (responde en parte P2). `resources/firmador/` (unos 380 MB, con el certificado) no está en git y trae variantes `dockerConSSL`, `dockerSinSSL` y `svfe-api-firmador` (responde en parte P13).
- **Servicios y versiones.** Apache, MySQL **8.4** (responde P6: la vuelta atrás con un volcado 8.4 es viable), cloudflared, sshd y Tailscale, como servicios de Windows.
- **Equipo:** un solo disco NVMe de 512 GB. La revisión de seguridad del equipo (P14 y P17) se lleva aparte, **fuera de este repo público**.
- **Otros proyectos en la misma máquina:** `ControlTomas` (su propio `schedule:run`) y un respaldo de `RestaurantePOS`.
  - `RestaurantePOS` **no se migra** (decisión de Melqui, 08/11).
  - `ControlTomas` **tampoco se migra**: no se usa (decisión de Melqui, 08/11). Se borra con Windows.

Lo que sigue de esta fase:

1. **Inventario de lo que hay en producción.** Sacar un listado con hash SHA-256 de todos los archivos del código y compararlo con `origin/master`. Las notas de despliegue ya registran clases que **solo existen allá**: el Rutas viejo (`BandejaDocumentos`, `Custodia*`). Clasificar cada diferencia:
   - (a) ya está en git;
   - (b) hay que traerla a git;
   - (c) se descarta.
   Cada decisión va a su PR.
2. **CSS propio.** Bajar el `public/build` de producción y compararlo con un `npm run build` del repo. Buscar las clases que usan las vistas y no existen en uno u otro (antecedente: PR #218 y `CHANGELOG.md:213`). El build nuevo tiene que verse igual o mejor; se revisa en claro y oscuro, en celular y escritorio, según la guía de pantallas.
3. **Estado de la base.** Comparar `php artisan migrate:status` de producción con las migraciones del repo. Tienen que coincidir antes del cambio, porque el día del cambio no se corren migraciones.
4. **Datos de operación que faltan:** responder P1, P2, P3, P4, P6, P7, P8, P10 y P12 leyendo el servidor (tareas de Windows, servicios, `php -m`, `php.ini`, la configuración de Laragon y de MySQL, cloudflared, Tailscale Serve y el contenido de `resources/firmador/`). Sin cambiar nada.
5. Medir el tamaño de `storage/app/private`, de `backups/` y de la base, para estimar cuánto tarda la copia del día del cambio.

### Fase C — Ensayo completo en otra máquina con datos inventados

1. Instalar Linux y Docker en una máquina de prueba. Base aislada creada desde cero con las migraciones y datos inventados. **No** usar la base de desarrollo del usuario.
2. Firma:
   - `DTE_FIRMADOR_MOCK=true`, o el firmador con el **certificado de pruebas** contra `apitest`;
   - `DTE_TRANSMISION_DRY_RUN=true` / `DTE_MODO_OPERACION=paralelo` cuando no se transmita a pruebas;
   - **nunca** el certificado de producción.
3. Lista de comprobación:
   - Login normal por IP y por `facturacion.test`. Login por Cloudflare Access con un túnel de prueba, si se puede, para confirmar `isSecure()` y la IP real en el límite de intentos.
   - `/up` y `/salud` en verde, con el firmador del 8080.
   - `php artisan dte:firma-check` y una firma de prueba de punta a punta.
   - PDF de un DTE (dompdf y fuentes) y un Excel (phpspreadsheet).
   - Importar un archivo en `Windows-1252` (conciliación PPQ y carga de personal).
   - Subir un archivo de 10 MB en Gastos y la foto de un gasto de ruta.
   - Cola: enviar un correo de prueba con `MAIL_MAILER=log` y generar un paquete de contabilidad. La web descarga el ZIP que escribió el worker (mismo volumen y mismo usuario).
   - Programador: comprobar que cada tarea corre a su hora en `America/El_Salvador` y que los interruptores se respetan.
   - `backup:mysql-diario` deja su `.sql` con SHA-256 en `respaldo_ejecuciones`. `backup:run` termina bien. `scripts/linux/backup-restore-test.sh` restaura en una base `_restore_test`.
   - Lector: simular con `curl` un `ping` y un `marcar` hacia `IP:80` con `Host: facturacion.test` y los encabezados `X-Dispositivo`/`X-Dispositivo-Token` de un lector de prueba. Si hay un ESP32 de banco, probarlo de verdad.
   - IMAP contra un buzón de prueba, si existe. Si no, al menos `imap_open` cargada.
   - Reiniciar el host **sin monitor ni teclado y sin iniciar sesión**: todo vuelve solo y en orden, y se entra por SSH.
   - Simular un corte de luz (desenchufar) y comprobar que enciende solo y que todo vuelve.
   - `docker compose stop` y después reiniciar el host (lo que hace NUT, sin UPS): todo vuelve solo.
   - Encender el servidor con el router apagado y prenderlo unos minutos después: `web` arranca solo con el 80 y, cuando llega la IP, el 443 responde en `WEB_IP_LAN`, sin entrar al servidor (paso 0 de 3.7).
   - Corte real con NUT cuando haya UPS (P14).
   - Tailscale: el contenedor `tailscale` con IP fija en `TRUSTED_PROXIES` sirve la app por `https://<nombre>.ts.net` con CSS, JS y formularios en https (P16).
   - Escaneo de puertos desde otra máquina: solo responden el 80 y el 443 (3.7).
4. Anotar cada falla y su arreglo en este documento antes de pasar a D.

**Resultado del ensayo del 08/11/2026.** Se hizo en Debian 13 dentro de WSL2, con systemd y Docker Engine nativo, en la PC de desarrollo. Usó `compose.yaml` más un archivo de ensayo que deja afuera el firmador y cloudflared, porque no hay JAR ni token. Hubo firma simulada, sin transmisión, con `MAIL_MAILER=log` y una base nueva solo con catálogos, roles y el administrador.

- **Salieron bien:**
  - login y filtro de Host;
  - `/up` y `/salud`;
  - proxies: desde otro contenedor no se puede falsificar `X-Forwarded-*`;
  - lector simulado (`ping` y `marcar`);
  - solo el puerto web publicado;
  - `imap`;
  - CCF firmado con el mock, su PDF y un Excel;
  - importación en Windows-1252;
  - 10 MB en Gastos y fotos webp y jpg (11 MB se rechaza con el mensaje de la app);
  - permisos de lo guardado;
  - cola y ZIP del worker descargado por la web;
  - programador con sus horas;
  - `backup:mysql-diario` con SHA-256;
  - `backup-restore-test.sh`;
  - hora de El Salvador en todos los contenedores;
  - apagado y corte de luz simulados: todo volvió solo, y con `down` queda apagado.
- **Fallas encontradas y arregladas:**
  - el worker y el programador no se detenían con `stop` (la imagen trae `SIGWINCH`): ahora llevan `stop_signal: SIGTERM`, y el programador además `init: true`;
  - con `BACKUP_ARCHIVE_PASSWORD` vacía, spatie igual cifraba el ZIP: ahora vacía quiere decir sin cifrar;
  - la CSP global pisaba la `sandbox` de los archivos de Gastos. Pasa también en Windows y va en su propio PR.
- **A tener en cuenta:** en una base nueva el worker se reinicia hasta que corren las migraciones, porque falta la tabla `cache`. Hay que levantar primero `mysql` y `web`, migrar, y después el worker.
- **Quedó para el servidor real o para la fase D:** firmador y cloudflared reales, Tailscale (P16), permisos reales del `.env`, NUT y BIOS.

### Fase D — Ensayo de restauración con una copia real, en aislado

1. Melqui lleva a mano a la máquina de ensayo una copia reciente: volcado de la base, `storage/app/private`, `storage/app/templates`, `.env` y certificados. Nadie más la toca y no sale de esa máquina.
2. **Aislamiento total:**
   - todas las redes de compose con `internal: true` (sin salida a internet);
   - sin `cloudflared`;
   - sin el puerto 80 publicado en la red de la oficina;
   - `DTE_TRANSMISION_DRY_RUN=true`, `MAIL_MAILER=log`, `ALERTAS_ENABLED=false`, `DOCUMENTOS_RECIBIDOS_AUTO_SYNC=false`;
   - los ajustes automáticos que viven en la base (PPQ, cobros, gastos) **no se cambian**: no se crean el `scheduler` ni el `worker`. Se levanta solo `docker compose up -d mysql web` (el firmador viene por `depends_on`), y las pruebas de cola se hacen con `docker compose run --rm worker php artisan queue:work --once`. Si ya se crearon, se quitan con `docker compose rm -sf scheduler worker` y no con `stop`: con `restart: always` volverían a arrancar al reiniciar la máquina y cambiarían la copia.
   Así no se renueva ningún token de Gmail, no se manda ningún correo, no se transmite nada y no se pisa ningún correlativo.
3. Medir el tiempo de toda la restauración: copiar, importar, `chown -R 33:33`, levantar. Ese tiempo define la ventana del día del cambio.
4. Comprobar:
   - conteo de filas por tabla y suma de control de las tablas principales contra el origen;
   - que abren los DTE firmados, los PDF y los adjuntos (rutas relativas);
   - que la `APP_KEY` descifra los ajustes y `gmail_cuentas`, sin probar contra Google;
   - que `dte:firma-check` responde con el certificado de producción **sin transmitir**;
   - nombres de tablas en minúsculas y que `routines`, `triggers` y `events` se importan sin error de `DEFINER` (R7).
5. Al terminar, borrar la copia de la máquina de ensayo y anotar que se borró.

**Hecho (11/11/2026),** en WSL de otra PC, con el volcado de esa mañana:
- la restauración completa tardó 7 minutos, más 6 para copiar 4 GB de documentos desde Windows a Linux;
- el volcado llegó con el mismo SHA-256; la base, la `APP_KEY` (ajustes y Gmail), el PDF de un DTE y la firma con el certificado de producción, sin transmitir, salieron bien;
- **hallazgo:** el paso de permisos usaba `RolesSeeder`. Se cambió por `scripts/linux/permisos-sumar.php`, que solo suma;
- `/salud` daba 503 porque `SALUD_FIRMADORES` seguía apuntando a Windows y en el ensayo no hay worker: son ajustes de 4.4;
- la copia se borró ese mismo día.

### Fase E — El día del cambio

**Antes del día:**
- Fase D aprobada, PR de las fases A y B mezclados e imagen construida con su etiqueta.
- Reserva de DHCP confirmada.
- Memoria USB con el instalador de Linux, el `compose.yaml` y las imágenes ya construidas (o acceso a internet para bajarlas).
- **Copias verificadas** de todo lo de la sección «Mismo disco» (principio 2), con su SHA-256, en Drive **y** en un medio externo. Recomendado: imagen completa del disco de Windows en un disco USB.
- Ventana fuera del horario de facturación, sin rutas en curso y sin contingencia abierta.
- Avisar a los usuarios.

**Pasos:**

1. En Windows:
   - comprobar que no hay DTE pendientes de transmitir ni lotes de contingencia;
   - esperar a que la tabla `jobs` quede vacía y revisar `failed_jobs`.
2. `php artisan down` en Windows.
3. Detener en Windows el worker, el firmador, cloudflared y las tareas programadas.
4. Respaldo final:
   - `backup:mysql-diario --origen=manual` (o un `mysqldump` equivalente);
   - copia de `storage/app/private`, `storage/app/templates`, `backups/`, `.env`, `resources/firmador/` y certificados a un medio externo **y** a Drive;
   - anotar el SHA-256 de cada archivo.
5. (Recomendado) Sacar la imagen completa del disco de Windows al disco USB.
6. Instalar Linux en el disco, **borrando Windows**. Instalar Docker y Tailscale, aplicar el paso 0 de 3.7 y traer el compose y las copias.
7. Verificar los hashes, restaurar la base en `mysql`, copiar `storage` y aplicar `chown -R 33:33` a `storage` y `backups`.
8. `docker compose up -d` sin `cloudflared`. Revisar `/up`, `/salud`, `dte:firma-check`, el login local y un PDF.
9. Encender `cloudflared` (**un solo conector para el túnel**). Probar el login por Cloudflare Access desde fuera.
10. Confirmar que Tailscale Serve y el SSH de despliegue responden.
11. Lector: pedir una marca de prueba en un ESP32 real y ver su `ping` en el panel.
12. **Primer DTE real**, con alguien de facturación al lado: firma, transmisión, sello de Hacienda y correo al cliente.
13. Confirmar que el programador corre lo esperado y que la tabla `jobs` avanza.
14. `php artisan up` si se usó modo mantenimiento en Linux, y avisar a los usuarios.

**Si algo falla (sin arranque doble):**

- **Cuándo:** el firmador no firma, Hacienda rechaza, los lectores no marcan, el login por Cloudflare no funciona o falta algún dato. Se intenta arreglar en Linux hasta una **hora límite** fijada de antemano.
- **Pasada la hora límite**, si hay imagen de Windows: restaurarla desde el disco USB (una o dos horas), arrancar Windows, volver a habilitar las tareas, el worker, el firmador y cloudflared, y `php artisan up`.
- **Si en Linux ya se emitieron DTE o entraron marcas o cobros**, antes de restaurar Windows hay que sacar en Linux un volcado y una copia de `storage/app/private` y restaurarlos en Windows antes de reabrir. Depende de que el MySQL de Windows acepte un volcado de 8.4 (P6). **Nunca** reabrir Windows con su base vieja, porque se repetirían correlativos ya usados en Hacienda.
- **Sin imagen de Windows**, la salida práctica es seguir en Linux hasta arreglarlo. Con la ISO se puede reinstalar Windows, pero después hay que volver a instalar y configurar todo (Laragon, MySQL, firmador, tareas, cloudflared) y restaurar las copias: es cosa de un día, no de horas. Por eso la fase C tiene que salir completa.
- Comprobar la hora del sistema antes de firmar (R9).

**Hecho (11/11/2026), y en qué cambió frente al plan:**
- **Sin imagen de Windows** (decisión de Melqui). La salida, si fallaba, era reinstalar Windows con la copia; no hizo falta.
- **Respaldo final** con el sistema en mantenimiento. El volcado y `storage/app` se copiaron a un medio externo y se comprobaron: SHA-256 del volcado y la misma cantidad de documentos.
- **Debian 13** (netinst, solo servidor SSH y utilidades). La IP fija va en el host (`/etc/network/interfaces`), no en una reserva de DHCP. Al pasar de DHCP a IP fija hay que reiniciar, porque el cliente DHCP sigue con la dirección anterior hasta entonces.
- **DNS:** el router de la oficina no resolvía nombres. El host y el daemon de Docker (`/etc/docker/daemon.json`, `"dns"`) usan resolutores públicos. Tailscale con MagicDNS reescribe `resolv.conf` y toma esos como base.
- **Imagen:** la misma que pasó la fase D, llevada con `docker save` / `docker load`.
- **Arranque:** la base se importó y se puso `artisan down --secret` antes de levantar `web`, sin worker ni programador. Se abrió después de las comprobaciones: `/salud`, firma, APP_KEY, PDF, HTTP y HTTPS de la oficina, y un respaldo de prueba.
- **Túnel:** el destino estaba en el panel de Cloudflare (`127.0.0.1:80`) y daba 502 hasta cambiarlo a mano a `http://web:80`. Las rutas de dos sistemas que ya no se usan se borraron.
- **Tailscale Serve no se configuró:** se entra por SSH a través del Tailscale del host. P16 queda abierta solo si se quiere servir la app por Tailscale.
- **Respaldo a Drive:** la subida de Windows (`respaldo-nube.ps1`) **fallaba desde el 09/11 sin avisar**. En Linux quedó con aviso por correo: `scripts/linux/respaldo-nube/`.
- **Pendientes:**
  - el primer DTE real (paso 12): ese día no hubo qué facturar;
  - la marca de un lector (paso 11): el único lector activo no se conectaba desde el 29/10, antes del cambio.

### Fase F — Después del cambio

**Estado (11/11/2026):**
- paso 4 hecho, con la subida de Rutas (v2026.11.11.2): imagen construida en el servidor desde el commit, siguiendo `docs/DESPLIEGUE_LINUX.md`;
- paso 5 hecho con esa guía;
- paso 6 no aplica, porque no se sacó imagen de Windows;
- paso 7 hecho: la BIOS ya encendía sola al volver la luz y un reinicio sin monitor dejó todo andando sin entrar a nadie;
- en curso: paso 1 (primera semana);
- pendientes: paso 2 (restauración de prueba) y paso 3 (NUT, P14).

1. **Primera semana:**
   - revisar cada día `/salud`, alertas, `failed_jobs` y los registros del programador;
   - confirmar el respaldo diario y su subida a Drive con rclone;
   - confirmar que `LectorSinPing` está en silencio en horario.
2. Primera prueba de restauración en Linux con `scripts/linux/backup-restore-test.sh`; después, cada mes.
3. Probar un apagado real con NUT en un horario sin uso.
4. **Nuevo despliegue:** construir la imagen con etiqueta, subir y hacer `docker compose up -d` para web, worker y programador (con opcache sin `validate_timestamps`, el reinicio es obligatorio). El `CHANGELOG` se actualiza solo al desplegar. Se termina el despliegue archivo por archivo.
5. Actualizar la documentación:
   - `docs/DESPLIEGUE_SERVIDOR.md`, `docs/ARRANQUE_WINDOWS.md` y `docs/BACKUPS_WINDOWS.md` pasan a historia o se reemplazan por la guía de Linux;
   - `docs/FIRMADOR_LOCAL.md` se actualiza con el contenedor.
6. Guardar la imagen de Windows (si se sacó) durante un período acordado (P15) antes de borrarla.
7. **Dejarlo sin monitor:**
   - en la BIOS, que encienda solo cuando vuelve la luz;
   - que no se detenga al arrancar si no hay teclado;
   - la tarjeta de video queda puesta, porque el Ryzen 5 3600 no trae video propio y sin tarjeta no arranca.

   Después se desconectan el monitor y el teclado, se reinicia y se comprueba por SSH que todo volvió.

---

## 6. Riesgos y preguntas abiertas

### 6.1 Riesgos

| # | Riesgo | Mitigación |
|---|---|---|
| R1 | **Programador nuevo en producción.** Si hoy no corre `schedule:run` (P1), al pasar a Linux se encienden de golpe hasta 13 tareas: sincronizaciones de Gmail, cobros, alertas, spatie a la 01:30 y el cierre automático de rutas | Responder P1 en la fase B. Si no corre hoy, decidir con Melqui qué interruptores se encienden el día del cambio y cuáles después |
| R2 | **Doble emisión.** Dos instancias con el mismo certificado, Hacienda activa o el mismo túnel | Principio 3. En los ensayos, `DRY_RUN`, apitest o una red aislada. El día del cambio, Windows deshabilitado antes de encender Linux |
| R3 | **Firmador expuesto.** Acepta CORS `*` y recibe la contraseña del certificado en cada pedido | Firmador sin `ports:`, en red `internal`, y escaneo de puertos desde fuera |
| R4 | **Certificado equivocado.** El de producción y el de pruebas tienen el mismo NIT y el mismo nombre de archivo | En Linux solo va el de producción (el firmador de pruebas no se migra, P2). En los ensayos, carpeta aparte con nombre claro y `dte:firma-check` antes del primer DTE |
| R5 | **Proxies de confianza.** Sin el cambio de `bootstrap/app.php` se apaga el login de Cloudflare y el límite de intentos cuenta mal | Cambio de la sección 4.1, con su prueba, en la fase A |
| R6 | **Permisos.** El worker o los comandos a mano corren como root y la web no puede leer lo que ellos escriben | `user: www-data` en todos los servicios y `chown -R 33:33` tras copiar desde Windows |
| R7 | **Diferencias de MySQL entre Windows y Linux:** `lower_case_table_names` (en Linux solo se fija al crear la base), `sql_mode`, juego de caracteres, `DEFINER` en rutinas o eventos y el permiso `EVENT` para `--events` | Revisarlo en la fase D con la copia real; llevar a `mysql:8.4` los valores que importan del `my.ini` de producción (P7) |
| R8 | **Trabajos largos cortados.** Con `pcntl`, `RecuperarPeriodoCompras` (3600 s) se corta o se repite si `retry_after` es menor | Un solo worker y `DB_QUEUE_RETRY_AFTER` mayor que 3600 |
| R9 | **Reloj al cambiar de sistema.** Windows guarda la hora local en el reloj de hardware y Linux guarda UTC. Al instalar Linux la hora puede quedar corrida y Hacienda rechaza el DTE | NTP activo y revisar la hora antes de firmar |
| R10 | **ESP32 sin conexión.** Si cambia la IP, el puerto o el Host aceptado, los lectores dejan de marcar | Reserva de DHCP (mismo equipo, misma tarjeta de red), puerto 80 publicado y `ServerName facturacion.test` |
| R11 | **`APP_KEY` distinta.** No se pueden leer los tokens de Gmail ni los ajustes cifrados | Copiar exactamente la de producción y comprobarlo en la fase D |
| R12 | **CSS distinto.** El build nuevo cambia cómo se ven pantallas que hoy dependen del CSS viejo de producción | Fase B, paso 2, con revisión visual |
| R13 | **Imagen incompleta:** falta bcmath, gd, zip o imap, o los límites de subida quedan en los de Docker | Comprobaciones de la fase A, paso 4, y `ext-bcmath` en `composer.json` |
| R14 | **Volcado con cliente equivocado.** El `mysqldump` de MariaDB contra MySQL 8.4, o `MYSQL_PWD` rechazada | Cliente oficial 8.4 en la imagen y prueba en la fase C |
| R15 | **Sin internet en el local.** La decisión 0006 da por supuesto que sin internet se sigue facturando en la red local | **Resuelto (09/11/2026):** HTTPS de la red local en el 443 del contenedor `web` (3.7), comprobado en Docker con una base vacía. Falta el ensayo de la decisión 0006 desde una PC de la oficina, ya en Linux |
| R16 | **Docker se salta el cortafuegos del host** al publicar puertos | Publicar solo lo indispensable y verificar con un escaneo externo |
| R17 | **Pérdida de los únicos originales.** El JAR, el JDK y los certificados existen solo en el servidor Windows | Copia previa cifrada fuera del servidor, hecha por Melqui, antes de la fase E |

### 6.2 Preguntas abiertas

| # | Pregunta | Dónde se responde |
|---|---|---|
| P1 | ¿Hoy corre `schedule:run` en producción? `docs/DESPLIEGUE_SERVIDOR.md §7.1` dice que no, pero esa tabla está vieja | Tareas programadas del servidor (fase B) |
| P2 | ~~¿Qué es el firmador del puerto 8119?~~ **Respondida:** `signer-mh`; Melqui no lo usa y **no se migra** (08/11). Sin servicio en compose; `SALUD_FIRMADORES` solo con el 8080 | — |
| P3 | ¿Cuál de los dos workers corre en producción: el `.bat` de la raíz (`--tries=1`, sin `--timeout`) o `scripts/windows/queue-worker-auto.bat`? | Tareas de Windows (fase B) |
| P4 | ¿Producción tiene `ext-imap` activa? Si no, hoy la lectura de Compras por IMAP no funciona y encenderla es un cambio de comportamiento | `php -m` en el servidor |
| P5 | ~~¿El respaldo diario pasa a `routes/console.php` o a un cron del host?~~ **Decidida:** a `routes/console.php`, 02:00, detrás de `BACKUP_DIARIO_PROGRAMADO` (apagado por defecto para no duplicar la tarea de Windows; `true` en Linux) | — |
| P6 | ¿Qué versión de MySQL tiene producción? ¿Un volcado de 8.4 se puede restaurar ahí si hay que volver atrás? | Servidor y fase D |
| P7 | ¿Qué `sql_mode`, juego de caracteres, `lower_case_table_names` y tamaños de memoria tiene el `my.ini` de producción? | **Respondida (08/11, lectura del servidor):** `sql_mode` igual al de 8.4; la base y sus 133 tablas en `utf8mb4_unicode_ci`, ninguna con mayúsculas; sin rutinas, disparadores, eventos ni vistas (sin `DEFINER`); `time_zone` = hora del sistema (UTC-6); `max_allowed_packet` 512M. El servicio `mysql` del compose fija `--default-time-zone=-06:00`, `--collation-server=utf8mb4_unicode_ci` y `--max-allowed-packet=512M`. Sin la zona, las columnas `TIMESTAMP` se leerían 6 horas corridas. `lower_case_table_names` queda en 0 |
| P8 | ~~¿Existe hoy el vhost HTTPS de contingencia para la red local (decisión 0006)?~~ **Respondida:** sí. En Windows es un vhost de Apache con certificado autofirmado y una regla del cortafuegos. En Linux lo reemplaza el 443 del contenedor `web` (3.7) | — |
| P9 | ¿El dominio público, `APP_URL`, `SESSION_SECURE_COOKIE` y `GMAIL_REDIRECT_URI` quedan iguales? | `.env` de producción (lo lee Melqui) |
| P10 | ¿Algún pedido web necesita más de 30 s? ¿Qué `php.ini` tiene producción (subidas, memoria, opcache)? | Servidor y registros |
| P11 | ¿Apache (menos cambio) o nginx + php-fpm? | Decisión técnica en la fase A |
| P12 | ~~¿Qué sube rclone hoy, cuándo y a qué remoto?~~ **Respondida (11/11):** documentos, configuración crítica, firmador y un volcado propio a un remoto cifrado, y la configuración cifrada de rclone a una carpeta de rescate. En Linux: `scripts/linux/respaldo-nube/` | — |
| P13 | ¿El paquete del MH trae JAR, compose o variante para Linux? ¿Exige otra versión de Java? ¿Se usa el perfil `ssl` en producción? | Contenido de `resources/firmador/` en el servidor |
| P14 | ¿Qué UPS hay y se puede conectar por USB para NUT? | Melqui |
| P15 | ~~¿Cuánto tiempo se guarda la imagen de Windows después del cambio?~~ **No aplica:** Melqui decidió no sacarla (11/11) | — |
| P16 | ¿Tailscale en el host (nodo nuevo) o en contenedor? ¿Cambia el nombre que usa el despliegue por SSH? Recomendado: contenedor con IP fija en `TRUSTED_PROXIES` para servir la app (3.6); falta probarlo en la fase C | Decisión técnica y consola de Tailscale |
| P17 | Si se activa BitLocker antes del cambio, ¿la clave de recuperación está a mano para restaurar la imagen? | Melqui |
| P18 | ¿Quién consulta `/salud` desde afuera (issue #163)? ¿Hay que avisarle de una ventana sin servicio? | Melqui |
| P19 | ¿Existe hoy `storage/app/templates/exportaciones/lista_empaque.xlsx` en producción? | Servidor (fase B) |
