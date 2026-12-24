<?php

declare(strict_types=1);

// Một tiến trình = một PHP-FPM worker. Được race.php gọi, không cần chạy tay.
// Tham số: <cách> <thời điểm xuất phát> <độ trễ µs> <"sv:lop,sv:lop,...">
require __DIR__.'/db.php';
require __DIR__.'/DangKy.php';

[, $cach, $luc, $nghi, $viec] = $argv;
$dk = new DangKy(db(), (int) $nghi);   // kết nối DB xong mới chờ hiệu lệnh
$tre = microtime(true) > (float) $luc;
while (microtime(true) < (float) $luc) {
    usleep(200);
}

$kq = [];
foreach (explode(',', $viec) as $v) {
    [$sv, $lop] = array_map('intval', explode(':', $v));
    try {
        $r = $dk->$cach($sv, $lop);
    } catch (PDOException $e) {
        $r = match ($e->errorInfo[1] ?? 0) {
            1062 => 'da_dang_ky',
            1213 => 'deadlock',
            1205 => 'cho_khoa_qua_lau',
            default => 'loi: '.$e->getMessage(),
        };
    }
    $kq[$r] = ($kq[$r] ?? 0) + 1;
}
echo json_encode(['kq' => $kq, 'xong' => microtime(true), 'tre' => $tre], JSON_UNESCAPED_UNICODE);
