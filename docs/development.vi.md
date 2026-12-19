[English](development.md) | [Tiếng Việt](development.vi.md)

# Phát triển từ source

## Cài đặt từ source (Contributor / phát triển cục bộ)

Dành cho contributor muốn chỉnh sửa Dockerfile, Compose hoặc mã nguồn Manager.

### 1. Clone repository

```bash
git clone https://github.com/hailong289/multi-php-docker.git
cd multi-php-docker
```

`env.json` là cấu hình riêng của từng máy và không được push lên Git. Chỉ `env.example.json` được commit làm mẫu. Lần `docker compose up` đầu tiên, `env-init` copy `env.example.json` thành `env.json` nếu file chưa có; file đã tồn tại không bị ghi đè. Sau khi stack chạy, thêm và sửa project trong Server Manager thay vì sửa `env.json` bằng tay.

### 2. Đặt source code vào `server/source`

Mọi phiên bản PHP mount chung một thư mục trên host:

```text
server/source/<project-name>
```

Trong mỗi container PHP và Supervisor, thư mục đó là `/var/www/source`. Chọn phiên bản PHP cho từng site trong Server Manager; đổi version không chuyển file. Checkout cũ còn `server/source_php*` thì chạy `./scripts/migrate-source-path.sh` một lần trước khi tạo lại container.

```text
server/
└── source/
    ├── my-php85-app/
    ├── my-php80-app/
    └── my-php7-app/
```

### 3. Khởi động (kéo pre-built image hoặc build local)

Mặc định `docker compose up -d` kéo sẵn pre-built image `long301001/devcove:*` (không cần chờ build):

```bash
docker compose up -d
```

Khi phát triển cục bộ và muốn build lại image từ Dockerfile trong repo:

```bash
DEVCOVE_IMAGE_REPO=devcove-local DEVCOVE_PULL_POLICY=build docker compose -f docker-compose.yml -f docker-compose.dev.yml up -d --build
```

Lệnh này khởi động Server Manager và PHP Controller. `env-init` chạy trước rồi thoát sau khi đảm bảo có `env.json`. Nginx, PHP (kể cả 8.5), MySQL, PostgreSQL, Redis, RabbitMQ, Kafka, Mailpit, MinIO và Supervisor mặc định tắt — bật chúng từ Server Manager.

`HOST_PROJECT_PATH` được `php-controller` tự suy ra từ bind mount `/project`. `.env` cũ vẫn được hỗ trợ làm override tương thích ngược, nhưng không bắt buộc.

Các lần sau:

```bash
docker compose up -d
docker compose ps
```

### 4. Mở Server Manager

Giao diện Manager nằm trong image local `devcove-local:manager`. `docker compose build manager` build frontend bên trong image — không cần `npm run build` riêng trên máy. File Vite đã build trong `server/manager/public/` được Git bỏ qua.

Mở:

