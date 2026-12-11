[English](troubleshooting.md) | [Tiếng Việt](troubleshooting.vi.md)

# Troubleshooting

### A domain cannot be reached

- Verify that the domain exists in the `hosts` file and points to `127.0.0.1`.
- Run `docker compose ps` to check Nginx and PHP.
- Check the fields in `env.json`, then recreate the Nginx container.

### 404 or `File not found`

- `SERVER_PATH` must be a path inside the container.
- Verify that the document root contains `index.php`.
- Confirm that the source is in the correct PHP 7.4 or 8.0–8.5 directory.

### A port is already in use

Stop the other process, or change the host port: Nginx on the **Nginx** page, other services in **Services** → **Details**. Without the UI, set the matching variable in `.env` (for example `MYSQL_HOST_PORT=3307`; see [`.env.example`](../.env.example)) and recreate the container.

### PHP cannot connect to MySQL, PostgreSQL, Redis, RabbitMQ, Kafka, Mailpit, or MinIO

Inside a container, use `mysql_container`, `postgres_container`, `redis_container`, `rabbitmq_container`, `kafka_container`, `mailpit_container`, and `minio_container` as hostnames instead of `localhost`. Check container status with `docker compose ps`. If a container is not running, enable its profile and start it, for example `docker compose --profile mysql up -d mysql`, `docker compose --profile postgres up -d postgres`, or `docker compose --profile kafka up -d kafka`. For Kafka from PHP use broker `kafka_container:29092`.

### An image fails to build

- View the full build output with `docker compose build --no-cache <service-name>`.
- Check the network connection and Docker daemon.
- Verify Dockerfile names, especially `docker_files/rabbitMQ.Dockerfile` for RabbitMQ.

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
