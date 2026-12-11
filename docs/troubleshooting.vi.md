[English](troubleshooting.md) | [Tiếng Việt](troubleshooting.vi.md)

# Xử lý lỗi

### Domain không mở được

Kiểm tra domain đã có trong file `hosts` chưa (Manager hiện trạng thái này ở từng site), rồi chạy `docker compose ps` xem Nginx và container PHP của site có đang chạy không.

### Lỗi 404 hoặc `File not found`

`SERVER_PATH` là đường dẫn trong container (`/var/www/source/...`), và thư mục đó phải có `index.php`.

### Cổng đã bị chiếm

Tắt chương trình đang dùng cổng đó, hoặc đổi cổng trong Manager: Nginx ở trang **Nginx**, các dịch vụ khác ở **Dịch vụ** → **Chi tiết**. Không dùng giao diện thì đặt biến trong `.env` (ví dụ `MYSQL_HOST_PORT=3307`) rồi tạo lại container.

### PHP không kết nối được MySQL, Redis hay dịch vụ khác

Trong container, `localhost` là chính container đó. Hãy dùng tên dịch vụ: `mysql_container`, `postgres_container`, `redis_container`, ... (Kafka: `kafka_container:29092`). Nếu dịch vụ chưa chạy, bật nó ở mục **Dịch vụ** trong Manager.

### Cài phiên bản PHP bị lỗi trên Windows

Lần cài đầu cần build image từ Docker Hub, và Docker Desktop trên Windows đôi khi mất DNS (`lookup auth.docker.io … network is unreachable`). Chạy `docker pull hello-world` để kiểm tra. Nếu lệnh đó cũng lỗi, khởi động lại Docker Desktop (hoặc `wsl --shutdown` rồi mở lại Docker) và bấm **Cài đặt** lần nữa.

### `no configured subnet or ip-range contain the IP address 10.213.53.53`

Network Docker cũ vẫn còn. Xoá nó rồi chạy lại:

```bash
docker network rm devcove_app-network
docker compose up -d
```
