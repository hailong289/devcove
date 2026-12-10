[English](README.md) | [Tiếng Việt](README.vi.md)

# Devcove

Môi trường phát triển PHP với Docker.

Repository cung cấp môi trường phát triển cục bộ gồm Nginx, Apache, PHP 7.4, PHP 8.0–8.5, MySQL, PostgreSQL, Redis, RabbitMQ, Kafka, Mailpit và MinIO. Mặc định các service kéo sẵn pre-built multi-arch image (`amd64` + `arm64`) từ Docker Hub (`long301001/devcove:<tag>`, có thể đổi qua `DEVCOVE_IMAGE_REPO` hoặc dùng `docker-compose.dev.yml` để build local). Bạn **không cần `git clone` repository** — chỉ cần cài **Devcove Desktop App** hoặc **`devcove` CLI** (qua Homebrew hoặc script 1 dòng) rồi trỏ tới thư mục chứa source code PHP của mình. `docker compose up -d` khởi động Server Manager, DNS và chạy service một lần `env-init` (tạo `env.json` khi file chưa có, rồi thoát). Nginx, mọi phiên bản PHP (kể cả 8.5) và các service khác dùng Compose profile và mặc định tắt cho đến khi bạn bật chúng từ Server Manager.

## Video hướng dẫn

