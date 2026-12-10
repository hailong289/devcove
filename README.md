[English](README.md) | [Tiếng Việt](README.vi.md)

# Devcove

PHP development environment with Docker.

This repository provides a local development environment with Nginx, Apache, PHP 7.4, PHP 8.0–8.5, MySQL, PostgreSQL, Redis, RabbitMQ, Kafka, Mailpit, and MinIO. By default, services pull pre-built multi-arch images (`amd64` + `arm64`) from Docker Hub (`long301001/devcove:<tag>`, overridable via `DEVCOVE_IMAGE_REPO` or `docker-compose.dev.yml` for local builds). End users **do not need to `git clone` the repository** — install the **Devcove Desktop App** or **`devcove` CLI** (via Homebrew or the 1-line installer) and point it at your PHP projects directory. `docker compose up -d` starts Server Manager, DNS, and runs the one-shot `env-init` service (creating `env.json` when missing). Nginx, every PHP version (including 8.5), and the other services use Compose profiles and stay off until enabled in Server Manager.

## Demo videos

| Clone the source | Create services |
| --- | --- |
| [![Clone the source](https://img.youtube.com/vi/rUI_mtbsIIU/hqdefault.jpg)](https://youtu.be/rUI_mtbsIIU) | [![Create services](https://img.youtube.com/vi/2fw1NnIO-uo/hqdefault.jpg)](https://youtu.be/2fw1NnIO-uo) |
| [Watch on YouTube](https://youtu.be/rUI_mtbsIIU) | [Watch on YouTube](https://youtu.be/2fw1NnIO-uo) |

## Default services and ports

| Service | Container | Host ports | Default configuration |
| --- | --- | --- | --- |
| Nginx | `nginx_container` | `80`, `443` (configurable) | Serves domains defined in `env.json` |
| PHP 8.5 | `php8.5_container` | Not published | PHP-FPM on port `9000` inside the Docker network |
| PHP 8.4 | `php8.4_container` | Not published | PHP-FPM on port `9000` inside the Docker network (profile) |
| PHP 8.3 | `php8.3_container` | Not published | PHP-FPM on port `9000` inside the Docker network (profile) |
| PHP 8.2 | `php8.2_container` | Not published | PHP-FPM on port `9000` inside the Docker network (profile) |
| PHP 8.1 | `php8.1_container` | Not published | PHP-FPM on port `9000` inside the Docker network (profile) |
| PHP 8.0 | `php8.0_container` | Not published | PHP-FPM on port `9000` inside the Docker network (profile) |
| PHP 7.4 | `php7.4_container` | Not published | PHP-FPM on port `9000` inside the Docker network (profile) |
| MySQL | `mysql_container` | `3306` | User `root`, password `1` |
| PostgreSQL | `postgres_container` | `5432` | User `postgres`, password `1`, database `postgres` |
| Redis | `redis_container` | `6379` | No password |
| RabbitMQ | `rabbitmq_container` | `5672`, `15672` | User/password: `admin` / `admin` |
| Kafka | `kafka_container` | `9092` | KRaft single node; brokers `kafka_container:29092` (Docker) / `localhost:9092` (host) |
| Mailpit | `mailpit_container` | `1025`, `8025` | SMTP `mailpit_container:1025` (Docker) / `127.0.0.1:1025` (host); Web UI [http://localhost:8025](http://localhost:8025) |
| MinIO | `minio_container` | `9000`, `9001` | S3 API `minio_container:9000` (Docker) / `127.0.0.1:9000` (host); Console [http://localhost:9001](http://localhost:9001) (`minioadmin`/`minioadmin`) |
| Supervisor | `supervisor85_container` | Not published | Runs PHP 8.5 background workers (profile) |
| Server Manager | `manager_container` | `127.0.0.1:8080` | Manages virtual servers in `env.json` |
| PHP Controller | `php_controller_container` | Not published | Controls the allowlisted PHP containers through the Docker socket |
| Env Init | `env_init_container` | Not published | Creates a missing `env.json`, then exits with code `0` |

`docker compose up -d` starts Server Manager and PHP Controller, and runs one-shot `env-init` first (creates `env.json` only when it is missing). PHP 8.5 (`php-8.5`), the other PHP versions, MySQL, PostgreSQL, Redis, RabbitMQ, Kafka, Mailpit, MinIO, and Supervisor each use a Compose profile and stay off until you start them from Server Manager or with `--profile`. `docker compose pull` downloads the Nginx image, but no Nginx container is created until you click **Install** on the **Nginx** page; that writes `NGINX_SCALE=1` to `.env` so later `docker compose up -d` runs keep it. If you already ran Nginx before this change, add `NGINX_SCALE=1` to `.env` (or open Server Manager once) before running `docker compose up -d`, otherwise Compose removes the existing container.

Pre-built Docker Hub images (`${DEVCOVE_IMAGE_REPO:-long301001/devcove}`):

| Service | Image |
| --- | --- |
| `nginx` | `long301001/devcove:nginx` |
| `apache` | `long301001/devcove:apache` |
| `manager` | `long301001/devcove:manager` |
| `php-8.5`, `supervisor-8.5` | `long301001/devcove:php-8.5` |
| `php-8.4`, `supervisor-8.4` | `long301001/devcove:php-8.4` |
| `php-8.3`, `supervisor-8.3` | `long301001/devcove:php-8.3` |
| `php-8.2`, `supervisor-8.2` | `long301001/devcove:php-8.2` |
| `php-8.1`, `supervisor-8.1` | `long301001/devcove:php-8.1` |
| `php-8.0`, `supervisor-8.0` | `long301001/devcove:php-8.0` |
| `php-7.4`, `supervisor-7.4` | `long301001/devcove:php-7.4` |
| `mysql` | `long301001/devcove:mysql` |
| `postgres` | `long301001/devcove:postgres` |
| `redis` | `long301001/devcove:redis-alpine` |
| `rabbitmq` | `long301001/devcove:rabbitmq-3-management` |
| `kafka` | `long301001/devcove:kafka` |
| `mailpit` | `long301001/devcove:mailpit` |
| `minio` | `long301001/devcove:minio` |
| `dns` | `coredns/coredns:1.11.3` |
| `env-init` | `alpine:latest` |

## Requirements

- Docker Desktop or Docker Engine.
- Docker Compose v2 (the `docker compose` command).
- `jq` when using the script that automatically updates the `hosts` file.
- Administrator privileges to edit the `hosts` file.

Verify the environment:

```bash
docker --version
docker compose version
```

## Quick install (no `git clone` required)

Devcove bundles the Docker stack and pulls pre-built multi-arch images from `long301001/devcove` automatically. All you need is Docker (Docker Desktop, OrbStack, Colima, or Docker Engine).

### Option 1: Homebrew (macOS / Linux)

```bash
brew tap hailong289/tap
brew install devcove          # CLI
brew install --cask devcove   # Desktop App (macOS)
```

### Option 2: 1-line CLI installer (macOS / Linux / WSL / Windows)

macOS / Linux / WSL:

```bash
curl -fsSL https://raw.githubusercontent.com/hailong289/multi-php-docker/master/scripts/install.sh | sh
```

Windows (PowerShell):

```powershell
irm https://raw.githubusercontent.com/hailong289/multi-php-docker/master/scripts/install.ps1 | iex
```

Initialize your PHP projects folder and start Devcove:

```bash
devcove init ~/code    # Extracts bundled stack to ~/.devcove/stack and configures SOURCE_DIR
devcove up             # Pulls pre-built images and starts Server Manager
devcove open           # Opens http://127.0.0.1:8080/server-manage/
```

Common CLI commands: `devcove status`, `devcove stop`, `devcove restart`, `devcove update`, `devcove logs [service] -f`, `devcove shell php-8.5`, `devcove config set source <dir>`, `devcove doctor`.

### Option 3: Desktop App direct download

Download the latest installer from **GitHub Releases** (`.dmg` for macOS Apple Silicon/Intel, `-setup.exe`/`.msi` for Windows, `.AppImage`/`.deb` for Linux), open the app, choose your PHP projects folder, and click **Start**. See [`desktop/README.md`](desktop/README.md).

---

## Local development from source (Contributors)

Use this workflow when modifying Dockerfiles, Compose files, or Manager source code.

### 1. Clone the repository

```bash
git clone https://github.com/hailong289/multi-php-docker.git
cd multi-php-docker
```

`env.json` is machine-specific and must not be pushed to Git. Only `env.example.json` is committed as the template. On the first `docker compose up`, `env-init` copies `env.example.json` to `env.json` if the file is missing; an existing file is never overwritten. After the stack is up, add and edit projects in Server Manager instead of editing `env.json` by hand.

### 2. Place the source code in `server/source`

Every PHP version mounts the same host directory:

```text
server/source/<project-name>
```

Inside each PHP and Supervisor container that directory is `/var/www/source`. Pick the PHP version per site in Server Manager; changing the version does not move the files. For an existing checkout that still uses `server/source_php*`, run `./scripts/migrate-source-path.sh` once before recreating the containers.

```text
server/
└── source/
    ├── my-php85-app/
    ├── my-php80-app/
    └── my-php7-app/
```

### 3. Start (pre-built images or local builds)

By default, `docker compose up -d` pulls pre-built `long301001/devcove:*` images (no local build wait):

```bash
docker compose up -d
```

To build images locally from the Dockerfiles in this repo:

```bash
DEVCOVE_IMAGE_REPO=multi-php-local DEVCOVE_PULL_POLICY=build docker compose -f docker-compose.yml -f docker-compose.dev.yml up -d --build
```

This starts Server Manager and PHP Controller. `env-init` runs first and exits after ensuring `env.json` exists. Nginx, PHP (including 8.5), MySQL, PostgreSQL, Redis, RabbitMQ, Kafka, Mailpit, MinIO, and Supervisor stay off until you start them from Server Manager.

`php-controller` infers `HOST_PROJECT_PATH` from the `/project` bind mount. Existing `.env` values remain supported as backward-compatible overrides, but they are not required.

Later starts:

```bash
docker compose up -d
docker compose ps
```

### 4. Open Server Manager

The Manager UI lives in the local image `multi-php-local:manager`. `docker compose build manager` builds the frontend inside that image — you do not need a separate `npm run build` on the host. Built Vite files under `server/manager/public/` are gitignored.

Open:

[http://127.0.0.1:8080/server-manage](http://127.0.0.1:8080/server-manage)

Use this UI to manage virtual servers, PHP versions, hosts, Nginx, MySQL, PostgreSQL, Redis, RabbitMQ, Kafka, Mailpit, MinIO, and Supervisor. First-run order:

1. **Add a server** — application name, domain (for example `my-php85-app.test`), PHP version, and document root. For Laravel or a framework with a public directory, point the document root at `public`, `webroot`, or the folder that contains `index.php`. Manager writes `env.json`; you do not need to edit that file by hand.
2. **Start Nginx and PHP** — open **Nginx** and **PHP versions**, then **Create** and **Start** the versions this site uses. Nothing except Server Manager and PHP Controller is running yet.
3. **Write hosts** — once per machine, register the helper (not required to start Docker). Then in Manager use **Add domain** / **Write hosts (Admin)**.

Windows (once):

```powershell
powershell -ExecutionPolicy Bypass -File .\scripts\hosts\ensure_hosts_env.ps1
```

macOS (once):

```bash
chmod +x scripts/hosts/ensure_hosts_env.sh scripts/hosts/add_hostname.sh scripts/hosts/hosts_protocol_macos.sh
./scripts/hosts/ensure_hosts_env.sh
```

Linux / WSL (watch instead of a browser protocol):

```bash
chmod +x scripts/hosts/add_hostname.sh
./scripts/hosts/add_hostname.sh --watch
```

The browser opens `multi-php-hosts:write` and writes hosts (UAC on Windows / admin prompt on macOS). Allow the app if the browser asks.

### Trust local HTTPS

Install [mkcert](https://github.com/FiloSottile/mkcert) on the host. macOS, once:

```bash
chmod +x scripts/ssl/ensure_ssl_protocol_macos.sh scripts/ssl/trust_local_ca.sh scripts/ssl/ssl_protocol_macos.sh
./scripts/ssl/ensure_ssl_protocol_macos.sh
```

Then in Server Manager use **Trust HTTPS** on a site that uses a generated certificate. Windows: after `choco install mkcert`, run `bash scripts/ssl/trust_local_ca.sh APP DOMAIN` from an elevated shell.

4. Click **Reload Nginx config**.
5. Open the domain, for example `http://my-php85-app.test`.

The next section lists everything Server Manager can do. Manual `env.json` format, hosts CLI, and Compose profile commands are optional alternatives after that.

After changing Manager PHP or Vue source, rebuild and recreate the service (Node runs inside the image build, not on the host):

```bash
docker compose build manager
docker compose up -d manager
```

Publish the image (amd64 + arm64) with the same Buildx flow as the other Hub tags:

```bash
docker compose build --push manager
```

## Manage servers in the web interface

Server Manager can:

- List the virtual servers currently stored in `env.json`.
- Add, edit, and delete servers.
- Open an inline **Terminal** on Home for a shell inside that server’s PHP container (container must be running; Manager needs read-write Docker socket access).
- Select PHP 7.4, 8.0, 8.1, 8.2, 8.3, 8.4, or 8.5.
- Reject duplicate application names and domains.
- Restrict document roots to the selected PHP version's source directory.
- Display the profiles and commands required to apply the configuration.
- Request virtual-host regeneration and an Nginx reload with **Reload Nginx config**.
- Support Vietnamese and English; the first visit follows the browser language and the selected locale is then remembered in the session.
- Support **System**, **Light**, and **Dark** appearances; the selection is stored in the browser, and System mode follows the operating-system preference.
- Manage PHP container state directly with **Create**, **Start**, **Stop**, and **Restart** controls.
- Start and stop **MySQL**, **PostgreSQL**, **Redis**, **RabbitMQ**, **Kafka**, **Mailpit**, **MinIO**, and **Supervisor** from the UI.
- Open **Details** for each PHP version to list loaded extensions, toggle `extension=` lines in the mounted `php.ini`, install a curated set of extensions into a running container, and edit `php.ini` (after save you can choose to restart PHP-FPM).
- Change the Nginx host ports (HTTP/HTTPS) on the **Nginx** page. They are saved as `NGINX_HTTP_PORT` / `NGINX_HTTPS_PORT` in `.env`, and Nginx is recreated to apply them. Site links in the UI include the port when it is not 80/443.
- Change the host ports of MySQL, PostgreSQL, Redis, RabbitMQ, Kafka, Mailpit, and MinIO in **Services** → **Details**. They are saved as `<SERVICE>_HOST_PORT` variables in `.env` (see `.env.example`) and the container is recreated; data volumes are kept. Containers on `app-network` keep using the original ports (`mysql_container:3306`, …). A port already used by another managed service is rejected.
- Manage Nginx from a dedicated menu: **Start**, **Stop**, **Restart**, **Reload config**, and inspect up to 200 recent reload, error, and access log lines.
- Enable **HTTPS** per site (opt-in). Leave the certificate files empty to generate a self-signed cert, or upload a `.crt`/`.pem` and `.key`. HTTP (port 80) and HTTPS (port 443) both keep serving; browsers warn on self-signed certs. Click **Reload Nginx config** after changing SSL. Certificates are stored in `nginx/ssl/<app-name>/` and are not committed to Git. After pulling this change, recreate Nginx once (`docker compose up -d nginx`) so `./nginx/ssl` is mounted.

The **PHP Versions** card shows `Running`, `Stopped`, `Not created`, or `Processing`. No PHP container is created by `docker compose up -d`. Click **Create** in the UI (equivalent to `docker compose --profile … create …`), then use **Start**. You can still create manually:

```bash
docker compose --profile php-8.1 create php-8.1
```

**Add version** opens the Hub catalog. Installing a catalog tag (for example alpine) scaffolds Compose/Dockerfile files and **builds** a local image; on Windows, Docker Desktop DNS can interrupt that build — see **Troubleshooting → Windows: Install / Create PHP version**.
Then refresh Server Manager to use the controls. The controller accepts PHP 8.5–7.4 (`php-8.x` compose services) plus Create, Start, Stop, and Restart; it does not delete containers. The controller infers the repository path on the Docker host from the `/project` mount; `HOST_PROJECT_PATH` in `.env` is only a backward-compatible override.

### PHP extensions from Manager

The PHP version **Details** page can enable/disable `extension=` lines in the mounted `configs/php*/php.ini` and install a curated set of extensions into a *running* container via `php-controller`. Runtime installs do **not** survive container recreate; bake permanent extensions into a custom image/Dockerfile instead.

The `php-controller` service publishes no ports and mounts `/var/run/docker.sock` to run allowlisted Compose actions. Server Manager may also mount the Docker socket **read-only** for live container status. Docker socket access is effectively root-level access to the Docker host, so only run the stack from trusted source. Manager listens on `127.0.0.1:8080` only.

The **Manage Docker CLI** page can switch the endpoint to **TCP+TLS** or **SSH** (config in `runtime/docker-connection.json`, controller env in `php-controller-runtime/docker.env`). Place cert/key or SSH identity files under `.docker-remote/` (mounted into the controller). With a remote daemon, **Compose bind mounts run on that remote host** — set `remote_project_path` to a path that exists there (same repo layout); local-only paths will fail. After Save, Manager tries to restart `php-controller` so `DOCKER_*` is reloaded.

PHP and Nginx container **actions** still go through a fixed allowlist in `php-controller` via a shared runtime directory. When **Reload Nginx config** is clicked, the UI writes a signal file to `runtime/`; a watcher inside the Nginx container regenerates templates, runs `nginx -t`, and reloads only when the configuration is valid. If validation fails, the previous configuration is restored.

The UI is published only on `127.0.0.1:8080` (CSRF protection, no login).

After adding, editing, or deleting a server, click **Reload Nginx config**. Start Nginx and the site's PHP version in the UI first (or run the profile command the UI shows). Refresh the page to see the latest result below the button. Detailed errors are written to `runtime/nginx.reload.log`; `runtime/` contains temporary data and is ignored by Git.

Stop the UI separately when it is not needed:

```bash
docker compose stop manager
```

When Nginx starts, `scripts/nginx/auto-add-template.sh` reads `env.json`, generates virtual hosts from `nginx/examples/server_example.txt`, and loads the resulting configuration.

## Optional CLI

Prefer Server Manager for daily work. The commands below are equivalents if you are not using the UI.

### `env.json` format

Each project uses one `SERVER_NAME<N>` entry:

```json
{
  "SERVER_NAME1": {
    "APP_NAME": "my-php80-app",
    "DOMAIN_NAME": "my-php80-app.test",
    "SERVER_PATH": "/var/www/source/my-php80-app/public",
    "CONTAINER_PHP_VERSION": "php8.0_container"
  },
  "SERVER_NAME2": {
    "APP_NAME": "my-php81-app",
    "DOMAIN_NAME": "my-php81-app.test",
    "SERVER_PATH": "/var/www/source/my-php81-app/public",
    "CONTAINER_PHP_VERSION": "php8.1_container"
  },
  "SERVER_NAME3": {
    "APP_NAME": "my-php82-app",
    "DOMAIN_NAME": "my-php82-app.test",
    "SERVER_PATH": "/var/www/source/my-php82-app/public",
    "CONTAINER_PHP_VERSION": "php8.2_container"
  },
  "SERVER_NAME4": {
    "APP_NAME": "my-php7-app",
    "DOMAIN_NAME": "my-php7-app.test",
    "SERVER_PATH": "/var/www/source/my-php7-app/public",
    "CONTAINER_PHP_VERSION": "php7.4_container"
  }
}
```

| Field | Description |
| --- | --- |
| `APP_NAME` | Project name and generated Nginx configuration filename |
| `DOMAIN_NAME` | Domain used on the local machine |
| `SERVER_PATH` | Absolute document-root path **inside the container** |
| `CONTAINER_PHP_VERSION` | `php8.5_container` … `php8.0_container`, or `php7.4_container` |
| `ENABLED` | When `false`, the site is skipped by Nginx generation |
| `SSL_ENABLED` | When `true`, Nginx also listens on 443 if `nginx/ssl/<APP_NAME>/{cert,key}.pem` exist |
| `SSL_MODE` | `generated` (self-signed) or `uploaded`; only stored when SSL is on |

### Hosts CLI

The stack starts without mounting the OS hosts file. Manager reads `runtime/hosts.status.json` from the optional host helper. Before the helper runs, domains show **Unknown** and the UI still provides a manual fallback. The script only edits the `# multi-php-docker-serve:managed:*` block.

Unregister Windows: `powershell -ExecutionPolicy Bypass -File .\scripts\hosts\ensure_hosts_env.ps1 -UnregisterProtocol`

Unregister macOS: `./scripts/hosts/ensure_hosts_env.sh --unregister-protocol`

One-shot (without Manager):

```bash
./scripts/hosts/add_hostname.sh
```

Windows:

```powershell
powershell -ExecutionPolicy Bypass -File .\scripts\hosts\add_hostname.ps1
```

The script reads every `DOMAIN_NAME` in `env.json` (plus `runtime/hosts.extra.json` if present) and maps it to `127.0.0.1`. To configure domains manually, edit:

- macOS/Linux: `/etc/hosts`
- Windows: `C:\Windows\System32\drivers\etc\hosts`

```text
127.0.0.1 my-php8-app.test
127.0.0.1 my-php7-app.test
```

### PHP, MySQL, PostgreSQL, Redis, RabbitMQ, Kafka, Mailpit, MinIO, and Supervisor profiles

Nginx starts with `docker compose up -d`. Every PHP version has a Compose profile with the same name (`php-8.5`, `php-8.4`, `php-8.3`, `php-8.2`, `php-8.1`, `php-8.0`, `php-7.4`):

```bash
docker compose up -d nginx
docker compose --profile php-8.5 up -d php-8.5
docker compose --profile php-8.4 up -d
docker compose --profile php-8.3 up -d
docker compose --profile php-8.2 up -d
docker compose --profile php-8.1 up -d
docker compose --profile php-8.0 up -d
docker compose --profile php-7.4 up -d
```

Stop and remove an optional version with:

```bash
docker compose stop php-8.3
docker compose rm -f php-8.3
```

When a project uses an optional PHP container, start that version (from the UI or with the matching profile) before applying Nginx. Otherwise Nginx cannot connect to that PHP upstream.

MySQL, PostgreSQL, Redis, RabbitMQ, Kafka, Mailpit, and MinIO:

```bash
docker compose --profile mysql up -d mysql
docker compose --profile postgres up -d postgres
docker compose --profile redis up -d redis
docker compose --profile rabbitmq up -d rabbitmq
docker compose --profile kafka up -d kafka
docker compose --profile mailpit up -d mailpit
docker compose --profile minio up -d minio
```

Supervisor (does not start with PHP). From Server Manager: **PHP versions** → **Supervisor**, or:

```bash
docker compose --profile supervisor-8.5 up -d supervisor-8.5
docker compose --profile supervisor-8.4 up -d supervisor-8.4
docker compose --profile supervisor-8.3 up -d supervisor-8.3
docker compose --profile supervisor-8.2 up -d supervisor-8.2
docker compose --profile supervisor-8.1 up -d supervisor-8.1
docker compose --profile supervisor-8.0 up -d supervisor-8.0
docker compose --profile supervisor-7.4 up -d supervisor-7.4
```

The UI supports Create / Start / Stop / Restart and live log viewing under `logs/supervisor*` (manual refresh or Follow).

## Common commands

### View logs

```bash
docker compose logs -f
docker compose logs -f nginx
docker compose logs -f php-8.5
docker compose logs -f mysql
docker compose logs -f postgres
```

### Stop, restart, and remove containers

```bash
# Stop without removing containers
docker compose stop

# Start stopped containers
docker compose start

# Remove containers and the network; named volumes are preserved
docker compose down

# Restart one service
docker compose restart nginx
```

### Rebuild local images

```bash
docker compose build
docker compose up -d
```

### Change an image

Development images are already `multi-php-local:*` and already declare `build`. To change extensions, packages, or configuration, edit the matching Dockerfile and rebuild that service.

Example for a custom PHP 8.5 image:

```yaml
services:
  php-8.5:
    image: my-project/php:8.5-local
    build:
      context: .
      dockerfile: ./docker_files/php8.5.Dockerfile
    # Keep the existing volumes, working_dir, and networks

  supervisor-8.5:
    image: my-project/php:8.5-local
    # Do not add build; Supervisor reuses the php-8.5 image
```

Build the custom image before starting the containers:

```bash
docker compose build php-8.5
docker compose --profile supervisor-8.5 up -d supervisor-8.5

# Build and run another service
docker compose build <service-name>
docker compose up -d <service-name>
```

Valid service names: `env-init`, `nginx`, `php-8.5`, `php-8.4`, `php-8.3`, `php-8.2`, `php-8.1`, `php-8.0`, `php-7.4`, `supervisor-8.5`, `supervisor-8.4`, `supervisor-8.3`, `supervisor-8.2`, `supervisor-8.1`, `supervisor-8.0`, `supervisor-7.4`, `manager`, `php-controller`, `mysql`, `postgres`, `redis`, `rabbitmq`, `kafka`, `mailpit`, and `minio`.

## Running background workers with Supervisor

The `php-8.5` and `supervisor-8.5` services both use the local `multi-php-local:php-8.5` image. They also mount the shared source directory at `server/source` (`/var/www/source` in the container) and the same `php.ini`. Supervisor runs workers in its own container; it does not control processes inside the PHP-FPM container.

### Create a worker configuration

Copy the example file:

```bash
cp configs/supervisor.d/worker.conf.example configs/supervisor.d/php8.5/worker.conf
```

Update `directory` and `command` in `worker.conf` for the project. Laravel example:

```ini
[program:app_worker]
directory=/var/www/source/my-project
command=php artisan queue:work --sleep=3 --tries=3 --timeout=90
numprocs=1
autostart=true
autorestart=true
redirect_stderr=true
stdout_logfile=/var/log/supervisor/app-worker.log
```

Create multiple `.conf` files in `configs/supervisor.d/php8.5/` to run workers for multiple projects. Files ending in `.example` are not loaded automatically.

### Start and manage workers

```bash
# Start PHP-FPM and Supervisor from the local image
docker compose --profile supervisor-8.5 up -d supervisor-8.5

# View worker status
docker compose exec supervisor-8.5 supervisorctl status

# Reload configuration after adding or editing .conf files
docker compose exec supervisor-8.5 supervisorctl reread
docker compose exec supervisor-8.5 supervisorctl update

# Restart all workers
docker compose exec supervisor-8.5 supervisorctl restart all

# View container and worker logs
docker compose logs -f supervisor-8.5
ls logs/supervisor-8.5
```

Supervisor uses `mysql_container`, `postgres_container`, `redis_container`, `rabbitmq_container`, `kafka_container`, `mailpit_container`, and `minio_container` as hostnames inside `app-network`. `depends_on` with `required: false` only orders startup when the MySQL/PostgreSQL/Redis/RabbitMQ/Kafka/Mailpit/MinIO profiles are enabled; it does not guarantee that a dependency is ready to accept connections, so workers should retry failed connections.

### Using Supervisor with other PHP versions

Each Supervisor container contains one PHP runtime. PHP (+ Supervisor) lives in `compose/php-X.Y.yml`. MySQL, PostgreSQL, Redis, RabbitMQ, Kafka, Mailpit, and MinIO are shared and defined in `compose/mysql.yml`, `compose/postgres.yml`, `compose/redis.yml`, `compose/rabbitmq.yml`, `compose/kafka.yml`, `compose/mailpit.yml`, and `compose/minio.yml`. The root `docker-compose.yml` `include`s those files.

| PHP-FPM service | Supervisor service | File | Shared image |
| --- | --- | --- | --- |
| `php-8.5` | `supervisor-8.5` | `compose/php-8.5.yml` | `multi-php-local:php-8.5` |
| `php-8.4` | `supervisor-8.4` | `compose/php-8.4.yml` | `multi-php-local:php-8.4` |
| `php-8.3` | `supervisor-8.3` | `compose/php-8.3.yml` | `multi-php-local:php-8.3` |
| `php-8.2` | `supervisor-8.2` | `compose/php-8.2.yml` | `multi-php-local:php-8.2` |
| `php-8.1` | `supervisor-8.1` | `compose/php-8.1.yml` | `multi-php-local:php-8.1` |
| `php-8.0` | `supervisor-8.0` | `compose/php-8.0.yml` | `multi-php-local:php-8.0` |
| `php-7.4` | `supervisor-7.4` | `compose/php-7.4.yml` | PHP 7.4 image (must include Supervisor) |

Do not add `build` to a Supervisor service. For a custom image, only the matching PHP-FPM service declares `build`; the Supervisor service reuses the same image name to prevent duplicate builds.

Per-version workers: put `.conf` files in `configs/supervisor.d/php8.5` (default PHP), or `php8.4`, `php8.3`, `php8.2`, `php8.1`, `php8.0`, `php7.4`.

#### Supervisor for optional PHP versions (8.4 / 8.3 / 8.2 / 8.1 / 8.0)

```bash
# Example PHP 8.3 — swap 8.3 for 8.4 / 8.2 / 8.1 / 8.0 as needed
cp configs/supervisor.d/worker.conf.example \
   configs/supervisor.d/php8.3/worker.conf
# Edit directory/command in worker.conf

docker compose --profile php-8.3 --profile supervisor-8.3 up -d php-8.3 supervisor-8.3
docker compose exec supervisor-8.3 supervisorctl status
```

Same pattern for profiles `php-8.4` / `supervisor-8.4`, `php-8.2` / `supervisor-8.2`, `php-8.1` / `supervisor-8.1`, and `php-8.0` / `supervisor-8.0`.

#### PHP 7.4 Supervisor example

The provided PHP 7.4 image does not currently include Supervisor. To run `supervisor-7.4`, create a custom image: add `supervisor` to the package list in `docker_files/php7.Dockerfile`, change the image of `php-7.4` (and `supervisor-7.4` in `compose/php-7.4.yml`) to your own name, and add `build` as described under **Build custom images**.

```dockerfile
RUN apk add --no-cache supervisor
```

```bash
cp configs/supervisor.d/worker.conf.example \
   configs/supervisor.d/php7.4/worker.conf

docker compose build php-7.4
docker compose --profile php-7.4 up -d php-7.4 supervisor-7.4
docker compose exec supervisor-7.4 supervisorctl status
```

Update `directory` in each `worker.conf` to match the PHP version's source path. Separate configuration and log directories per version prevent workers from being loaded by the wrong runtime. To add Supervisor for a PHP version newer than 8.5, see **Adding another PHP version** and copy the pattern from `compose/php-8.5.yml`.

### Run commands inside containers

```bash
docker compose exec php-8.5 sh
docker compose exec php-8.5 php -v
docker compose exec php-8.4 php -v
docker compose exec php-8.3 php -v
docker compose exec php-8.2 php -v
docker compose exec php-8.1 php -v
docker compose exec php-8.0 php -v
docker compose exec php-7.4 php -v
docker compose exec mysql mysql -uroot -p1
docker compose exec -e PGPASSWORD=1 postgres psql -U postgres
```

## Connecting applications to services

Applications running inside a container must use the Docker container name as the hostname instead of `localhost`:

```dotenv
DB_HOST=mysql_container
DB_PORT=3306
DB_USERNAME=root
DB_PASSWORD=1

# PostgreSQL (use these instead of the MySQL block when the app uses Postgres)
# DB_CONNECTION=pgsql
# DB_HOST=postgres_container
# DB_PORT=5432
# DB_DATABASE=postgres
# DB_USERNAME=postgres
# DB_PASSWORD=1

REDIS_HOST=redis_container
REDIS_PORT=6379

RABBITMQ_HOST=rabbitmq_container
RABBITMQ_PORT=5672
RABBITMQ_USER=admin
RABBITMQ_PASSWORD=admin

# Kafka (KRaft). From PHP containers use kafka_container:29092; from the host use localhost:9092.
KAFKA_BROKERS=kafka_container:29092

# Mailpit (SMTP). From PHP containers use mailpit_container:1025; Web UI on http://localhost:8025
MAIL_MAILER=smtp
MAIL_HOST=mailpit_container
MAIL_PORT=1025

# MinIO (S3). From PHP containers use http://minio_container:9000; Console on http://localhost:9001
AWS_ACCESS_KEY_ID=minioadmin
AWS_SECRET_ACCESS_KEY=minioadmin
AWS_DEFAULT_REGION=us-east-1
AWS_BUCKET=local
AWS_ENDPOINT=http://minio_container:9000
AWS_USE_PATH_STYLE_ENDPOINT=true
```

RabbitMQ Management UI: [http://localhost:15672](http://localhost:15672). Mailpit Web UI: [http://localhost:8025](http://localhost:8025). MinIO Console: [http://localhost:9001](http://localhost:9001).

Applications running directly on the host should use `127.0.0.1` and the host ports listed in the services table.

## Adding or changing a project

1. Place the source code in `server/source/<project-name>`.
2. In Server Manager, add or edit the server, write hosts if the domain is new, then **Reload Nginx config**.

CLI alternative (without the UI):

1. Add or update the project in `env.json`.
2. Run `./scripts/hosts/add_hostname.sh` again when adding a domain.
3. Recreate Nginx to regenerate the virtual hosts:

```bash
docker compose up -d --force-recreate nginx
docker compose exec nginx nginx -t
```

## Adding another PHP version

PHP 7.4 and 8.0–8.5 are already shipped. Use this section for a newer release (for example 8.6) or a custom image. Check extension and system-package compatibility. You can copy `compose/php-8.5.yml` and `docker_files/php8.5.Dockerfile` as templates.

### 1. Create the Dockerfile

```bash
cp docker_files/php8.5.Dockerfile docker_files/php8.6.Dockerfile
```

Change the base image (for example `FROM php:8.6-fpm-alpine`). Keep or adjust packages and extensions; current 8.x images typically include `pdo_mysql`, `mysqli`, `gd`, `zip`, `sockets`, `pcntl`, and Redis. Install `pdo_pgsql` / `pgsql` from Server Manager when the project uses PostgreSQL.

### 2. Create PHP config and Supervisor dirs

```bash
mkdir -p configs/php8.6 configs/supervisor.d/php8.6 logs/supervisor-8.6
cp configs/php8.5/php.ini configs/php8.6/php.ini
cp configs/supervisor.d/worker.conf.example configs/supervisor.d/php8.6/worker.conf
```

### 3. Add a Compose fragment and include

Create `compose/php-8.6.yml` (PHP-FPM + Supervisor, profiles `php-8.6` / `supervisor-8.6`) from `compose/php-8.5.yml`, then add an `include` in `docker-compose.yml` with `project_directory: .`. Do not publish port `9000` to the host — Nginx reaches PHP-FPM on `app-network`.

For a custom Hub image instead of a local build: set `image: <registry>/<name>:php-8.6` and omit `build`. For a local build: declare `build` on the PHP service (Supervisor reuses the same image name).

### 4. Declare the project and Controller allowlist

In `env.json`, `CONTAINER_PHP_VERSION` must match `container_name`. If you use Server Manager / `php-controller`, add the new service to the controller allowlist (same pattern as the existing `php-8.x` services).

### 5. Pull/build and verify

```bash
./scripts/hosts/add_hostname.sh
docker compose --profile php-8.6 pull php-8.6   # or: docker compose build php-8.6
docker compose --profile php-8.6 up -d php-8.6
docker compose up -d --force-recreate nginx

docker compose exec php-8.6 php -v
docker compose exec nginx nginx -t
```

Then open the matching domain. If an extension fails to build, check support on the new PHP version and the system packages in the Dockerfile.

## Backing up and restoring MySQL

The MySQL named volume is `mysql-data`. PostgreSQL uses named volume `postgres-data` the same way (`compose stop postgres` / `postgres-data.tar.gz`).

### Backup

Stop MySQL to keep the direct volume backup consistent:

```bash
docker compose stop mysql

docker run --rm \
  -v mysql-data:/data:ro \
  -v "$(pwd):/backup" \
  alpine \
  tar czf /backup/mysql-data.tar.gz -C /data .

docker compose start mysql
```

The backup is created as `./mysql-data.tar.gz`.

### Restore

> Restoring writes backup data into the current volume. Back up the current volume before proceeding.

```bash
docker compose stop mysql

docker run --rm \
  -v mysql-data:/data \
  -v "$(pwd):/backup:ro" \
  alpine \
  tar xzf /backup/mysql-data.tar.gz -C /data

docker compose start mysql
```

## Troubleshooting

### A domain cannot be reached

- Verify that the domain exists in the `hosts` file and points to `127.0.0.1`.
- Run `docker compose ps` to check Nginx and PHP.
- Check the fields in `env.json`, then recreate the Nginx container.

### 404 or `File not found`

- `SERVER_PATH` must be a path inside the container.
- Verify that the document root contains `index.php`.
- Confirm that the source is in the correct PHP 7.4 or 8.0–8.5 directory.

### A port is already in use

Stop the application using the port or change the host side of the mapping in `compose/mysql.yml` or `compose/postgres.yml`. For example, change `"3306:3306"` to `"3307:3306"` to expose MySQL on host port `3307`, or `"5432:5432"` to `"5433:5432"` for PostgreSQL.

### PHP cannot connect to MySQL, PostgreSQL, Redis, RabbitMQ, Kafka, Mailpit, or MinIO

Inside a container, use `mysql_container`, `postgres_container`, `redis_container`, `rabbitmq_container`, `kafka_container`, `mailpit_container`, and `minio_container` as hostnames instead of `localhost`. Check container status with `docker compose ps`. If a container is not running, enable its profile and start it, for example `docker compose --profile mysql up -d mysql`, `docker compose --profile postgres up -d postgres`, or `docker compose --profile kafka up -d kafka`. For Kafka from PHP use broker `kafka_container:29092`.

### An image fails to build

- View the full build output with `docker compose build --no-cache <service-name>`.
- Check the network connection and Docker daemon.
- Verify Dockerfile names, especially `docker_files/rabbitMQ.Dockerfile` for RabbitMQ.

## Build multi-architecture image với Docker Buildx

Phần này dành cho trường hợp cần publish image hỗ trợ đồng thời:

- `linux/amd64`: máy Intel/AMD, phần lớn máy Windows/Linux.
- `linux/arm64`: Apple Silicon và máy ARM64.

Nếu chỉ chạy local, không cần cấu hình multi-architecture. Hãy dùng `docker compose build` để Docker tự build theo kiến trúc native của máy.

### 1. Khai báo platform trong `docker-compose.yml`

Thêm `platforms` bên trong `build` của từng service cần publish. Đồng thời, `image` phải là tên đầy đủ trên Docker Hub hoặc registry mà bạn có quyền push:

```yaml
services:
  nginx:
    image: <dockerhub-username>/server-nginx:v1.0.0
    build:
      context: .
      dockerfile: ./docker_files/nginx.Dockerfile
      platforms:
        - linux/amd64
        - linux/arm64

  php-8.2:
    image: <dockerhub-username>/server-php:8.2-v1.0.0
    build:
      context: .
      dockerfile: ./docker_files/php8.2.Dockerfile
      platforms:
        - linux/amd64
        - linux/arm64
```

Áp dụng cùng cấu trúc cho `php-8.0`, `php-8.1`, `php-7.4`, `mysql`, `postgres`, `redis` và `rabbitmq`. Service `supervisor` không có `build`; nó tiếp tục dùng cùng image với `php-8.2`.

> Không dùng các tag local như `server-php:8.2-local` khi push. Hãy đổi sang `<registry>/<namespace>/<image>:<tag>`, ví dụ `docker.io/my-user/server-php:8.2-v1.0.0`.

### 2. Tạo Buildx builder

Chỉ cần thực hiện một lần trên mỗi máy:

```bash
docker buildx create \
  --name multiarch-builder \
  --driver docker-container \
  --use

docker buildx inspect --bootstrap
```

Kiểm tra builder đang được chọn và các platform được hỗ trợ:

```bash
docker buildx ls
```

### 3. Đăng nhập registry

Với Docker Hub:

```bash
docker login
```

Với registry khác:

```bash
docker login <registry-domain>
```

### 4. Build và push toàn bộ image

Docker Compose v2 sử dụng BuildKit/Buildx cho quá trình build. Khi đã chọn builder ở bước trên, chạy:

```bash
docker compose build --push
```

Build và push riêng một service:

```bash
docker compose build --push php-8.2
```

Các biến sau chỉ cần thiết khi dùng Docker Compose cũ; với Docker Compose v2 hiện đại thường không cần thiết lập thủ công:

```bash
export DOCKER_BUILDKIT=1
export COMPOSE_DOCKER_CLI_BUILD=1
```

### 5. Kiểm tra image đã publish

```bash
docker buildx imagetools inspect \
  <dockerhub-username>/server-php:8.2-v1.0.0
```

Hoặc:

```bash
docker manifest inspect \
  <dockerhub-username>/server-php:8.2-v1.0.0
```

Kết quả cần chứa manifest cho cả `linux/amd64` và `linux/arm64`.

### Lưu ý khi build đa kiến trúc

- Dùng `--push` để đẩy kết quả đa kiến trúc thẳng lên registry. Docker image store kiểu cũ không thể nạp nhiều platform dưới cùng một tag local.
- Cross-build có thể dùng QEMU và chậm hơn native build, đặc biệt ở các bước compile PHP extension.
- Base image và package được cài trong Dockerfile phải tồn tại trên cả hai kiến trúc.
- Không chạy `docker compose up` trực tiếp với cấu hình publish nếu các tag image trên registry chưa tồn tại.
- Không dùng cùng một tag cho các nội dung release khác nhau; nên dùng tag phiên bản rõ ràng như `v1.0.0`.

Tham khảo tài liệu chính thức: [Docker Compose Build Specification](https://docs.docker.com/reference/compose-file/build/) và [Docker multi-platform builds](https://docs.docker.com/build/building/multi-platform/).

### Windows: Install / Create PHP version from Server Manager fails

Bundled PHP versions (`php-7.4` … `php-8.5`) and versions you **Install** from the Manager catalog both use local images `multi-php-local:…`. The first run must **build** before the container can be created. That build pulls a base image from Docker Hub (`php:…-fpm` / `…-fpm-alpine`).

On **Windows Docker Desktop**, this step sometimes fails even when general internet works. Typical log lines (under `php-controller-runtime/status/`):

- `lookup auth.docker.io … network is unreachable`
- `failed to authorize: failed to fetch anonymous token`
- `failed to resolve source metadata for docker.io/library/php:…`

macOS is less affected by this Desktop DNS flakiness.

**What to do:**

1. Confirm Docker can reach Hub from the host:

```powershell
docker pull hello-world
# Or pull the base tag shown in the error / Dockerfile, for example:
docker pull php:8.5.7-fpm-alpine
```

2. If pull succeeds, open Manager again and click **Create** (or **Install** once more). Building can take several minutes the first time.

3. Inspect the last failure:

```powershell
Get-Content .\php-controller-runtime\status\last-create-error.log -Tail 40
Get-Content .\php-controller-runtime\status\<service>.last-install-version.log -Tail 40
```

4. `php-controller` retries a build or pull up to 4 times when the log is this DNS failure. Restart the `php-controller` container after updating the script so the next Create uses the retry.

5. If it still reports `192.168.65.7:53 … network is unreachable`, that address is Docker Desktop's internal DNS, not the host network. Turn off **Use kernel networking for UDP** (Docker Desktop → Settings → Resources → Network) and Apply & Restart. Or restart Docker Desktop; on Windows, `wsl --shutdown` then start Docker again. Switching DNS to `8.8.8.8` only helps a real lookup timeout, not a missing route to `192.168.65.7`.

6. Prefer a bundled Hub version when you do not need a specific patch/alpine/trixie tag — no local Dockerfile build is required.

Optional: run `scripts\hosts\ensure_hosts_env.ps1` once so `.env` gets `HOST_PROJECT_PATH` with forward slashes (`D:/…`). That path is used when `php-controller` rewrites bind mounts for Create/Install.

### Windows: `env.json` became a folder

If Docker once bind-mounted a missing `env.json` as a **directory**, delete that folder, then let `env-init` recreate the file (`docker compose up -d` or copy from `env.example.json`). Compose mounts the project directory (not the file alone) to avoid this.

### Error `networks.app-network conflicts with imported resource`

**Cause:** The root `docker-compose.yml` defines `networks.app-network` with custom `ipam` settings (fixed subnet `10.213.53.0/24` for internal DNS), while included fragments (`compose/*.yml`) redeclared `networks: app-network: driver: bridge` without `ipam`. Docker Compose v2 detects conflicting definitions between the parent project and imported resources.

**Fix:** Define `networks: app-network:` only once in the root `docker-compose.yml`. In `compose/*.yml` fragments, services only need to join the network via `networks: - app-network`; do not redeclare the top-level `networks:` block at the end of fragment files.

### Error `no configured subnet or ip-range contain the IP address 10.213.53.53`

**Cause:** The network `multi-php-docker-serve_app-network` already existed on the Docker daemon with an auto-assigned subnet (e.g. `172.19.0.0/16`) from before the project introduced fixed subnet routing. Docker daemon does not automatically update the subnet of an existing network, so assigning the static IP `10.213.53.53` fails.

**Fix:** Remove the outdated network so Docker Compose recreates it with the configured `10.213.53.0/24` subnet:

```bash
docker network rm multi-php-docker-serve_app-network
```

Then bring the stack back up:

```bash
docker compose up -d
```

## Repository structure

```text
.
├── compose/                 # Compose fragments (PHP+Supervisor, mysql, postgres, redis, rabbitmq, kafka, mailpit, minio)
│   ├── kafka.yml
│   ├── mailpit.yml
│   ├── minio.yml
│   ├── mysql.yml
│   ├── php-7.4.yml
│   ├── php-8.0.yml
│   ├── php-8.1.yml
│   ├── php-8.2.yml
│   ├── php-8.3.yml
│   ├── php-8.4.yml
│   ├── php-8.5.yml
│   ├── postgres.yml
│   ├── rabbitmq.yml
│   └── redis.yml
├── configs/                 # PHP and Supervisor configuration
│   └── supervisor.d/        # Workers per version (php8.5/, php8.4/, …)
├── docker_files/            # Dockerfiles used to build services
├── mysql/                   # MySQL configuration
├── nginx/
│   ├── examples/            # Virtual-host template
│   ├── ssl/                 # Per-site certificates (gitignored)
│   ├── logs/                # Nginx logs
│   └── templates/           # Configuration generated from env.json
├── scripts/                 # Startup and configuration scripts
│   ├── php/                 # php-controller + install/uninstall extension
│   ├── nginx/               # auto-add-template, reload, watch
│   ├── hosts/               # add_hostname, ensure_hosts_env, protocol handlers
│   ├── docker/              # entrypoint, supervisord, compose wrappers
│   └── macos/               # MultiPhpHosts.app (protocol helper, gitignored)
├── server/
│   ├── manager/             # Manager source (UI is baked into the manager image)
│   └── source/              # Projects for every PHP version
├── docker-compose.yml       # Root: include + nginx/manager/php-controller/env-init
├── env.example.json         # Committed project/domain template
└── env.json                 # Local configuration ignored by Git
```

## Contributing

### Report a bug (create an Issue)

If something breaks or behaves incorrectly, open a GitHub Issue instead of only messaging privately. That keeps a clear record and helps others find the same problem.

1. Go to [Issues](https://github.com/hailong289/multi-php-docker/issues).
2. Click **New issue**.
3. Use a short title that describes the problem.
4. In the body, include:
   - Steps to reproduce
   - Expected vs actual behavior
   - OS (Windows / macOS / Linux), Docker version (`docker --version`), Compose version (`docker compose version`)
   - Relevant logs (`docker compose logs …`, Manager UI errors, or files under `runtime/` / `php-controller-runtime/status/`)
5. Submit the issue. Do not put passwords, tokens, or private project paths in the report.

### Create a branch for a fix or feature

Do not commit fixes directly on `master`. Create a branch from the latest `master`, then open a pull request.

```bash
# Update master
git checkout master
git pull origin master

# Create and switch to a new branch
git checkout -b fix/short-description
# Examples:
#   git checkout -b fix/nginx-reload-timeout
#   git checkout -b feat/add-php-8.6
```

Suggested branch name prefixes:

| Prefix | Use for |
| --- | --- |
| `fix/` | Bug fix |
| `feat/` | New feature |
| `docs/` | Documentation only |
| `chore/` | Build, CI, or tooling |

Then commit, push, and open a PR:

```bash
git add .
git commit -m "Describe why this change exists"
git push -u origin HEAD
```

On GitHub, open a **Pull request** into `master` and link the related Issue (for example `Fixes #123`).

## Author

This project is maintained by **Hải Long**.

For inquiries, collaboration, or feedback, please reach out via:

| | |
| --- | --- |
| Email | [longdh2.dev@gmail.com](mailto:longdh2.dev@gmail.com) |
| LinkedIn | [Hải Long](https://www.linkedin.com/in/h%E1%BA%A3i-long-729355219/) |
