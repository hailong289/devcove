[English](supervisor.md) | [Tiếng Việt](supervisor.vi.md)

# Chạy background worker với Supervisor

Hai service `php-8.5` và `supervisor-8.5` cùng dùng image local `devcove-local:php-8.5`. Hai service cũng mount chung source tại `server/source` (`/var/www/source` trong container) và cùng `php.ini`. Supervisor chạy worker trong container riêng; nó không điều khiển process bên trong container PHP-FPM.

### Quản lý worker trong Server Manager

Mở Server Manager → **Supervisor** và chọn phiên bản PHP:

1. Bấm **Cài đặt**, rồi **Khởi động**, để tạo và chạy container Supervisor cho phiên bản đó.
2. Tạo file `.conf` cho worker (ví dụ bên dưới). Khi tạo, lưu hoặc xóa file `.conf`, Supervisor tự restart.
3. Khởi động, dừng, restart Supervisor và xem log worker ngay trên trang đó.

Không cần `docker compose` hay `supervisorctl`. Các lệnh bên dưới chỉ dùng khi chạy không có Server Manager.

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

### Khởi động worker không dùng Server Manager

```bash
# Khởi động PHP-FPM và Supervisor từ image local
docker compose --profile supervisor-8.5 up -d supervisor-8.5

# Xem log container và log worker
docker compose logs -f supervisor-8.5
ls logs/supervisor-8.5
```

Supervisor dùng hostname `mysql_container`, `postgres_container`, `redis_container`, `rabbitmq_container`, `kafka_container`, `mailpit_container` và `minio_container` để kết nối các dịch vụ trong `app-network`. `depends_on` với `required: false` chỉ sắp thứ tự khởi động khi các profile MySQL/PostgreSQL/Redis/RabbitMQ/Kafka/Mailpit/MinIO đang bật; không đảm bảo dịch vụ đã sẵn sàng nhận kết nối — worker nên có cơ chế retry.

### Dùng Supervisor với phiên bản PHP khác

Mỗi container Supervisor chỉ có một PHP runtime. PHP (+ Supervisor) nằm trong `compose/php-X.Y.yml`. MySQL, PostgreSQL, Redis, RabbitMQ, Kafka, Mailpit và MinIO dùng chung, khai báo ở `compose/mysql.yml`, `compose/postgres.yml`, `compose/redis.yml`, `compose/rabbitmq.yml`, `compose/kafka.yml`, `compose/mailpit.yml` và `compose/minio.yml`. Root `docker-compose.yml` `include` các file đó.

| PHP-FPM service | Supervisor service | File | Image dùng chung |
| --- | --- | --- | --- |
| `php-8.6` | `supervisor-8.6` | `compose/php-8.6.yml` | `devcove-local:php-8.6` |
| `php-8.5` | `supervisor-8.5` | `compose/php-8.5.yml` | `devcove-local:php-8.5` |
| `php-8.4` | `supervisor-8.4` | `compose/php-8.4.yml` | `devcove-local:php-8.4` |
| `php-8.3` | `supervisor-8.3` | `compose/php-8.3.yml` | `devcove-local:php-8.3` |
| `php-8.2` | `supervisor-8.2` | `compose/php-8.2.yml` | `devcove-local:php-8.2` |
| `php-8.1` | `supervisor-8.1` | `compose/php-8.1.yml` | `devcove-local:php-8.1` |
| `php-8.0` | `supervisor-8.0` | `compose/php-8.0.yml` | `devcove-local:php-8.0` |
| `php-7.4` | `supervisor-7.4` | `compose/php-7.4.yml` | Image PHP 7.4 (cần có package Supervisor) |

Không khai báo `build` trong service Supervisor. Với image tùy chỉnh, chỉ service PHP-FPM tương ứng khai báo `build`; service Supervisor dùng lại cùng tên image.

Worker theo phiên bản: đặt file `.conf` trong `configs/supervisor.d/php8.6`, `php8.5` (PHP mặc định), `php8.4`, `php8.3`, `php8.2`, `php8.1`, `php8.0`, hoặc `php7.4`.

#### Supervisor cho phiên bản PHP tùy chọn (8.4 / 8.3 / 8.2 / 8.1 / 8.0)

Trong Server Manager chỉ cần chọn phiên bản ở trang **Supervisor**. Nếu không dùng Manager:

```bash
# Ví dụ PHP 8.3 — đổi 8.3 thành 8.4 / 8.2 / 8.1 / 8.0 khi cần
cp configs/supervisor.d/worker.conf.example \
   configs/supervisor.d/php8.3/worker.conf
# Sửa directory/command trong worker.conf

docker compose --profile php-8.3 --profile supervisor-8.3 up -d php-8.3 supervisor-8.3
```

Tương tự với profile `php-8.4` / `supervisor-8.4`, `php-8.2` / `supervisor-8.2`, `php-8.1` / `supervisor-8.1`, `php-8.0` / `supervisor-8.0`.

#### Supervisor cho PHP 7.4

Image PHP 7.4 được cung cấp sẵn hiện chưa có Supervisor, nên nút **Cài đặt** trong Server Manager chưa dùng được cho PHP 7.4. Để chạy `supervisor-7.4`, hãy tạo image tùy chỉnh: thêm `supervisor` vào danh sách package trong `docker_files/php7.Dockerfile`, đổi image của `php-7.4` (và `supervisor-7.4` trong `compose/php-7.4.yml`) sang tên riêng và thêm `build` như hướng dẫn ở mục **Tự build image riêng**.

```dockerfile
RUN apk add --no-cache supervisor
```

```bash
cp configs/supervisor.d/worker.conf.example \
   configs/supervisor.d/php7.4/worker.conf

docker compose build php-7.4
docker compose --profile php-7.4 up -d php-7.4 supervisor-7.4
```

Trong mỗi `worker.conf`, cập nhật `directory` theo đúng source của phiên bản PHP. Tách thư mục cấu hình và thư mục log theo phiên bản giúp tránh nạp nhầm worker. Muốn thêm Supervisor cho phiên bản PHP mới hơn 8.6, xem mục **Thêm một phiên bản PHP khác** và sao chép pattern từ `compose/php-8.6.yml`.

### Chạy lệnh trong container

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
