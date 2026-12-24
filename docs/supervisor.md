[English](supervisor.md) | [Tiếng Việt](supervisor.vi.md)

# Background workers with Supervisor

The `php-8.5` and `supervisor-8.5` services both use the local `devcove-local:php-8.5` image. They also mount the shared source directory at `server/source` (`/var/www/source` in the container) and the same `php.ini`. Supervisor runs workers in its own container; it does not control processes inside the PHP-FPM container.

### Manage workers in Server Manager

Open Server Manager → **Supervisor** and pick the PHP version:

1. Click **Install**, then **Start**, to create and run the Supervisor container for that version.
2. Create a `.conf` file for your worker (example below). Creating, saving, or deleting a `.conf` file restarts Supervisor automatically.
3. Start, stop, or restart Supervisor and read worker logs on the same page.

You do not need `docker compose` or `supervisorctl` for any of this. The commands below are only for running without Server Manager.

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

### Start workers without Server Manager

```bash
# Start PHP-FPM and Supervisor from the local image
docker compose --profile supervisor-8.5 up -d supervisor-8.5

# View container and worker logs
docker compose logs -f supervisor-8.5
ls logs/supervisor-8.5
```

Supervisor uses `mysql_container`, `postgres_container`, `redis_container`, `rabbitmq_container`, `kafka_container`, `mailpit_container`, and `minio_container` as hostnames inside `app-network`. `depends_on` with `required: false` only orders startup when the MySQL/PostgreSQL/Redis/RabbitMQ/Kafka/Mailpit/MinIO profiles are enabled; it does not guarantee that a dependency is ready to accept connections, so workers should retry failed connections.

### Using Supervisor with other PHP versions

Each Supervisor container contains one PHP runtime. PHP (+ Supervisor) lives in `compose/php-X.Y.yml`. MySQL, PostgreSQL, Redis, RabbitMQ, Kafka, Mailpit, and MinIO are shared and defined in `compose/mysql.yml`, `compose/postgres.yml`, `compose/redis.yml`, `compose/rabbitmq.yml`, `compose/kafka.yml`, `compose/mailpit.yml`, and `compose/minio.yml`. The root `docker-compose.yml` `include`s those files.

| PHP-FPM service | Supervisor service | File | Shared image |
| --- | --- | --- | --- |
| `php-8.6` | `supervisor-8.6` | `compose/php-8.6.yml` | `devcove-local:php-8.6` |
| `php-8.5` | `supervisor-8.5` | `compose/php-8.5.yml` | `devcove-local:php-8.5` |
| `php-8.4` | `supervisor-8.4` | `compose/php-8.4.yml` | `devcove-local:php-8.4` |
| `php-8.3` | `supervisor-8.3` | `compose/php-8.3.yml` | `devcove-local:php-8.3` |
| `php-8.2` | `supervisor-8.2` | `compose/php-8.2.yml` | `devcove-local:php-8.2` |
| `php-8.1` | `supervisor-8.1` | `compose/php-8.1.yml` | `devcove-local:php-8.1` |
| `php-8.0` | `supervisor-8.0` | `compose/php-8.0.yml` | `devcove-local:php-8.0` |
| `php-7.4` | `supervisor-7.4` | `compose/php-7.4.yml` | PHP 7.4 image (must include Supervisor) |

Do not add `build` to a Supervisor service. For a custom image, only the matching PHP-FPM service declares `build`; the Supervisor service reuses the same image name to prevent duplicate builds.

Per-version workers: put `.conf` files in `configs/supervisor.d/php8.6`, `php8.5` (default PHP), `php8.4`, `php8.3`, `php8.2`, `php8.1`, `php8.0`, or `php7.4`.

#### Supervisor for optional PHP versions (8.4 / 8.3 / 8.2 / 8.1 / 8.0)

In Server Manager, just pick the version on the **Supervisor** page. Without it:

```bash
# Example PHP 8.3 — swap 8.3 for 8.4 / 8.2 / 8.1 / 8.0 as needed
cp configs/supervisor.d/worker.conf.example \
   configs/supervisor.d/php8.3/worker.conf
# Edit directory/command in worker.conf

docker compose --profile php-8.3 --profile supervisor-8.3 up -d php-8.3 supervisor-8.3
```

Same pattern for profiles `php-8.4` / `supervisor-8.4`, `php-8.2` / `supervisor-8.2`, `php-8.1` / `supervisor-8.1`, and `php-8.0` / `supervisor-8.0`.

#### PHP 7.4 Supervisor example

The provided PHP 7.4 image does not currently include Supervisor, so **Install** in Server Manager does not work for PHP 7.4 yet. To run `supervisor-7.4`, create a custom image: add `supervisor` to the package list in `docker_files/php7.Dockerfile`, change the image of `php-7.4` (and `supervisor-7.4` in `compose/php-7.4.yml`) to your own name, and add `build` as described under **Build custom images**.

```dockerfile
RUN apk add --no-cache supervisor
```

```bash
cp configs/supervisor.d/worker.conf.example \
   configs/supervisor.d/php7.4/worker.conf

docker compose build php-7.4
docker compose --profile php-7.4 up -d php-7.4 supervisor-7.4
```

Update `directory` in each `worker.conf` to match the PHP version's source path. Separate configuration and log directories per version prevent workers from being loaded by the wrong runtime. To add Supervisor for a PHP version newer than 8.6, see **Adding another PHP version** and copy the pattern from `compose/php-8.6.yml`.

### Run commands inside containers

```bash
docker compose exec php-8.6 php -v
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
