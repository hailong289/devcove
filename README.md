[English](README.md) | [Tiếng Việt](README.vi.md)

# Devcove — Local PHP Development Environment with Docker

**Every PHP project on your machine, each with its own PHP version, domain, and database, running side by side in Docker.**

[![GitHub release](https://img.shields.io/github/v/release/hailong289/devcove)](https://github.com/hailong289/devcove/releases)
[![License: MIT](https://img.shields.io/github/license/hailong289/devcove)](LICENSE)
[![Video Guide on YouTube](https://img.shields.io/badge/YouTube-Video%20Guide-red?logo=youtube&logoColor=white)](https://www.youtube.com/watch?v=LDnBWYJIeQk)

Most PHP developers know the routine. One project still runs on PHP 7.4, another needs 8.3, and the new one wants 8.6. One talks to MySQL, another to PostgreSQL, and a third needs Redis and a queue worker. Installing all of that on one machine, and keeping the pieces from stepping on each other, costs hours you would rather spend writing code.

Devcove moves the whole stack into Docker and hands you the controls. Point it at the folder where your projects live, and each project gets its own PHP version, a local domain such as `my-app.test` with HTTPS, and only the services it needs. You run everything from a web interface, a desktop app, or one command-line tool. Devcove works on macOS, Windows, and Linux, and the only thing it needs from your machine is Docker.

## Video Guide

[![How to use Devcove on YouTube](https://img.youtube.com/vi/LDnBWYJIeQk/hqdefault.jpg)](https://www.youtube.com/watch?v=LDnBWYJIeQk)

*Click the thumbnail above to watch the step-by-step usage guide on YouTube.*

## What you get

- **Every PHP version at once.** PHP 7.4 and 8.0 through 8.6 run side by side, so an old Laravel app and a brand-new one can be open in the same afternoon.
- **A control panel instead of config files.** Server Manager, a web interface, adds sites (including a guided Laravel/Symfony/WordPress project wizard), groups services into Workspaces, persists PHP extensions into Dockerfiles, tracks changes with Config History & Rollback and a centralized Activity Log, diagnoses stack issues with Doctor, and updates your `hosts` file for you.
- **Services that wait until you need them.** MySQL, PostgreSQL, Redis, RabbitMQ, Kafka, Mailpit for catching outgoing email, and MinIO for S3-style storage all stay off until you switch them on.
- **Real domains, real HTTPS.** Each site gets its own name, served by Nginx or Apache, with certificates your browser trusts through mkcert.
- **Background jobs handled.** Queue workers and schedulers run under Supervisor, which you install and manage from Server Manager.
- **Fast on any machine.** Pre-built images for both `amd64` and `arm64` run natively on Intel, AMD, and Apple Silicon.

## Install

Devcove needs Docker (Docker Desktop, OrbStack, Colima, or Docker Engine) with Docker Compose v2. Choose whichever way of installing suits you.

**With Homebrew** on macOS or Linux, you can install the command-line tool, the desktop app, or both:

```bash
brew tap hailong289/devcove
brew trust hailong289/devcove # Homebrew 6+
brew install devcove          # command-line tool
brew install --cask devcove   # desktop app (macOS)
```

**With the install script**, the command-line tool is one line away:

```bash
# macOS, Linux, WSL
curl -fsSL https://raw.githubusercontent.com/hailong289/devcove/master/scripts/install.sh | sh
```

```powershell
# Windows (PowerShell)
irm https://raw.githubusercontent.com/hailong289/devcove/master/scripts/install.ps1 | iex
```

**As a desktop app**, download the installer for your system from [GitHub Releases](https://github.com/hailong289/devcove/releases): `.dmg` for macOS on Apple Silicon, `-setup.exe` or `.msi` for Windows, and `.AppImage` or `.deb` for Linux. Open the app, choose your projects folder, and click **Start**. The [desktop app guide](desktop/README.md) covers the rest.

## Your first site

If you installed the command-line tool, three commands bring Devcove to life. Desktop app users can skip them and just click **Start**.

```bash
devcove init ~/code    # use ~/code as your projects folder
devcove up             # start Docker if needed, download images, and start Server Manager
devcove open           # open Server Manager in your browser
```

Server Manager opens at `http://127.0.0.1:8080/server-manage/`. This is where you will spend most of your time, and getting a project online takes three steps:

1. **Add a server.** Give it a name, a domain such as `my-app.test`, a PHP version, and the folder to serve. For a Laravel project, that folder is `public`.
2. **Start Nginx and PHP.** On the **Nginx** and **PHP versions** pages, click **Create**, then **Start**.
3. **Register the domain.** Click **Add domain**, then **Write hosts (Admin)**. Your system asks for administrator permission once, and then `http://my-app.test` is ready in the browser.

Installing with `devcove init` or the desktop app sets up the helper that writes your `hosts` file. If you are running Devcove from source, [Open Server Manager](docs/development.md#4-open-server-manager) explains how to set it up yourself.

From then on, these commands cover daily work:

- `devcove docker start` — start Docker (Docker Desktop, OrbStack, Rancher Desktop, or Colima) and wait until ready
- `devcove status` — show Docker, Server Manager, and service container status
- `devcove stop` — stop running containers without removing them
- `devcove restart` — restart Devcove containers
- `devcove down` — stop and remove containers and network (database volumes are preserved)
- `devcove update` — sync bundled stack files and pull the latest pre-built images
- `devcove logs [service] -f` — view or follow logs for a service (defaults to `manager`)
- `devcove shell <service>` — open an interactive shell inside a running container (for example, `devcove shell php-8.5`)
- `devcove config get [key]` / `devcove config set source <dir>` — inspect or update configuration
- `devcove doctor` — check Docker, Compose, port `8080`, and stack configuration
- `devcove version` — print CLI version and embedded stack hash

## Connecting to databases

Your code runs inside Docker, so it reaches each service by its container name rather than `localhost`. For a typical Laravel app, the database lines in `.env` look like this:

```dotenv
DB_HOST=mysql_container      # PostgreSQL: postgres_container
DB_USERNAME=root
DB_PASSWORD=1
REDIS_HOST=redis_container
```

Tools on your own machine, such as TablePlus, DBeaver, or a terminal client, connect through `127.0.0.1` on these ports:

| Service | Ports | Login |
| --- | --- | --- |
| Nginx / Apache | `80`, `443` | — |
| MySQL | `3306` | `root` / `1` |
| PostgreSQL | `5432` | `postgres` / `1` |
| Redis | `6379` | no password |
| RabbitMQ | `5672`, web UI `15672` | `admin` / `admin` |
| Kafka | `9092` | — |
| Mailpit | SMTP `1025`, web UI `8025` | — |
| MinIO | API `9000`, console `9001` | `minioadmin` / `minioadmin` |
| Server Manager | `127.0.0.1:8080` | — |

Settings for RabbitMQ, Kafka, Mailpit, and MinIO are in [Connecting applications to services](docs/usage.md#connecting-applications-to-services), and container names and image tags are in [Default services and ports](docs/usage.md#default-services-and-ports).

## See it in action

| Setting up from source | Creating services |
| --- | --- |
| [![Setting up from source](https://img.youtube.com/vi/rUI_mtbsIIU/hqdefault.jpg)](https://youtu.be/rUI_mtbsIIU) | [![Creating services](https://img.youtube.com/vi/2fw1NnIO-uo/hqdefault.jpg)](https://youtu.be/2fw1NnIO-uo) |

## When something goes wrong

Most problems have a known fix. Start with the one that matches what you see:

- [The domain does not open](docs/troubleshooting.md#a-domain-does-not-open)
- [The page shows 404 or `File not found`](docs/troubleshooting.md#404-or-file-not-found)
- [A port is already in use](docs/troubleshooting.md#a-port-is-already-in-use)
- [PHP cannot reach MySQL, Redis, or another service](docs/troubleshooting.md#php-cannot-reach-mysql-redis-or-another-service)
- [Installing a PHP version fails on Windows](docs/troubleshooting.md#installing-a-php-version-fails-on-windows)
- [Docker reports `no configured subnet or ip-range contain the IP address`](docs/troubleshooting.md#no-configured-subnet-or-ip-range-contain-the-ip-address-102135353)

If yours is not on the list, [open an issue](https://github.com/hailong289/devcove/issues).

## Learn more

- [Using Devcove](docs/usage.md): Server Manager in depth, PHP extensions, `env.json`, Compose profiles, everyday commands, and MySQL backups.
- [Background workers with Supervisor](docs/supervisor.md): running queues and schedulers.
- [Development from source](docs/development.md): running Devcove from source, adding a PHP version, and building multi-architecture images.
- [Desktop app](desktop/README.md)

## Contributing

Bug reports, ideas, and pull requests are all welcome. [CONTRIBUTING.md](CONTRIBUTING.md) explains how to get started.

## Author

Devcove is built and maintained by **Hải Long**. Questions, feedback, or ideas for working together are welcome at [longdh2.dev@gmail.com](mailto:longdh2.dev@gmail.com) or on [LinkedIn](https://www.linkedin.com/in/h%E1%BA%A3i-long-729355219/).

## License

Devcove is free and open source under the [MIT License](LICENSE).
