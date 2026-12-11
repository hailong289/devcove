[English](troubleshooting.md) | [Tiếng Việt](troubleshooting.vi.md)

# Troubleshooting

### A domain does not open

Check that the domain is in your `hosts` file (the Manager shows its state on each site), then run `docker compose ps` to make sure Nginx and the site's PHP container are up.

### 404 or `File not found`

`SERVER_PATH` is a path inside the container (`/var/www/source/...`), and that folder must contain `index.php`.

### A port is already in use

Stop the other program, or change the port in the Manager: Nginx on the **Nginx** page, other services under **Services** → **Details**. Without the UI, set the variable in `.env` (for example `MYSQL_HOST_PORT=3307`) and recreate the container.

### PHP cannot reach MySQL, Redis, or another service

Inside a container, `localhost` is the container itself. Use the service name instead: `mysql_container`, `postgres_container`, `redis_container`, and so on (Kafka: `kafka_container:29092`). If the service is not running, start it from **Services** in the Manager.

### Installing a PHP version fails on Windows

The first install builds an image from Docker Hub, and Docker Desktop on Windows sometimes loses DNS (`lookup auth.docker.io … network is unreachable`). Run `docker pull hello-world` to check. If that fails, restart Docker Desktop (or `wsl --shutdown`, then start Docker again) and click **Install** once more.

### `no configured subnet or ip-range contain the IP address 10.213.53.53`

An old Docker network is still around. Remove it and start again:

```bash
docker network rm devcove_app-network
docker compose up -d
```
