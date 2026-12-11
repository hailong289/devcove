[English](troubleshooting.md) | [Tiếng Việt](troubleshooting.vi.md)

# Xử lý lỗi thường gặp

### Domain không truy cập được

- Kiểm tra domain đã có trong file `hosts` và trỏ tới `127.0.0.1`.
- Chạy `docker compose ps` để kiểm tra Nginx và PHP.
- Kiểm tra các trường trong `env.json` rồi tạo lại container Nginx.

### Lỗi 404 hoặc `File not found`

- `SERVER_PATH` phải là đường dẫn bên trong container.
- Kiểm tra document root có đúng thư mục chứa `index.php` hay không.
- Kiểm tra source nằm đúng thư mục PHP 7.4 hoặc 8.0–8.5.

### Cổng đã được sử dụng

Tắt tiến trình đang chiếm cổng, hoặc đổi cổng host: Nginx ở trang **Nginx**, các service khác ở **Services** → **Details**. Nếu không dùng UI, đặt biến tương ứng trong `.env` (ví dụ `MYSQL_HOST_PORT=3307`; xem [`.env.example`](../.env.example)) rồi recreate container.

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