| Clone source | Tạo các dịch vụ |
| --- | --- |
| [![Clone source](https://img.youtube.com/vi/rUI_mtbsIIU/hqdefault.jpg)](https://youtu.be/rUI_mtbsIIU) | [![Tạo các dịch vụ](https://img.youtube.com/vi/2fw1NnIO-uo/hqdefault.jpg)](https://youtu.be/2fw1NnIO-uo) |
| [Xem trên YouTube](https://youtu.be/rUI_mtbsIIU) | [Xem trên YouTube](https://youtu.be/2fw1NnIO-uo) |

## Dịch vụ và cổng mặc định

| Dịch vụ | Container | Cổng host | Thông tin mặc định |
| --- | --- | --- | --- |
| Nginx | `nginx_container` | `80`, `443` (đổi được) | Phục vụ domain trong `env.json` |
| PHP 8.5 | `php8.5_container` | Không public | PHP-FPM cổng `9000` trong Docker network |
| PHP 8.4 | `php8.4_container` | Không public | PHP-FPM cổng `9000` trong Docker network (profile) |
| PHP 8.3 | `php8.3_container` | Không public | PHP-FPM cổng `9000` trong Docker network (profile) |
| PHP 8.2 | `php8.2_container` | Không public | PHP-FPM cổng `9000` trong Docker network (profile) |
| PHP 8.1 | `php8.1_container` | Không public | PHP-FPM cổng `9000` trong Docker network (profile) |
| PHP 8.0 | `php8.0_container` | Không public | PHP-FPM cổng `9000` trong Docker network (profile) |
| PHP 7.4 | `php7.4_container` | Không public | PHP-FPM cổng `9000` trong Docker network (profile) |
| MySQL | `mysql_container` | `3306` | User `root`, password `1` |
| PostgreSQL | `postgres_container` | `5432` | User `postgres`, password `1`, database `postgres` |
| Redis | `redis_container` | `6379` | Không có mật khẩu |
| RabbitMQ | `rabbitmq_container` | `5672`, `15672` | User/password: `admin` / `admin` |
| Kafka | `kafka_container` | `9092` | KRaft 1 node; broker `kafka_container:29092` (Docker) / `localhost:9092` (host) |
| Mailpit | `mailpit_container` | `1025`, `8025` | SMTP `mailpit_container:1025`; Web UI http://localhost:8025 |
| MinIO | `minio_container` | `9000`, `9001` | S3 API `minio_container:9000`; Console http://localhost:9001 (`minioadmin`/`minioadmin`) |
| Supervisor | `supervisor85_container` | Không public | Chạy background worker bằng PHP 8.5 (profile) |
| Server Manager | `manager_container` | `127.0.0.1:8080` | Quản lý virtual server trong `env.json` |
| PHP Controller | `php_controller_container` | Không public | Điều khiển allowlist PHP container qua Docker socket |
| Env Init | `env_init_container` | Không public | Tạo `env.json` nếu thiếu rồi thoát với mã `0` |

`docker compose up -d` khởi động Server Manager và PHP Controller, và chạy `env-init` một lần trước đó (chỉ tạo `env.json` khi file chưa có). PHP 8.5 (`php-8.5`), các bản PHP còn lại, MySQL, PostgreSQL, Redis, RabbitMQ, Kafka, Mailpit, MinIO và Supervisor đều nằm trong profile riêng và mặc định không chạy cho đến khi bạn bật từ Server Manager hoặc bằng `--profile`. `docker compose pull` vẫn tải image Nginx nhưng không tạo container Nginx cho đến khi bạn nhấn **Cài đặt** ở trang **Nginx**; thao tác này ghi `NGINX_SCALE=1` vào `.env` để các lần `docker compose up -d` sau giữ Nginx. Nếu bạn đã chạy Nginx trước thay đổi này, hãy thêm `NGINX_SCALE=1` vào `.env` (hoặc mở Server Manager một lần) trước khi chạy `docker compose up -d`, nếu không Compose sẽ xóa container hiện có.

Pre-built images trên Docker Hub (`${DEVCOVE_IMAGE_REPO:-long301001/devcove}`):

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

## Yêu cầu

- Docker Desktop hoặc Docker Engine.
- Docker Compose v2 (lệnh `docker compose`).
- `jq` nếu dùng script tự động thêm domain vào file `hosts`.
- Quyền quản trị để chỉnh file `hosts`.

Kiểm tra môi trường:

```bash
docker --version
docker compose version
```

## Cài đặt nhanh (không cần `git clone`)

Devcove đóng gói sẵn toàn bộ Docker stack và tự động kéo pre-built image từ `long301001/devcove`. Bạn chỉ cần cài sẵn Docker (Docker Desktop, OrbStack, Colima hoặc Docker Engine) và chọn một trong các cách sau:

### Cách 1: Homebrew (macOS / Linux)

```bash
brew tap hailong289/tap
brew install devcove          # Cài CLI `devcove`
brew install --cask devcove   # Cài Desktop App (macOS)
```

### Cách 2: Cài nhanh CLI bằng 1 lệnh (macOS / Linux / WSL / Windows)

macOS / Linux / WSL:

```bash
curl -fsSL https://raw.githubusercontent.com/hailong289/multi-php-docker/master/scripts/install.sh | sh
```

Windows (PowerShell):

```powershell
irm https://raw.githubusercontent.com/hailong289/multi-php-docker/master/scripts/install.ps1 | iex
```

Sau khi cài CLI, khởi tạo thư mục chứa các project PHP và bật Devcove:

```bash
devcove init ~/code    # Giải nén stack vào ~/.devcove/stack và gắn SOURCE_DIR
devcove up             # Kéo pre-built image và khởi động Server Manager
devcove open           # Mở http://127.0.0.1:8080/server-manage/
```

Các lệnh CLI thường dùng: `devcove status`, `devcove stop`, `devcove restart`, `devcove update`, `devcove logs [service] -f`, `devcove shell php-8.5`, `devcove config set source <dir>`, `devcove doctor`.

### Cách 3: Tải trực tiếp Desktop App

Tải bộ cài mới nhất tại trang **GitHub Releases** (`.dmg` cho macOS Apple Silicon/Intel, `-setup.exe`/`.msi` cho Windows, `.AppImage`/`.deb` cho Linux), mở app, chọn thư mục chứa các project PHP rồi bấm **Khởi động**. Xem thêm [`desktop/README.md`](desktop/README.md).

---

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
DEVCOVE_IMAGE_REPO=multi-php-local DEVCOVE_PULL_POLICY=build docker compose -f docker-compose.yml -f docker-compose.dev.yml up -d --build
```

Lệnh này khởi động Server Manager và PHP Controller. `env-init` chạy trước rồi thoát sau khi đảm bảo có `env.json`. Nginx, PHP (kể cả 8.5), MySQL, PostgreSQL, Redis, RabbitMQ, Kafka, Mailpit, MinIO và Supervisor mặc định tắt — bật chúng từ Server Manager.

`HOST_PROJECT_PATH` được `php-controller` tự suy ra từ bind mount `/project`. `.env` cũ vẫn được hỗ trợ làm override tương thích ngược, nhưng không bắt buộc.

Các lần sau:

```bash
docker compose up -d
docker compose ps
```

### 4. Mở Server Manager

Giao diện Manager nằm trong image local `multi-php-local:manager`. `docker compose build manager` build frontend bên trong image — không cần `npm run build` riêng trên máy. File Vite đã build trong `server/manager/public/` được Git bỏ qua.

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

Trình duyệt mở `multi-php-hosts:write` rồi ghi hosts (UAC trên Windows / hộp thoại admin trên macOS). Cho phép mở ứng dụng nếu trình duyệt hỏi.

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

## Quản lý server bằng giao diện web

Server Manager cho phép:

- Xem các virtual server hiện có trong `env.json`.
- Thêm, sửa và xóa server.
- Mở **Terminal** trên trang Home để vào shell trong container PHP của máy chủ đó (container phải đang chạy; Manager cần Docker socket read-write).
- Chọn PHP 7.4, 8.0, 8.1, 8.2, 8.3, 8.4 hoặc 8.5.
- Kiểm tra trùng application name và domain.
- Giới hạn document root trong thư mục source của PHP version đã chọn.
- Hiển thị profile cần bật và lệnh áp dụng cấu hình.
- Gửi yêu cầu tạo lại virtual host và reload Nginx bằng nút **Tải lại cấu hình Nginx**.
- Hỗ trợ giao diện Tiếng Việt và English; lần truy cập đầu tiên tự nhận ngôn ngữ trình duyệt, sau đó ghi nhớ lựa chọn trong session.
- Hỗ trợ giao diện **Hệ thống**, **Sáng** và **Tối**; lựa chọn được lưu trong trình duyệt và chế độ Hệ thống tự đi theo cài đặt của hệ điều hành.
- Quản lý trực tiếp trạng thái các PHP container bằng các nút **Tạo**, **Khởi động**, **Dừng** và **Khởi động lại**.
- Khởi động và dừng **MySQL**, **PostgreSQL**, **Redis**, **RabbitMQ**, **Kafka**, **Mailpit**, **MinIO** và **Supervisor** từ UI.
- Mở **Chi tiết** từng phiên bản PHP để xem extension đã tải, bật/tắt dòng `extension=` trong `php.ini` đã mount, cài một số extension curated vào container đang chạy, và sửa nội dung `php.ini` (sau khi lưu có thể chọn Restart PHP-FPM).
- Đổi port host của Nginx (HTTP/HTTPS) ở trang **Nginx**. Port được lưu thành `NGINX_HTTP_PORT` / `NGINX_HTTPS_PORT` trong `.env` và Nginx được tạo lại để áp dụng. Link site trong UI tự kèm port khi khác 80/443.
- Đổi port host của MySQL, PostgreSQL, Redis, RabbitMQ, Kafka, Mailpit và MinIO ở **Services** → **Chi tiết**. Port được lưu thành các biến `<SERVICE>_HOST_PORT` trong `.env` (xem `.env.example`) và container được tạo lại; dữ liệu trong volume được giữ nguyên. Các container trong `app-network` vẫn dùng port gốc (`mysql_container:3306`, …). Port đang được service khác trong Manager dùng sẽ bị từ chối.
- Quản lý Nginx tại menu riêng: **Khởi động**, **Dừng**, **Khởi động lại**, **Tải lại cấu hình**, và xem tối đa 200 dòng log reload, error, access gần nhất.
- Bật **HTTPS** từng site (opt-in). Để trống file chứng chỉ để tự sinh self-signed, hoặc upload cặp `.crt`/`.pem` và `.key`. HTTP (cổng 80) và HTTPS (cổng 443) cùng phục vụ; trình duyệt sẽ cảnh báo cert tự ký. Sau khi đổi SSL, nhấn **Tải lại cấu hình Nginx**. Cert nằm trong `nginx/ssl/<app-name>/` và không commit lên Git. Sau khi cập nhật code này, tạo lại Nginx một lần (`docker compose up -d nginx`) để mount `./nginx/ssl`.

Card **Các phiên bản PHP** hiển thị trạng thái `Đang chạy`, `Đã dừng`, `Chưa được tạo` hoặc `Đang xử lý`. `docker compose up -d` không tạo container PHP nào. Bấm **Tạo** trong UI (tương đương `docker compose --profile … create …`), rồi dùng **Khởi động**. Vẫn có thể tạo thủ công:

```bash
docker compose --profile php-8.1 create php-8.1
```

**Thêm phiên bản** mở catalog Hub. Cài một tag từ catalog (ví dụ alpine) sẽ sinh file Compose/Dockerfile và **build** image local; trên Windows, DNS của Docker Desktop có thể làm gián đoạn build — xem **Xử lý lỗi → Windows: Cài / Tạo phiên bản PHP**.
Sau đó làm mới Server Manager để dùng các nút điều khiển. Controller chấp nhận PHP 8.5–7.4 (service `php-8.x` trong compose) và các thao tác Create, Start, Stop, Restart; nó không xóa container. Controller tự suy ra đường dẫn repository trên Docker host từ mount `/project`; `HOST_PROJECT_PATH` trong `.env` chỉ là override tương thích ngược.

### Extension PHP từ Manager

Trang **Chi tiết** của từng phiên bản PHP có thể bật/tắt dòng `extension=` trong `configs/php*/php.ini` đã mount và cài một tập extension curated vào container *đang chạy* qua `php-controller`. Extension cài lúc runtime **không** tồn tại sau khi recreate container; muốn bền vững hãy bake vào Dockerfile/image tùy chỉnh.

Service `php-controller` không public cổng và mount `/var/run/docker.sock` để chạy thao tác Compose trong allowlist. Server Manager cũng có thể mount Docker socket **read-only** để lấy trạng thái container trực tiếp. Docker socket tương đương quyền root trên Docker host, vì vậy chỉ chạy stack từ source tin cậy. Manager chỉ lắng nghe `127.0.0.1:8080`.

Trang **Quản lý Docker CLI** có thể chuyển endpoint sang **TCP+TLS** hoặc **SSH** (cấu hình lưu trong `runtime/docker-connection.json`, env cho controller trong `php-controller-runtime/docker.env`). Cert/key hoặc identity file nên đặt dưới `.docker-remote/` (đã mount vào controller). Khi dùng remote, **bind mount Compose chạy trên daemon remote** — `remote_project_path` phải tồn tại trên máy remote (cùng layout repo); path chỉ có trên máy local sẽ thất bại. Sau khi Lưu, Manager cố gắng restart `php-controller` để nạp `DOCKER_*`.

Thao tác PHP/Nginx vẫn đi qua allowlist của `php-controller` qua thư mục runtime dùng chung. Khi nhấn **Tải lại cấu hình Nginx**, UI ghi tín hiệu trong `runtime/`; watcher trong Nginx sinh lại template, chạy `nginx -t` và chỉ reload khi hợp lệ. Nếu kiểm tra thất bại, cấu hình trước đó được khôi phục.

UI chỉ publish trên `127.0.0.1:8080` (có CSRF, không bắt login).

Sau khi thêm, sửa hoặc xóa server, nhấn **Tải lại cấu hình Nginx**. Hãy **Tạo** rồi **Khởi động** Nginx và phiên bản PHP của site trong UI trước (hoặc chạy lệnh profile mà UI hiển thị). Kết quả gần nhất hiện ngay dưới nút sau khi tải lại trang. Chi tiết lỗi nằm trong `runtime/nginx.reload.log`; `runtime/` là dữ liệu tạm và đã được Git bỏ qua.

Nếu không cần UI, có thể dừng riêng service này:

```bash
docker compose stop manager
```

Khi Nginx khởi động, `scripts/nginx/auto-add-template.sh` đọc `env.json`, tạo virtual host từ `nginx/examples/server_example.txt` rồi nạp cấu hình.

## CLI tùy chọn

Nên dùng Server Manager cho công việc hàng ngày. Các lệnh dưới đây là tương đương nếu không dùng UI.

### Định dạng `env.json`

Mỗi project tương ứng với một mục `SERVER_NAME<N>`:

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

| Trường | Ý nghĩa |
| --- | --- |
| `APP_NAME` | Tên project và tên file cấu hình Nginx được sinh ra |
| `DOMAIN_NAME` | Domain dùng trên máy local |
| `SERVER_PATH` | Document root tuyệt đối **bên trong container** |
| `CONTAINER_PHP_VERSION` | `php8.5_container` … `php8.0_container` hoặc `php7.4_container` |
| `ENABLED` | `false` thì Nginx bỏ qua site |
| `SSL_ENABLED` | `true` thì Nginx listen 443 nếu có `nginx/ssl/<APP_NAME>/{cert,key}.pem` |
| `SSL_MODE` | `generated` (tự ký) hoặc `uploaded`; chỉ ghi khi SSL bật |

### CLI hosts

Stack không cần mount file hosts để khởi động. Manager đọc `runtime/hosts.status.json` do helper trên host ghi. Khi helper chưa chạy, domain hiển thị **Chưa rõ** và UI vẫn cho thêm thủ công. Script chỉ sửa block `# multi-php-docker-serve:managed:*`.

Gỡ protocol Windows: `powershell -ExecutionPolicy Bypass -File .\scripts\hosts\ensure_hosts_env.ps1 -UnregisterProtocol`

Gỡ protocol macOS: `./scripts/hosts/ensure_hosts_env.sh --unregister-protocol`

One-shot (không cần Manager):

```bash
./scripts/hosts/add_hostname.sh
```

Windows:

```powershell
powershell -ExecutionPolicy Bypass -File .\scripts\hosts\add_hostname.ps1
```

Script đọc `DOMAIN_NAME` trong `env.json` (và `runtime/hosts.extra.json` nếu có) rồi ánh xạ tới `127.0.0.1`. Nếu không dùng script, thêm thủ công vào:

- macOS/Linux: `/etc/hosts`
- Windows: `C:\Windows\System32\drivers\etc\hosts`

```text
127.0.0.1 my-php8-app.test
127.0.0.1 my-php7-app.test
```

### Profile PHP, MySQL, PostgreSQL, Redis, RabbitMQ, Kafka, Mailpit, MinIO và Supervisor

Nginx khởi động cùng `docker compose up -d`. Mọi phiên bản PHP có Compose profile cùng tên (`php-8.5`, `php-8.4`, `php-8.3`, `php-8.2`, `php-8.1`, `php-8.0`, `php-7.4`):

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

Tắt một phiên bản tùy chọn:

```bash
docker compose stop php-8.3
docker compose rm -f php-8.3
```

Khi project dùng PHP tùy chọn, hãy khởi động phiên bản đó (từ UI hoặc profile tương ứng) trước khi Apply Nginx. Nếu không, Nginx không kết nối được upstream PHP.

MySQL, PostgreSQL, Redis, RabbitMQ, Kafka, Mailpit và MinIO:

```bash
docker compose --profile mysql up -d mysql
docker compose --profile postgres up -d postgres
docker compose --profile redis up -d redis
docker compose --profile rabbitmq up -d rabbitmq
docker compose --profile kafka up -d kafka
docker compose --profile mailpit up -d mailpit
docker compose --profile minio up -d minio
```

Supervisor (không chạy cùng PHP). Từ Server Manager: **Các phiên bản PHP** → **Supervisor**, hoặc:

```bash
docker compose --profile supervisor-8.5 up -d supervisor-8.5
docker compose --profile supervisor-8.4 up -d supervisor-8.4
docker compose --profile supervisor-8.3 up -d supervisor-8.3
docker compose --profile supervisor-8.2 up -d supervisor-8.2
docker compose --profile supervisor-8.1 up -d supervisor-8.1
docker compose --profile supervisor-8.0 up -d supervisor-8.0
docker compose --profile supervisor-7.4 up -d supervisor-7.4
```

Trong UI có thể Tạo / Khởi động / Dừng / Khởi động lại và theo dõi log trong `logs/supervisor*` (làm mới thủ công hoặc bật Follow).

## Lệnh thường dùng

### Xem log

```bash
docker compose logs -f
docker compose logs -f nginx
docker compose logs -f php-8.5
docker compose logs -f mysql
docker compose logs -f postgres
```

### Dừng, khởi động lại và xóa container

```bash
# Dừng nhưng không xóa container
docker compose stop

# Khởi động các container đã dừng
docker compose start

# Dừng và xóa container/network; named volume vẫn được giữ
docker compose down

# Khởi động lại một dịch vụ
docker compose restart nginx
```

### Build lại image local

```bash
docker compose build
docker compose up -d
```

### Tự sửa image

Image môi trường phát triển đã là `multi-php-local:*` và đã có `build`. Muốn đổi extension, package hoặc cấu hình thì sửa Dockerfile tương ứng rồi build lại service đó.

Ví dụ tự build PHP 8.5:

```yaml
services:
  php-8.5:
    image: my-project/php:8.5-local
    build:
      context: .
      dockerfile: ./docker_files/php8.5.Dockerfile
    # Giữ nguyên volumes, working_dir và networks hiện có

  supervisor-8.5:
    image: my-project/php:8.5-local
    # Không thêm build; Supervisor dùng lại image của php-8.5
```

Build image riêng trước rồi khởi động container:

```bash
docker compose build php-8.5
docker compose --profile supervisor-8.5 up -d supervisor-8.5

# Build và chạy một service khác
docker compose build <service-name>
docker compose up -d <service-name>
```

Tên service hợp lệ: `env-init`, `nginx`, `php-8.5`, `php-8.4`, `php-8.3`, `php-8.2`, `php-8.1`, `php-8.0`, `php-7.4`, `supervisor-8.5`, `supervisor-8.4`, `supervisor-8.3`, `supervisor-8.2`, `supervisor-8.1`, `supervisor-8.0`, `supervisor-7.4`, `manager`, `php-controller`, `mysql`, `postgres`, `redis`, `rabbitmq`, `kafka`, `mailpit`, `minio`.

## Chạy background worker với Supervisor

Hai service `php-8.5` và `supervisor-8.5` cùng dùng image local `multi-php-local:php-8.5`. Hai service cũng mount chung source tại `server/source` (`/var/www/source` trong container) và cùng `php.ini`. Supervisor chạy worker trong container riêng; nó không điều khiển process bên trong container PHP-FPM.

### Tạo cấu hình worker

Sao chép file mẫu:

```bash
cp configs/supervisor.d/worker.conf.example configs/supervisor.d/php8.5/worker.conf
```

Sửa `directory` và `command` trong `worker.conf` cho đúng project. Ví dụ Laravel:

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

Có thể tạo nhiều file `.conf` trong `configs/supervisor.d/php8.5/` để chạy worker cho nhiều project. Các file có đuôi `.example` không được nạp tự động.

### Khởi động và quản lý worker

```bash
# Khởi động PHP-FPM và Supervisor từ image local
docker compose --profile supervisor-8.5 up -d supervisor-8.5

# Xem trạng thái worker
docker compose exec supervisor-8.5 supervisorctl status

# Nạp lại cấu hình sau khi thêm hoặc sửa file .conf
docker compose exec supervisor-8.5 supervisorctl reread
docker compose exec supervisor-8.5 supervisorctl update

# Khởi động lại tất cả worker
docker compose exec supervisor-8.5 supervisorctl restart all

# Xem log container và log worker
docker compose logs -f supervisor-8.5
ls logs/supervisor-8.5
```

Supervisor dùng hostname `mysql_container`, `postgres_container`, `redis_container`, `rabbitmq_container`, `kafka_container`, `mailpit_container` và `minio_container` để kết nối các dịch vụ trong `app-network`. `depends_on` với `required: false` chỉ sắp thứ tự khởi động khi các profile MySQL/PostgreSQL/Redis/RabbitMQ/Kafka/Mailpit/MinIO đang bật; không đảm bảo dịch vụ đã sẵn sàng nhận kết nối — worker nên có cơ chế retry.

### Dùng Supervisor với phiên bản PHP khác

Mỗi container Supervisor chỉ có một PHP runtime. PHP (+ Supervisor) nằm trong `compose/php-X.Y.yml`. MySQL, PostgreSQL, Redis, RabbitMQ, Kafka, Mailpit và MinIO dùng chung, khai báo ở `compose/mysql.yml`, `compose/postgres.yml`, `compose/redis.yml`, `compose/rabbitmq.yml`, `compose/kafka.yml`, `compose/mailpit.yml` và `compose/minio.yml`. Root `docker-compose.yml` `include` các file đó.

| PHP-FPM service | Supervisor service | File | Image dùng chung |
| --- | --- | --- | --- |
| `php-8.5` | `supervisor-8.5` | `compose/php-8.5.yml` | `multi-php-local:php-8.5` |
| `php-8.4` | `supervisor-8.4` | `compose/php-8.4.yml` | `multi-php-local:php-8.4` |
| `php-8.3` | `supervisor-8.3` | `compose/php-8.3.yml` | `multi-php-local:php-8.3` |
| `php-8.2` | `supervisor-8.2` | `compose/php-8.2.yml` | `multi-php-local:php-8.2` |
| `php-8.1` | `supervisor-8.1` | `compose/php-8.1.yml` | `multi-php-local:php-8.1` |
| `php-8.0` | `supervisor-8.0` | `compose/php-8.0.yml` | `multi-php-local:php-8.0` |
| `php-7.4` | `supervisor-7.4` | `compose/php-7.4.yml` | Image PHP 7.4 (cần có package Supervisor) |

Không khai báo `build` trong service Supervisor. Với image tùy chỉnh, chỉ service PHP-FPM tương ứng khai báo `build`; service Supervisor dùng lại cùng tên image.

Worker theo phiên bản: đặt file `.conf` trong `configs/supervisor.d/php8.5` (PHP mặc định), hoặc `php8.4`, `php8.3`, `php8.2`, `php8.1`, `php8.0`, `php7.4`.

#### Supervisor cho phiên bản PHP tùy chọn (8.4 / 8.3 / 8.2 / 8.1 / 8.0)

```bash
# Ví dụ PHP 8.3 — đổi 8.3 thành 8.4 / 8.2 / 8.1 / 8.0 khi cần
cp configs/supervisor.d/worker.conf.example \
   configs/supervisor.d/php8.3/worker.conf
# Sửa directory/command trong worker.conf

docker compose --profile php-8.3 --profile supervisor-8.3 up -d php-8.3 supervisor-8.3
docker compose exec supervisor-8.3 supervisorctl status
```

Tương tự với profile `php-8.4` / `supervisor-8.4`, `php-8.2` / `supervisor-8.2`, `php-8.1` / `supervisor-8.1`, `php-8.0` / `supervisor-8.0`.

#### Supervisor cho PHP 7.4

Image PHP 7.4 được cung cấp sẵn hiện chưa có Supervisor. Để chạy `supervisor-7.4`, hãy tạo image tùy chỉnh: thêm `supervisor` vào danh sách package trong `docker_files/php7.Dockerfile`, đổi image của `php-7.4` (và `supervisor-7.4` trong `compose/php-7.4.yml`) sang tên riêng và thêm `build` như hướng dẫn ở mục **Tự build image riêng**.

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

Trong mỗi `worker.conf`, cập nhật `directory` theo đúng source của phiên bản PHP. Tách thư mục cấu hình và thư mục log theo phiên bản giúp tránh nạp nhầm worker. Muốn thêm Supervisor cho phiên bản PHP mới hơn 8.5, xem mục **Thêm một phiên bản PHP khác** và sao chép pattern từ `compose/php-8.5.yml`.

### Chạy lệnh trong container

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

## Kết nối dịch vụ từ ứng dụng

Ứng dụng chạy trong container phải dùng tên container Docker làm hostname, không dùng `localhost`:

```dotenv
DB_HOST=mysql_container
DB_PORT=3306
DB_USERNAME=root
DB_PASSWORD=1

# PostgreSQL (dùng khối này thay MySQL khi app dùng Postgres)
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

# Kafka (KRaft). Trong PHP container dùng kafka_container:29092; trên host dùng localhost:9092.
KAFKA_BROKERS=kafka_container:29092

# Mailpit (SMTP). Trong PHP container dùng mailpit_container:1025; Web UI http://localhost:8025
MAIL_MAILER=smtp
MAIL_HOST=mailpit_container
MAIL_PORT=1025

# MinIO (S3). Trong PHP container dùng http://minio_container:9000; Console http://localhost:9001
AWS_ACCESS_KEY_ID=minioadmin
AWS_SECRET_ACCESS_KEY=minioadmin
AWS_DEFAULT_REGION=us-east-1
AWS_BUCKET=local
AWS_ENDPOINT=http://minio_container:9000
AWS_USE_PATH_STYLE_ENDPOINT=true
```

RabbitMQ Management UI: [http://localhost:15672](http://localhost:15672).

Ứng dụng chạy trực tiếp trên máy host dùng `127.0.0.1` và cổng host trong bảng dịch vụ.

## Thêm hoặc thay đổi project

1. Đặt source vào `server/source/<project-name>`.
2. Trong Server Manager, thêm hoặc sửa server, ghi hosts nếu domain mới, rồi **Tải lại cấu hình Nginx**.

Cách CLI (không dùng UI):

1. Thêm hoặc sửa project trong `env.json`.
2. Chạy lại `./scripts/hosts/add_hostname.sh` nếu có domain mới.
3. Tạo lại Nginx để sinh lại virtual host:

```bash
docker compose up -d --force-recreate nginx
docker compose exec nginx nginx -t
```

## Thêm một phiên bản PHP khác

PHP 7.4 và 8.0–8.5 đã có sẵn. Mục này dành cho phiên bản mới hơn (ví dụ 8.6) hoặc image tùy chỉnh. Kiểm tra tính tương thích extension/package với phiên bản PHP đó. Có thể sao chép từ `compose/php-8.5.yml` và `docker_files/php8.5.Dockerfile` làm mẫu.

### 1. Tạo Dockerfile

```bash
cp docker_files/php8.5.Dockerfile docker_files/php8.6.Dockerfile
```

Đổi base image trong Dockerfile (ví dụ `FROM php:8.6-fpm-alpine`). Giữ hoặc điều chỉnh package/extension; các bản 8.x hiện có thường gồm `pdo_mysql`, `mysqli`, `gd`, `zip`, `sockets`, `pcntl` và Redis. Cài `pdo_pgsql` / `pgsql` từ Server Manager khi project dùng PostgreSQL.

### 2. Tạo cấu hình PHP và Supervisor

```bash
mkdir -p configs/php8.6 configs/supervisor.d/php8.6 logs/supervisor-8.6
cp configs/php8.5/php.ini configs/php8.6/php.ini
cp configs/supervisor.d/worker.conf.example configs/supervisor.d/php8.6/worker.conf
```

### 3. Thêm Compose fragment và include

Tạo `compose/php-8.6.yml` (PHP-FPM + Supervisor, profile `php-8.6` / `supervisor-8.6`) theo mẫu `compose/php-8.5.yml`, rồi thêm `include` trong `docker-compose.yml` với `project_directory: .`. Không cần public cổng `9000` ra host — Nginx nối PHP-FPM qua `app-network`.

Để dùng image Hub tùy chỉnh thay vì build local: đặt `image: <registry>/<name>:php-8.6` và bỏ khối `build`. Để build local: khai báo `build` trên service PHP (Supervisor dùng cùng tên image).

### 4. Khai báo project và Controller

Trong `env.json`, `CONTAINER_PHP_VERSION` phải trùng `container_name`. Nếu dùng Server Manager / `php-controller`, bổ sung service mới vào allowlist trong script controller (cùng pattern các `php-8.x` hiện có).

### 5. Pull/build và kiểm tra

```bash
./scripts/hosts/add_hostname.sh
docker compose --profile php-8.6 pull php-8.6   # hoặc: docker compose build php-8.6
docker compose --profile php-8.6 up -d php-8.6
docker compose up -d --force-recreate nginx

docker compose exec php-8.6 php -v
docker compose exec nginx nginx -t
```

Sau đó mở domain tương ứng. Nếu build extension thất bại, kiểm tra hỗ trợ trên phiên bản PHP mới và package hệ thống trong Dockerfile.

## Sao lưu và khôi phục MySQL

Named volume MySQL có tên `mysql-data`. PostgreSQL dùng named volume `postgres-data` theo cùng cách (`compose stop postgres` / `postgres-data.tar.gz`).

### Sao lưu

Dừng MySQL để dữ liệu nhất quán khi sao lưu trực tiếp volume:

```bash
docker compose stop mysql

docker run --rm \
  -v mysql-data:/data:ro \
  -v "$(pwd):/backup" \
  alpine \
  tar czf /backup/mysql-data.tar.gz -C /data .

docker compose start mysql
```

File sao lưu được tạo tại `./mysql-data.tar.gz`.

### Khôi phục

> Khôi phục sẽ ghi dữ liệu từ bản sao lưu vào volume hiện tại. Hãy sao lưu volume hiện tại trước khi thực hiện.

```bash
docker compose stop mysql

docker run --rm \
  -v mysql-data:/data \
  -v "$(pwd):/backup:ro" \
  alpine \
  tar xzf /backup/mysql-data.tar.gz -C /data

docker compose start mysql
```

## Xử lý lỗi thường gặp

### Domain không truy cập được

- Kiểm tra domain đã có trong file `hosts` và trỏ tới `127.0.0.1`.
- Chạy `docker compose ps` để kiểm tra Nginx và PHP.
- Kiểm tra các trường trong `env.json` rồi tạo lại container Nginx.

### Lỗi 404 hoặc `File not found`

- `SERVER_PATH` phải là đường dẫn bên trong container.
- Kiểm tra document root có đúng thư mục chứa `index.php` hay không.
- Kiểm tra source nằm đúng thư mục PHP 7.4 hoặc 8.0–8.5.

### Cổng đã được sử dụng

Tắt ứng dụng đang chiếm cổng hoặc đổi cổng host trong `compose/mysql.yml` hoặc `compose/postgres.yml`. Ví dụ, đổi `"3306:3306"` thành `"3307:3306"` để MySQL dùng cổng `3307` trên host, hoặc `"5432:5432"` thành `"5433:5432"` cho PostgreSQL.

### Không kết nối được MySQL, PostgreSQL, Redis, RabbitMQ, Kafka, Mailpit hoặc MinIO từ PHP

Trong container, dùng hostname `mysql_container`, `postgres_container`, `redis_container`, `rabbitmq_container`, `kafka_container`, `mailpit_container`, `minio_container`, không dùng `localhost`. Kiểm tra trạng thái bằng `docker compose ps`. Nếu container chưa chạy, bật profile rồi khởi động, ví dụ `docker compose --profile mysql up -d mysql`, `docker compose --profile postgres up -d postgres` hoặc `docker compose --profile kafka up -d kafka`. Với Kafka từ PHP dùng broker `kafka_container:29092`.

### Build image thất bại

- Xem lỗi đầy đủ bằng `docker compose build --no-cache <service-name>`.
- Kiểm tra kết nối mạng và Docker daemon.
- Kiểm tra đúng tên Dockerfile, đặc biệt RabbitMQ dùng `docker_files/rabbitMQ.Dockerfile`.

### Windows: Cài / Tạo phiên bản PHP từ Server Manager thất bại

Các bản PHP kèm sẵn (`php-7.4` … `php-8.5`) và các bản **Cài đặt** từ catalog Manager đều dùng image local `multi-php-local:…`. Lần đầu cần **build** trước khi tạo container. Build kéo base image từ Docker Hub (`php:…-fpm` / `…-fpm-alpine`).

Trên **Windows Docker Desktop**, bước này đôi khi fail dù máy vẫn lên mạng bình thường. Dòng lỗi thường gặp (trong `php-controller-runtime/status/`):

- `lookup auth.docker.io … network is unreachable`
- `failed to authorize: failed to fetch anonymous token`
- `failed to resolve source metadata for docker.io/library/php:…`

macOS ít gặp lỗi DNS kiểu này hơn.

**Cách xử lý:**

1. Kiểm tra Docker host kéo được Hub:

```powershell
docker pull hello-world
# Hoặc đúng tag base trong lỗi / Dockerfile, ví dụ:
docker pull php:8.5.7-fpm-alpine
```

2. Pull thành công thì mở lại Manager và bấm **Tạo** (hoặc **Cài đặt** lại). Lần build đầu có thể mất vài phút.

3. Xem log lần fail gần nhất:

```powershell
Get-Content .\php-controller-runtime\status\last-create-error.log -Tail 40
Get-Content .\php-controller-runtime\status\<service>.last-install-version.log -Tail 40
```

4. `php-controller` tự thử lại build/pull tối đa 4 lần khi gặp đúng lỗi DNS này. Cần restart container `php-controller` sau khi cập nhật script thì lần Tạo sau mới có retry.

5. Nếu vẫn `192.168.65.7:53 … network is unreachable`: đó là DNS nội bộ của Docker Desktop, không phải mạng máy. Tắt **Use kernel networking for UDP** (Docker Desktop → Settings → Resources → Network) rồi Apply & Restart. Hoặc khởi động lại Docker Desktop; trên Windows có thể `wsl --shutdown` rồi mở Docker lại. Đổi DNS `8.8.8.8` chỉ giúp khi lookup thật sự timeout, không giúp khi route tới `192.168.65.7` đã đứt.

6. Nếu không cần đúng patch/alpine/trixie: dùng bản Hub kèm sẵn trong repo — không phải build Dockerfile local.

Tùy chọn: chạy một lần `scripts\hosts\ensure_hosts_env.ps1` để `.env` có `HOST_PROJECT_PATH` dạng slash xuôi (`D:/…`). `php-controller` dùng path này khi rewrite bind mount lúc Tạo/Cài.

### Windows: `env.json` thành thư mục

Nếu Docker từng bind-mount khi chưa có `env.json` và tạo ra **thư mục** cùng tên, hãy xóa thư mục đó rồi để `env-init` tạo lại file (`docker compose up -d` hoặc copy từ `env.example.json`). Compose mount cả thư mục project (không mount riêng file) để tránh lỗi này.

### Lỗi `networks.app-network conflicts with imported resource`

**Nguyên nhân:** Root `docker-compose.yml` khai báo `networks.app-network` kèm cấu hình `ipam` (subnet cố định `10.213.53.0/24` cho DNS), trong khi các file fragment được include (`compose/*.yml`) lại khai báo `networks: app-network: driver: bridge` không có `ipam`. Docker Compose v2 phát hiện xung đột cấu hình giữa file root và các file con import.

**Cách xử lý:** Chỉ khai báo `networks: app-network:` duy nhất tại root `docker-compose.yml`. Trong các file `compose/*.yml`, dịch vụ chỉ cần chỉ định `networks: - app-network` mà không cần khai báo lại block `networks:` ở cuối file.

### Lỗi `no configured subnet or ip-range contain the IP address 10.213.53.53`

**Nguyên nhân:** Network `multi-php-docker-serve_app-network` đã được tạo trên Docker daemon từ trước khi project cấu hình subnet cố định `10.213.53.0/24` (Docker daemon lúc trước tự cấp dải mạng mặc định như `172.19.0.0/16`). Khi khởi động container `dns` với IP tĩnh `10.213.53.53`, Docker daemon không tự động cập nhật dải subnet của network đã tồn tại nên báo lỗi IP nằm ngoài subnet.

**Cách xử lý:** Xóa network cũ để Docker Compose tự động tạo lại network mới với subnet `10.213.53.0/24`:

```bash
docker network rm multi-php-docker-serve_app-network
```

Sau đó chạy lại lệnh khởi động:

```bash
docker compose up -d
```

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
│   ├── postgres.yml
│   ├── rabbitmq.yml
│   └── redis.yml
├── configs/                 # Cấu hình PHP và Supervisor
│   └── supervisor.d/        # Worker theo version (php8.5/, php8.4/, …)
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
│   └── macos/               # MultiPhpHosts.app (protocol helper, gitignored)
├── server/
│   ├── manager/             # Source Manager (UI nằm trong image manager)
│   └── source/              # Project cho mọi phiên bản PHP
├── docker-compose.yml       # Root: include + nginx/manager/php-controller/env-init
├── env.example.json         # Cấu hình project/domain mẫu được commit
└── env.json                 # Cấu hình local, được Git bỏ qua
```

## Đóng góp

### Gặp lỗi thì tạo Issue

Khi phát hiện lỗi hoặc hành vi sai, hãy tạo GitHub Issue thay vì chỉ nhắn riêng. Issue giúp theo dõi rõ ràng và người khác dễ tìm lại cùng vấn đề.

1. Vào [Issues](https://github.com/hailong289/multi-php-docker/issues).
2. Bấm **New issue**.
3. Đặt tiêu đề ngắn, mô tả đúng lỗi.
4. Trong nội dung Issue ghi rõ:
   - Các bước tái hiện
   - Kết quả mong đợi và kết quả thực tế
   - Hệ điều hành (Windows / macOS / Linux), phiên bản Docker (`docker --version`), Compose (`docker compose version`)
   - Log liên quan (`docker compose logs …`, lỗi trên Manager, hoặc file trong `runtime/` / `php-controller-runtime/status/`)
5. Gửi Issue. Không đưa mật khẩu, token hay đường dẫn dự án riêng tư vào báo cáo.

### Cách tạo nhánh để sửa lỗi hoặc thêm tính năng

Không commit trực tiếp lên `master`. Tạo nhánh từ `master` mới nhất, rồi mở pull request.

```bash
# Cập nhật master
git checkout master
git pull origin master

# Tạo và chuyển sang nhánh mới
git checkout -b fix/mo-ta-ngan
# Ví dụ:
#   git checkout -b fix/nginx-reload-timeout
#   git checkout -b feat/add-php-8.6
```

Gợi ý tiền tố tên nhánh:

| Tiền tố | Dùng khi |
| --- | --- |
| `fix/` | Sửa lỗi |
| `feat/` | Thêm tính năng |
| `docs/` | Chỉ sửa tài liệu |
| `chore/` | Build, CI hoặc tooling |

Sau đó commit, push và mở PR:

```bash
git add .
git commit -m "Mô tả lý do thay đổi"
git push -u origin HEAD
```

Trên GitHub, tạo **Pull request** vào `master` và gắn Issue liên quan (ví dụ `Fixes #123`).

## Tác giả

Dự án được duy trì bởi **Hải Long**.

Mọi trao đổi, hợp tác hoặc góp ý xin vui lòng liên hệ:

| | |
| --- | --- |
| Email | [longdh2.dev@gmail.com](mailto:longdh2.dev@gmail.com) |
| LinkedIn | [Hải Long](https://www.linkedin.com/in/h%E1%BA%A3i-long-729355219/) |
