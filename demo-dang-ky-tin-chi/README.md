# Demo: đăng ký tín chỉ, tranh chấp slot

Nhiều tiến trình PHP thật cùng giành slot trên MySQL thật, để thấy cách làm nào sai và cách nào đúng.

## Chạy

Cần PHP 8.1+ (có `pdo_mysql`) và Docker. Chạy trong thư mục này:

```
docker compose up -d --wait
php race.php 30
docker compose down
```

Một lần chạy mất khoảng 30 giây. Script tự tạo lại bảng, trả mã thoát 0 khi mọi kiểm tra đều đạt.

## Kết quả mẫu (30 tiến trình, 300 sinh viên, 40 slot)

| Hàm trong `DangKy.php` | Vào lớp | Cột đếm | Nhận xét |
|---|---|---|---|
| `ngayTho` | 300/40 | 13 | Đọc rồi ghi, không khoá |
| `chiTransaction` | 300/40 | 10 | Transaction không khoá dòng đã SELECT |
| `saiThuTu` | 10/40 | 10 | INSERT trước, UPDATE sau: 290 deadlock |
| `khoaBiQuan` | 40/40 | 40 | `SELECT ... FOR UPDATE` |
| `khoaLacQuan` | 40/40 | 40 | Cột `version`, khoảng 130 lượt hết số lần thử |
| `nguyenTu` | 40/40 | 40 | `UPDATE ... WHERE enrolled_count < capacity` |
| `hoanChinh` | 40/40 | 40 | Khoá sinh viên + UPDATE có điều kiện (nên dùng) |

Số của các cách sai thay đổi theo máy và mỗi lần chạy. Mỗi lượt có 3ms giả lập xử lý giữa lúc đọc và lúc ghi để dễ thấy lỗi. Thời gian chạy chỉ để tham khảo, không phải benchmark.

Script còn kiểm tra: một sinh viên mở 2 tab (vượt tín chỉ), bấm đúp, bấm huỷ 5 lần cùng lúc.

## Đọc code theo thứ tự

1. `schema.sql`: 3 bảng và các ràng buộc
2. `DangKy.php`: các cách làm, từ sai đến đúng
3. `race.php` + `worker.php`: tạo tranh chấp và kiểm tra kết quả
4. `laravel/DangKyService.php`: bản Laravel của `hoanChinh`