[http://127.0.0.1:8080/server-manage](http://127.0.0.1:8080/server-manage)

Dùng UI này để quản lý virtual server, phiên bản PHP, hosts, Nginx, MySQL, PostgreSQL, Redis, RabbitMQ, Kafka, Mailpit, MinIO và Supervisor. Thứ tự lần đầu:

1. **Thêm server** — tên ứng dụng, domain (ví dụ `my-php85-app.test`), phiên bản PHP và document root. Với Laravel hoặc framework có thư mục public riêng, trỏ document root tới `public`, `webroot` hoặc thư mục chứa `index.php`. Manager ghi `env.json`; không cần sửa file đó bằng tay.
2. **Khởi động Nginx và PHP** — mở **Nginx** và **Các phiên bản PHP**, rồi **Tạo** và **Khởi động** đúng bản mà site dùng. Lúc này mới chỉ có Server Manager và PHP Controller đang chạy.
3. **Ghi hosts** — đăng ký helper một lần trên máy (không bắt buộc để chạy Docker). Sau đó trong Manager dùng **Thêm domain** / **Ghi hosts (Admin)**.

Windows (một lần):

```powershell
powershell -ExecutionPolicy Bypass -File .\scripts\hosts\ensure_hosts_env.ps1
```

macOS (một lần):

```bash
chmod +x scripts/hosts/ensure_hosts_env.sh scripts/hosts/add_hostname.sh scripts/hosts/hosts_protocol_macos.sh
./scripts/hosts/ensure_hosts_env.sh
```

Linux / WSL (watch, không dùng protocol trình duyệt):

```bash
chmod +x scripts/hosts/add_hostname.sh
./scripts/hosts/add_hostname.sh --watch
```

Trình duyệt mở `devcove-hosts:write` rồi ghi hosts (UAC trên Windows / hộp thoại admin trên macOS). Cho phép mở ứng dụng nếu trình duyệt hỏi.

### Tin cậy HTTPS local

Cài [mkcert](https://github.com/FiloSottile/mkcert) trên máy. macOS, một lần:

```bash
chmod +x scripts/ssl/ensure_ssl_protocol_macos.sh scripts/ssl/trust_local_ca.sh scripts/ssl/ssl_protocol_macos.sh
./scripts/ssl/ensure_ssl_protocol_macos.sh
```

Trong Server Manager bấm **Tin cậy HTTPS** trên site dùng chứng chỉ do Manager tạo. Windows: sau `choco install mkcert`, chạy `bash scripts/ssl/trust_local_ca.sh APP DOMAIN` trong shell quyền quản trị.

4. Nhấn **Tải lại cấu hình Nginx**.
5. Mở domain, ví dụ `http://my-php85-app.test`.

Mục tiếp theo liệt kê toàn bộ thao tác trong Server Manager. Định dạng `env.json` thủ công, CLI hosts và lệnh Compose profile là tùy chọn, nằm phía sau.

Khi sửa source PHP hoặc Vue của Manager, build lại image rồi recreate service (Node chạy trong lúc build image, không cần cài trên máy):

```bash
docker compose build manager
docker compose up -d manager
```

Đẩy image (amd64 + arm64) bằng cùng quy trình Buildx với các tag Hub khác:

```bash
docker compose build --push manager
```

## Pre-built image trên Docker Hub

Pre-built images trên Docker Hub (`${DEVCOVE_IMAGE_REPO:-long301001/devcove}`):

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

## Thêm một phiên bản PHP khác

PHP 7.4 và 8.0–8.6 đã có sẵn. Mục này dành cho phiên bản mới hơn (ví dụ 8.7) hoặc image tùy chỉnh. Kiểm tra tính tương thích extension/package với phiên bản PHP đó. Có thể sao chép từ `compose/php-8.6.yml` và `docker_files/php8.6.Dockerfile` làm mẫu.

### 1. Tạo Dockerfile

```bash
cp docker_files/php8.6.Dockerfile docker_files/php8.7.Dockerfile
```

Đổi base image trong Dockerfile (ví dụ `FROM public.ecr.aws/docker/library/php:8.7-fpm-alpine`). Giữ hoặc điều chỉnh package/extension; các bản 8.x hiện có thường gồm `pdo_mysql`, `mysqli`, `gd`, `zip`, `sockets`, `pcntl`, `mbstring` (cài tường minh từ bản 8.6+) và Redis. Cài `pdo_pgsql` / `pgsql` từ Server Manager khi project dùng PostgreSQL.

### 2. Tạo cấu hình PHP và Supervisor

```bash
mkdir -p configs/php8.7 configs/supervisor.d/php8.7 logs/supervisor-8.7
cp configs/php8.6/php.ini configs/php8.7/php.ini
cp configs/supervisor.d/worker.conf.example configs/supervisor.d/php8.7/worker.conf
```

### 3. Thêm Compose fragment và include

Tạo `compose/php-8.7.yml` (PHP-FPM + Supervisor, profile `php-8.7` / `supervisor-8.7`) theo mẫu `compose/php-8.6.yml`, rồi thêm `include` trong `docker-compose.yml` với `project_directory: .`. Không cần public cổng `9000` ra host — Nginx nối PHP-FPM qua `app-network`.

Để dùng image Hub tùy chỉnh thay vì build local: đặt `image: <registry>/<name>:php-8.7` và bỏ khối `build`. Để build local: khai báo `build` trên service PHP (Supervisor dùng cùng tên image).

### 4. Khai báo project và Controller

Trong `env.json`, `CONTAINER_PHP_VERSION` phải trùng `container_name`. Nếu dùng Server Manager / `php-controller`, bổ sung service mới vào allowlist trong script controller (cùng pattern các `php-8.x` hiện có).

### 5. Pull/build và kiểm tra

```bash
./scripts/hosts/add_hostname.sh
docker compose --profile php-8.7 pull php-8.7   # hoặc: docker compose build php-8.7
docker compose --profile php-8.7 up -d php-8.7
docker compose up -d --force-recreate nginx

docker compose exec php-8.7 php -v
docker compose exec nginx nginx -t
```

Sau đó mở domain tương ứng. Nếu build extension thất bại, kiểm tra hỗ trợ trên phiên bản PHP mới và package hệ thống trong Dockerfile.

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

## Cấu trúc repository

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
├── configs/                 # Cấu hình PHP và Supervisor
│   └── supervisor.d/        # Worker theo version (php8.6/, php8.5/, php8.4/, …)
├── docker_files/            # Dockerfile để build các dịch vụ
├── mysql/                   # Cấu hình MySQL
├── nginx/
│   ├── examples/            # Virtual host mẫu
│   ├── ssl/                 # Chứng chỉ từng site (gitignore)
│   ├── logs/                # Log Nginx
│   └── templates/           # Cấu hình được sinh từ env.json
├── scripts/                 # Script khởi động và tạo cấu hình
│   ├── php/                 # php-controller + install/uninstall extension
│   ├── nginx/               # auto-add-template, reload, watch
│   ├── hosts/               # add_hostname, ensure_hosts_env, protocol handlers
│   ├── docker/              # entrypoint, supervisord, compose wrappers
│   └── macos/               # DevcoveHosts.app (protocol helper, gitignored)
├── server/
│   ├── manager/             # Source Manager (UI nằm trong image manager)
│   └── source/              # Project cho mọi phiên bản PHP
├── docker-compose.yml       # Root: include + nginx/manager/php-controller/env-init
├── env.example.json         # Cấu hình project/domain mẫu được commit
└── env.json                 # Cấu hình local, được Git bỏ qua
```
