[English](development.md) | [Tiếng Việt](development.vi.md)

# Development from source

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
DEVCOVE_IMAGE_REPO=devcove-local DEVCOVE_PULL_POLICY=build docker compose -f docker-compose.yml -f docker-compose.dev.yml up -d --build
```

This starts Server Manager and PHP Controller. `env-init` runs first and exits after ensuring `env.json` exists. Nginx, PHP (including 8.5), MySQL, PostgreSQL, Redis, RabbitMQ, Kafka, Mailpit, MinIO, and Supervisor stay off until you start them from Server Manager.

`php-controller` infers `HOST_PROJECT_PATH` from the `/project` bind mount. Existing `.env` values remain supported as backward-compatible overrides, but they are not required.

Later starts:

```bash
docker compose up -d
docker compose ps
```

### 4. Open Server Manager

The Manager UI lives in the local image `devcove-local:manager`. `docker compose build manager` builds the frontend inside that image — you do not need a separate `npm run build` on the host. Built Vite files under `server/manager/public/` are gitignored.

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

The browser opens `devcove-hosts:write` and writes hosts (UAC on Windows / admin prompt on macOS). Allow the app if the browser asks.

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

## Pre-built Docker Hub images

Pre-built Docker Hub images (`${DEVCOVE_IMAGE_REPO:-long301001/devcove}`):

| Service | Image |
| --- | --- |
| `nginx` | `long301001/devcove:nginx` |
| `apache` | `long301001/devcove:apache` |
| `manager` | `long301001/devcove:manager` |
| `php-8.6`, `supervisor-8.6` | `long301001/devcove:php-8.6` |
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
| `dns` | `long301001/devcove:dns` |
| `env-init` | `long301001/devcove:env-init` |

## Adding another PHP version

PHP 7.4 and 8.0–8.6 are already shipped. Use this section for a newer release (for example 8.7) or a custom image. Check extension and system-package compatibility. You can copy `compose/php-8.6.yml` and `docker_files/php8.6.Dockerfile` as templates.

### 1. Create the Dockerfile

```bash
cp docker_files/php8.6.Dockerfile docker_files/php8.7.Dockerfile
```

Change the base image (for example `FROM public.ecr.aws/docker/library/php:8.7-fpm-alpine`). Keep or adjust packages and extensions; current 8.x images typically include `pdo_mysql`, `mysqli`, `gd`, `zip`, `sockets`, `pcntl`, `mbstring` (installed explicitly on 8.6+), and Redis. Install `pdo_pgsql` / `pgsql` from Server Manager when the project uses PostgreSQL.

### 2. Create PHP config and Supervisor dirs

```bash
mkdir -p configs/php8.7 configs/supervisor.d/php8.7 logs/supervisor-8.7
cp configs/php8.6/php.ini configs/php8.7/php.ini
cp configs/supervisor.d/worker.conf.example configs/supervisor.d/php8.7/worker.conf
```

### 3. Add a Compose fragment and include

Create `compose/php-8.7.yml` (PHP-FPM + Supervisor, profiles `php-8.7` / `supervisor-8.7`) from `compose/php-8.6.yml`, then add an `include` in `docker-compose.yml` with `project_directory: .`. Do not publish port `9000` to the host — Nginx reaches PHP-FPM on `app-network`.

For a custom Hub image instead of a local build: set `image: <registry>/<name>:php-8.7` and omit `build`. For a local build: declare `build` on the PHP service (Supervisor reuses the same image name).

### 4. Declare the project and Controller allowlist

In `env.json`, `CONTAINER_PHP_VERSION` must match `container_name`. If you use Server Manager / `php-controller`, add the new service to the controller allowlist (same pattern as the existing `php-8.x` services).

### 5. Pull/build and verify

```bash
./scripts/hosts/add_hostname.sh
docker compose --profile php-8.7 pull php-8.7   # or: docker compose build php-8.7
docker compose --profile php-8.7 up -d php-8.7
docker compose up -d --force-recreate nginx

docker compose exec php-8.7 php -v
docker compose exec nginx nginx -t
```

Then open the matching domain. If an extension fails to build, check support on the new PHP version and the system packages in the Dockerfile.

## Build multi-architecture images with Docker Buildx

This section is for publishing images that support both:

- `linux/amd64`: Intel/AMD machines, most Windows/Linux machines.
- `linux/arm64`: Apple Silicon and ARM64 machines.

For local use only, you do not need a multi-architecture setup. Use `docker compose build` and Docker builds for your machine's native architecture.

### 1. Declare platforms in `docker-compose.yml`

Add `platforms` inside `build` for every service you publish. `image` must also be a full name on Docker Hub or a registry you can push to:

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

Apply the same structure to `php-8.0`, `php-8.1`, `php-7.4`, `mysql`, `postgres`, `redis`, and `rabbitmq`. The `supervisor` service has no `build`; it keeps using the same image as `php-8.2`.

> Do not push local tags such as `server-php:8.2-local`. Rename them to `<registry>/<namespace>/<image>:<tag>`, for example `docker.io/my-user/server-php:8.2-v1.0.0`.

### 2. Create a Buildx builder

Only needed once per machine:

```bash
docker buildx create \
  --name multiarch-builder \
  --driver docker-container \
  --use

docker buildx inspect --bootstrap
```

Check the selected builder and its supported platforms:

```bash
docker buildx ls
```

### 3. Log in to the registry

Docker Hub:

```bash
docker login
```

Another registry:

```bash
docker login <registry-domain>
```

### 4. Build and push all images

Docker Compose v2 uses BuildKit/Buildx for builds. With the builder from the previous step selected, run:

```bash
docker compose build --push
```

Build and push a single service:

```bash
docker compose build --push php-8.2
```

These variables are only needed with old Docker Compose versions; modern Docker Compose v2 usually does not need them:

```bash
export DOCKER_BUILDKIT=1
export COMPOSE_DOCKER_CLI_BUILD=1
```

### 5. Verify the published image

```bash
docker buildx imagetools inspect \
  <dockerhub-username>/server-php:8.2-v1.0.0
```

Or:

```bash
docker manifest inspect \
  <dockerhub-username>/server-php:8.2-v1.0.0
```

The output must include manifests for both `linux/amd64` and `linux/arm64`.

### Multi-architecture build notes

- Use `--push` to send the multi-architecture result straight to the registry. The classic Docker image store cannot load several platforms under one local tag.
- Cross-builds may use QEMU and are slower than native builds, especially when compiling PHP extensions.
- Base images and packages installed in the Dockerfiles must exist for both architectures.
- Do not run `docker compose up` directly with the publish configuration if the image tags do not exist in the registry yet.
- Do not reuse one tag for different release contents; use explicit version tags such as `v1.0.0`.

Official references: [Docker Compose Build Specification](https://docs.docker.com/reference/compose-file/build/) and [Docker multi-platform builds](https://docs.docker.com/build/building/multi-platform/).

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
│   ├── php-8.6.yml
│   ├── postgres.yml
│   ├── rabbitmq.yml
│   └── redis.yml
├── configs/                 # PHP and Supervisor configuration
│   └── supervisor.d/        # Workers per version (php8.6/, php8.5/, php8.4/, …)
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
│   └── macos/               # DevcoveHosts.app (protocol helper, gitignored)
├── server/
│   ├── manager/             # Manager source (UI is baked into the manager image)
│   └── source/              # Projects for every PHP version
├── docker-compose.yml       # Root: include + nginx/manager/php-controller/env-init
├── env.example.json         # Committed project/domain template
└── env.json                 # Local configuration ignored by Git
```
