[English](README.md) | [Tiếng Việt](README.vi.md)

# Devcove — Môi trường phát triển PHP local bằng Docker

**Mọi project PHP trên máy bạn, mỗi project một phiên bản PHP, một domain, một database riêng, cùng chạy song song trong Docker.**

[![GitHub release](https://img.shields.io/github/v/release/hailong289/devcove)](https://github.com/hailong289/devcove/releases)
[![License: MIT](https://img.shields.io/github/license/hailong289/devcove)](LICENSE)
[![Hướng dẫn sử dụng trên YouTube](https://img.shields.io/badge/YouTube-H%C6%B0%E1%BB%9Bng%20d%E1%BA%ABn%20s%E1%BB%AD%20d%E1%BB%A5ng-red?logo=youtube&logoColor=white)](https://www.youtube.com/watch?v=LDnBWYJIeQk)

Dân PHP hẳn đã quá quen cảnh này. Project cũ vẫn chạy PHP 7.4, project khác cần 8.3, còn project mới thì đòi 8.6. Chỗ này dùng MySQL, chỗ kia dùng PostgreSQL, chỗ nọ lại cần thêm Redis và một queue worker. Cài hết chừng ấy thứ lên một máy mà không để chúng giẫm chân nhau là việc ngốn hàng giờ, trong khi bạn chỉ muốn ngồi viết code.

Devcove đưa toàn bộ những thứ đó vào Docker và trao quyền điều khiển cho bạn. Chỉ cần trỏ tới thư mục chứa các project, mỗi project sẽ có phiên bản PHP riêng, domain local kiểu `my-app.test` kèm HTTPS, và chỉ bật những dịch vụ mà nó thật sự cần. Bạn điều khiển mọi thứ qua giao diện web, ứng dụng desktop hoặc một công cụ dòng lệnh. Devcove chạy trên macOS, Windows và Linux, và thứ duy nhất nó cần ở máy bạn là Docker.

## Hướng dẫn sử dụng (Video)

[![Hướng dẫn sử dụng Devcove trên YouTube](https://img.youtube.com/vi/LDnBWYJIeQk/hqdefault.jpg)](https://www.youtube.com/watch?v=LDnBWYJIeQk)

*Bấm vào ảnh trên để xem video hướng dẫn cách sử dụng chi tiết trên YouTube.*

## Devcove mang lại gì

- **Mọi phiên bản PHP cùng lúc.** PHP 7.4 và từ 8.0 đến 8.6 chạy song song, nên bạn có thể sửa app Laravel đời cũ buổi sáng và làm app mới toanh buổi chiều mà không phải cài lại gì.
- **Bảng điều khiển thay cho file cấu hình.** Server Manager là giao diện web giúp bạn thêm site (kèm Wizard khởi tạo Laravel/Symfony/WordPress), gom dịch vụ theo Workspace, lưu extension PHP bền vững vào Dockerfile, theo dõi và khôi phục thay đổi qua Lịch sử cấu hình & Nhật ký thao tác tập trung, chẩn đoán lỗi bằng Doctor, và cập nhật file `hosts` thay bạn.
- **Dịch vụ chỉ chạy khi bạn cần.** MySQL, PostgreSQL, Redis, RabbitMQ, Kafka, Mailpit để bắt email gửi đi, và MinIO làm kho lưu trữ kiểu S3 đều nằm yên cho tới khi bạn bật.
- **Domain thật, HTTPS thật.** Mỗi site có tên riêng, chạy bằng Nginx hoặc Apache, với chứng chỉ được trình duyệt tin cậy nhờ mkcert.
- **Việc chạy nền có người lo.** Queue worker và scheduler chạy dưới Supervisor, cài đặt và quản lý ngay trong Server Manager.
- **Nhanh trên mọi máy.** Image dựng sẵn cho cả `amd64` và `arm64` chạy native trên Intel, AMD lẫn Apple Silicon.

## Cài đặt

Devcove cần Docker (Docker Desktop, OrbStack, Colima hoặc Docker Engine) cùng Docker Compose v2. Bạn chọn cách cài nào tiện nhất.

**Bằng Homebrew** trên macOS hoặc Linux, bạn có thể cài công cụ dòng lệnh, ứng dụng desktop, hoặc cả hai:

```bash
brew tap hailong289/devcove
brew trust hailong289/devcove # Homebrew 6+
brew install devcove          # công cụ dòng lệnh
brew install --cask devcove   # ứng dụng desktop (macOS)
```

**Bằng script cài đặt**, công cụ dòng lệnh chỉ cách bạn đúng một dòng:

```bash
# macOS, Linux, WSL
curl -fsSL https://raw.githubusercontent.com/hailong289/devcove/master/scripts/install.sh | sh
```

```powershell
# Windows (PowerShell)
irm https://raw.githubusercontent.com/hailong289/devcove/master/scripts/install.ps1 | iex
```

**Bằng ứng dụng desktop**, tải bộ cài phù hợp tại [GitHub Releases](https://github.com/hailong289/devcove/releases): `.dmg` cho macOS chip Apple Silicon, `-setup.exe` hoặc `.msi` cho Windows, `.AppImage` hoặc `.deb` cho Linux. Mở app, chọn thư mục chứa project rồi bấm **Khởi động**. Phần còn lại có trong [hướng dẫn ứng dụng desktop](desktop/README.md).

## Site đầu tiên

Nếu bạn cài công cụ dòng lệnh, ba lệnh dưới đây sẽ đánh thức Devcove. Người dùng ứng dụng desktop có thể bỏ qua và chỉ cần bấm **Khởi động**.

```bash
devcove init ~/code    # dùng ~/code làm thư mục chứa project
devcove up             # tự khởi động Docker nếu đang tắt, tải image và chạy Server Manager
devcove open           # mở Server Manager trên trình duyệt
```

Server Manager mở ở địa chỉ `http://127.0.0.1:8080/server-manage/`. Đây là nơi bạn sẽ dành phần lớn thời gian, và đưa một project lên chạy chỉ mất ba bước:

1. **Thêm server.** Đặt tên, chọn domain (ví dụ `my-app.test`), phiên bản PHP và thư mục cần phục vụ. Với project Laravel, đó là thư mục `public`.
2. **Khởi động Nginx và PHP.** Ở trang **Nginx** và **Các phiên bản PHP**, bấm **Tạo** rồi **Khởi động**.
3. **Đăng ký domain.** Bấm **Thêm domain**, rồi **Ghi hosts (Admin)**. Hệ thống sẽ hỏi quyền quản trị một lần, sau đó `http://my-app.test` đã sẵn sàng trên trình duyệt.

Khi cài bằng `devcove init` hoặc ứng dụng desktop, helper ghi file `hosts` đã được thiết lập sẵn. Nếu bạn chạy Devcove từ source, mục [Mở Server Manager](docs/development.vi.md#4-mở-server-manager) hướng dẫn cách tự thiết lập.

Từ đó trở đi, các lệnh dưới đây đủ cho công việc hằng ngày:

- `devcove docker start` — tự khởi động Docker (Docker Desktop, OrbStack, Rancher Desktop hoặc Colima) và chờ sẵn sàng
- `devcove status` — xem trạng thái Docker, Server Manager và các container dịch vụ
- `devcove stop` — dừng các container đang chạy mà không xóa
- `devcove restart` — khởi động lại các container của Devcove
- `devcove down` — dừng và xóa container, network (giữ nguyên volume database)
- `devcove update` — đồng bộ file stack đóng gói sẵn và kéo image mới nhất
- `devcove logs [service] -f` — xem hoặc theo dõi log của dịch vụ (mặc định là `manager`)
- `devcove shell <service>` — mở shell tương tác bên trong container đang chạy (ví dụ `devcove shell php-8.5`)
- `devcove config get [key]` / `devcove config set source <dir>` — xem hoặc cập nhật cấu hình
- `devcove doctor` — kiểm tra Docker, Compose, cổng `8080` và cấu hình stack
- `devcove version` — in phiên bản CLI và mã hash của stack đóng gói

## Kết nối database

Code của bạn chạy bên trong Docker, nên nó gọi các dịch vụ bằng tên container chứ không phải `localhost`. Với một app Laravel thông thường, phần database trong `.env` trông như sau:

```dotenv
DB_HOST=mysql_container      # PostgreSQL: postgres_container
DB_USERNAME=root
DB_PASSWORD=1
REDIS_HOST=redis_container
```

Các công cụ trên máy bạn như TablePlus, DBeaver hay client dòng lệnh thì kết nối qua `127.0.0.1` với các cổng sau:

| Dịch vụ | Cổng | Đăng nhập |
| --- | --- | --- |
| Nginx / Apache | `80`, `443` | — |
| MySQL | `3306` | `root` / `1` |
| PostgreSQL | `5432` | `postgres` / `1` |
| Redis | `6379` | không mật khẩu |
| RabbitMQ | `5672`, giao diện web `15672` | `admin` / `admin` |
| Kafka | `9092` | — |
| Mailpit | SMTP `1025`, giao diện web `8025` | — |
| MinIO | API `9000`, console `9001` | `minioadmin` / `minioadmin` |
| Server Manager | `127.0.0.1:8080` | — |

Cấu hình RabbitMQ, Kafka, Mailpit và MinIO nằm ở [Kết nối dịch vụ từ ứng dụng](docs/usage.vi.md#kết-nối-dịch-vụ-từ-ứng-dụng), còn tên container và tag image nằm ở [Dịch vụ và cổng mặc định](docs/usage.vi.md#dịch-vụ-và-cổng-mặc-định).

## Xem Devcove hoạt động

| Cài đặt từ source | Tạo dịch vụ |
| --- | --- |
| [![Cài đặt từ source](https://img.youtube.com/vi/rUI_mtbsIIU/hqdefault.jpg)](https://youtu.be/rUI_mtbsIIU) | [![Tạo dịch vụ](https://img.youtube.com/vi/2fw1NnIO-uo/hqdefault.jpg)](https://youtu.be/2fw1NnIO-uo) |

## Khi có sự cố

Phần lớn sự cố đều đã có cách xử lý. Hãy bắt đầu từ lỗi giống với điều bạn đang gặp:

- [Không mở được domain](docs/troubleshooting.vi.md#domain-không-mở-được)
- [Trang báo 404 hoặc `File not found`](docs/troubleshooting.vi.md#lỗi-404-hoặc-file-not-found)
- [Cổng đã bị chương trình khác chiếm](docs/troubleshooting.vi.md#cổng-đã-bị-chiếm)
- [PHP không kết nối được MySQL, Redis hay dịch vụ khác](docs/troubleshooting.vi.md#php-không-kết-nối-được-mysql-redis-hay-dịch-vụ-khác)
- [Cài phiên bản PHP bị lỗi trên Windows](docs/troubleshooting.vi.md#cài-phiên-bản-php-bị-lỗi-trên-windows)
- [Docker báo `no configured subnet or ip-range contain the IP address`](docs/troubleshooting.vi.md#no-configured-subnet-or-ip-range-contain-the-ip-address-102135353)

Nếu lỗi của bạn không có trong danh sách, hãy [tạo issue](https://github.com/hailong289/devcove/issues).

## Tìm hiểu thêm

- [Sử dụng Devcove](docs/usage.vi.md): Server Manager chi tiết, PHP extension, `env.json`, Compose profile, lệnh thường dùng và sao lưu MySQL.
- [Chạy background worker với Supervisor](docs/supervisor.vi.md): chạy queue và scheduler.
- [Phát triển từ source](docs/development.vi.md): chạy Devcove từ source, thêm phiên bản PHP và build image đa kiến trúc.
- [Ứng dụng desktop](desktop/README.md)

## Đóng góp

Mọi báo lỗi, ý tưởng và pull request đều được chào đón. [CONTRIBUTING.vi.md](CONTRIBUTING.vi.md) hướng dẫn cách bắt đầu.

## Tác giả

Devcove do **Hải Long** xây dựng và duy trì. Mọi câu hỏi, góp ý hay lời mời hợp tác xin gửi về [longdh2.dev@gmail.com](mailto:longdh2.dev@gmail.com) hoặc qua [LinkedIn](https://www.linkedin.com/in/h%E1%BA%A3i-long-729355219/).

## Giấy phép

Devcove miễn phí và mã nguồn mở theo [giấy phép MIT](LICENSE).
