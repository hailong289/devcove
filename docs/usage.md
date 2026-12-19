[English](usage.md) | [Tiếng Việt](usage.vi.md)

# Using Devcove

## Manage servers in the web interface

Server Manager can:

- List the virtual servers currently stored in `env.json`.
- Add, edit, and delete servers.
- Open an inline **Terminal** on Home for a shell inside that server’s PHP container (container must be running; Manager needs read-write Docker socket access).
- Select PHP 7.4, 8.0, 8.1, 8.2, 8.3, 8.4, 8.5, or 8.6.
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
- Track configuration edits, container operations, PHP extension installs, and background jobs in a centralized **Activity log** (`Monitoring → Activity log`). Up to 500 recent entries are kept in `runtime/activity-log.json` with category/status/search filters, correlation IDs, secret redaction, and on-demand links to existing service action logs (this is an operational log, not a tamper-proof security audit log).
- Browse automatic pre-save snapshots and roll back validated revisions of `env.json`, `php.ini`, Compose YAML, Nginx templates, and Apache vhosts in **Config history** (`Monitoring → Config history`), with side-by-side diff, external-edit detection, and secret masking in previews.
- Run root-cause diagnostics in **Doctor** (`Monitoring → Doctor`) covering Docker endpoint, web server config, host port conflicts, backing service connectivity, PHP-FPM, source mounts, and host DNS/hosts, with confirmed quick-fix actions and redacted JSON report export.
- Persist PHP extensions into a managed block inside each PHP service's Dockerfile from **PHP Versions → Details** (preserving user customizations, validating version/variant compatibility, previewing the Dockerfile diff before saving, and rebuilding intentionally).
- Group related sites, PHP services, databases, and Supervisor workers in **Workspaces** (`Sites → Workspaces`) to start/stop in dependency order while keeping shared services running for other active workspaces.
- Set up new Laravel, Symfony, or WordPress projects through **Project wizard** (`Sites → Project wizard`) with plan preview, non-destructive `.env` and Supervisor worker creation, network download notices, and confirmed cleanup of created resources.
- Enable **HTTPS** per site (opt-in). Leave the certificate files empty to generate a self-signed cert, or upload a `.crt`/`.pem` and `.key`. HTTP (port 80) and HTTPS (port 443) both keep serving; browsers warn on self-signed certs. Click **Reload Nginx config** after changing SSL. Certificates are stored in `nginx/ssl/<app-name>/` and are not committed to Git. After pulling this change, recreate Nginx once (`docker compose up -d nginx`) so `./nginx/ssl` is mounted.

The **PHP Versions** card shows `Running`, `Stopped`, `Not created`, or `Processing`. No PHP container is created by `docker compose up -d`. Click **Create** in the UI (equivalent to `docker compose --profile … create …`), then use **Start**. You can still create manually:

```bash
docker compose --profile php-8.1 create php-8.1
```

**Add version** opens the Hub catalog. Installing a catalog tag (for example alpine) scaffolds Compose/Dockerfile files and **builds** a local image; on Windows, Docker Desktop DNS can interrupt that build — see **Troubleshooting → Windows: Install / Create PHP version**.
Then refresh Server Manager to use the controls. The controller accepts PHP 8.6–7.4 (`php-8.x` compose services) plus Create, Start, Stop, and Restart; it does not delete containers. The controller infers the repository path on the Docker host from the `/project` mount; `HOST_PROJECT_PATH` in `.env` is only a backward-compatible override.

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
| `CONTAINER_PHP_VERSION` | `php8.6_container` … `php8.0_container`, or `php7.4_container` |
| `ENABLED` | When `false`, the site is skipped by Nginx generation |
| `SSL_ENABLED` | When `true`, Nginx also listens on 443 if `nginx/ssl/<APP_NAME>/{cert,key}.pem` exist |
| `SSL_MODE` | `generated` (self-signed) or `uploaded`; only stored when SSL is on |

### Hosts CLI

The stack starts without mounting the OS hosts file. Manager reads `runtime/hosts.status.json` from the optional host helper. Before the helper runs, domains show **Unknown** and the UI still provides a manual fallback. The script only edits the `# devcove:managed:*` block.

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

Nginx starts with `docker compose up -d`. Every PHP version has a Compose profile with the same name (`php-8.6`, `php-8.5`, `php-8.4`, `php-8.3`, `php-8.2`, `php-8.1`, `php-8.0`, `php-7.4`):

```bash
docker compose up -d nginx
docker compose --profile php-8.6 up -d php-8.6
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

Development images are already `devcove-local:*` and already declare `build`. To change extensions, packages, or configuration, edit the matching Dockerfile and rebuild that service.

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

Valid service names: `env-init`, `nginx`, `php-8.6`, `php-8.5`, `php-8.4`, `php-8.3`, `php-8.2`, `php-8.1`, `php-8.0`, `php-7.4`, `supervisor-8.6`, `supervisor-8.5`, `supervisor-8.4`, `supervisor-8.3`, `supervisor-8.2`, `supervisor-8.1`, `supervisor-8.0`, `supervisor-7.4`, `manager`, `php-controller`, `mysql`, `postgres`, `redis`, `rabbitmq`, `kafka`, `mailpit`, and `minio`.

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

## Default services and ports

| Service | Container | Host ports | Default configuration |
| --- | --- | --- | --- |
| Nginx | `nginx_container` | `80`, `443` (configurable) | Serves domains defined in `env.json` |
| PHP 8.6 | `php8.6_container` | Not published | PHP-FPM on port `9000` inside the Docker network (profile) |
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

Pre-built image tags: see [Pre-built Docker Hub images](development.md#pre-built-docker-hub-images).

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
