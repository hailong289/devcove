[English](usage.md) | [Tiếng Việt](usage.vi.md)

# Sử dụng Devcove

## Quản lý server bằng giao diện web

Server Manager cho phép:

- Xem các virtual server hiện có trong `env.json`.
- Thêm, sửa và xóa server.
- Mở **Terminal** trên trang Home để vào shell trong container PHP của máy chủ đó (container phải đang chạy; Manager cần Docker socket read-write).
- Chọn PHP 7.4, 8.0, 8.1, 8.2, 8.3, 8.4, 8.5 hoặc 8.6.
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
- Theo dõi sửa cấu hình, thao tác container, cài extension PHP và tác vụ nền tại **Nhật ký thao tác** (`Theo dõi → Nhật ký thao tác`). Tối đa 500 mục gần nhất được lưu trong `runtime/activity-log.json` kèm bộ lọc theo loại/trạng thái/từ khóa, mã liên kết tác vụ, cơ chế lọc secret và liên kết trực tiếp tới action log hiện có của từng dịch vụ (đây là nhật ký vận hành, không phải audit log bảo mật chống chỉnh sửa).
- Xem lịch sử tự động lưu trước mỗi lần ghi và khôi phục phiên bản hợp lệ của `env.json`, `php.ini`, Compose YAML, template Nginx và vhost Apache tại **Lịch sử cấu hình** (`Theo dõi → Lịch sử cấu hình`), hỗ trợ xem diff trước/sau, cảnh báo khi file bị sửa ngoài Manager và che secret ở bản xem trước.
- Chạy chẩn đoán chuỗi nguyên nhân tại **Doctor** (`Theo dõi → Doctor`) cho kết nối Docker, cấu hình web server, xung đột cổng, kết nối dịch vụ phụ thuộc, PHP-FPM, mount source và DNS/hosts máy host, kèm thao tác sửa có xác nhận và xuất báo cáo JSON đã che thông tin nhạy cảm.
- Lưu extension PHP bền vững vào block quản lý trong Dockerfile của từng phiên bản PHP tại **Các phiên bản PHP → Chi tiết** (giữ nguyên tùy chỉnh riêng của người dùng, kiểm tra tương thích phiên bản/image, xem trước diff Dockerfile trước khi lưu và rebuild có chủ đích).
- Gom site, dịch vụ PHP, database và Supervisor worker thành **Workspace** (`Site → Workspace`) để bật/tắt theo thứ tự phụ thuộc mà không dừng nhầm dịch vụ dùng chung đang phục vụ workspace khác.
- Khởi tạo dự án Laravel, Symfony hoặc WordPress qua **Khởi tạo project** (`Site → Khởi tạo project`) với bản xem trước kế hoạch, tạo `.env` và Supervisor worker không ghi đè file có sẵn, cảnh báo cần mạng khi tải mã nguồn, và dọn dẹp có xác nhận tài nguyên vừa tạo.
- Bật **HTTPS** từng site (opt-in). Để trống file chứng chỉ để tự sinh self-signed, hoặc upload cặp `.crt`/`.pem` và `.key`. HTTP (cổng 80) và HTTPS (cổng 443) cùng phục vụ; trình duyệt sẽ cảnh báo cert tự ký. Sau khi đổi SSL, nhấn **Tải lại cấu hình Nginx**. Cert nằm trong `nginx/ssl/<app-name>/` và không commit lên Git. Sau khi cập nhật code này, tạo lại Nginx một lần (`docker compose up -d nginx`) để mount `./nginx/ssl`.

Card **Các phiên bản PHP** hiển thị trạng thái `Đang chạy`, `Đã dừng`, `Chưa được tạo` hoặc `Đang xử lý`. `docker compose up -d` không tạo container PHP nào. Bấm **Tạo** trong UI (tương đương `docker compose --profile … create …`), rồi dùng **Khởi động**. Vẫn có thể tạo thủ công:

```bash
docker compose --profile php-8.1 create php-8.1
```

**Thêm phiên bản** mở catalog Hub. Cài một tag từ catalog (ví dụ alpine) sẽ sinh file Compose/Dockerfile và **build** image local; trên Windows, DNS của Docker Desktop có thể làm gián đoạn build — xem **Xử lý lỗi → Windows: Cài / Tạo phiên bản PHP**.
Sau đó làm mới Server Manager để dùng các nút điều khiển. Controller chấp nhận PHP 8.6–7.4 (service `php-8.x` trong compose) và các thao tác Create, Start, Stop, Restart; nó không xóa container. Controller tự suy ra đường dẫn repository trên Docker host từ mount `/project`; `HOST_PROJECT_PATH` trong `.env` chỉ là override tương thích ngược.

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
| `CONTAINER_PHP_VERSION` | `php8.6_container` … `php8.0_container` hoặc `php7.4_container` |
| `ENABLED` | `false` thì Nginx bỏ qua site |
| `SSL_ENABLED` | `true` thì Nginx listen 443 nếu có `nginx/ssl/<APP_NAME>/{cert,key}.pem` |
| `SSL_MODE` | `generated` (tự ký) hoặc `uploaded`; chỉ ghi khi SSL bật |

### CLI hosts

Stack không cần mount file hosts để khởi động. Manager đọc `runtime/hosts.status.json` do helper trên host ghi. Khi helper chưa chạy, domain hiển thị **Chưa rõ** và UI vẫn cho thêm thủ công. Script chỉ sửa block `# devcove:managed:*`.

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

Nginx khởi động cùng `docker compose up -d`. Mọi phiên bản PHP có Compose profile cùng tên (`php-8.6`, `php-8.5`, `php-8.4`, `php-8.3`, `php-8.2`, `php-8.1`, `php-8.0`, `php-7.4`):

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

Image môi trường phát triển đã là `devcove-local:*` và đã có `build`. Muốn đổi extension, package hoặc cấu hình thì sửa Dockerfile tương ứng rồi build lại service đó.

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

Tên service hợp lệ: `env-init`, `nginx`, `php-8.6`, `php-8.5`, `php-8.4`, `php-8.3`, `php-8.2`, `php-8.1`, `php-8.0`, `php-7.4`, `supervisor-8.6`, `supervisor-8.5`, `supervisor-8.4`, `supervisor-8.3`, `supervisor-8.2`, `supervisor-8.1`, `supervisor-8.0`, `supervisor-7.4`, `manager`, `php-controller`, `mysql`, `postgres`, `redis`, `rabbitmq`, `kafka`, `mailpit`, `minio`.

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

## Dịch vụ và cổng mặc định

| Dịch vụ | Container | Cổng host | Thông tin mặc định |
| --- | --- | --- | --- |
| Nginx | `nginx_container` | `80`, `443` (đổi được) | Phục vụ domain trong `env.json` |
| PHP 8.6 | `php8.6_container` | Không public | PHP-FPM cổng `9000` trong Docker network (profile) |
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

Các tag pre-built image: xem [Pre-built image trên Docker Hub](development.vi.md#pre-built-image-trên-docker-hub).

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
