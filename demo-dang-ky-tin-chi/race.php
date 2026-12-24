<?php

declare(strict_types=1);

// Chạy: php race.php [số tiến trình = 30]
require __DIR__.'/db.php';

$soTienTrinh = max(2, (int) ($argv[1] ?? 30));
$loi = 0;
$db = db();
foreach (array_filter(array_map('trim', explode(';', file_get_contents(__DIR__.'/schema.sql')))) as $sql) {
    $db->exec($sql);
}

function datLai(PDO $db): void
{
    $db->exec('DELETE FROM enrollments');
    $db->exec('DELETE FROM sections');
    $db->exec('DELETE FROM students');
    $sv = implode(',', array_map(fn ($i) => "($i, 'SV $i', 20)", range(1, 300)));
    $db->exec("INSERT INTO students (id, name, max_credits) VALUES $sv");
    $db->exec("INSERT INTO sections (id, code, credits, capacity, weekday, start_period, end_period) VALUES
        (1, 'TOAN-01', 3, 40, 2, 1, 3),
        (2, 'LY-01',  12, 40, 3, 1, 3),
        (3, 'HOA-01', 12, 40, 4, 1, 3)");
}

/** Chạy mỗi phần tử của $dsViec trong một tiến trình riêng, xuất phát cùng lúc. */
function chayDua(string $cach, array $dsViec, int $nghi): array
{
    $luc = microtime(true) + 0.8 + count($dsViec) * 0.05;
    $ps = [];
    foreach ($dsViec as $viec) {
        $p = proc_open(
            [PHP_BINARY, __DIR__.'/worker.php', $cach, sprintf('%.6F', $luc), (string) $nghi, implode(',', $viec)],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $ong,
        );
        $ps[] = [$p, $ong];
    }
    $tong = [];
    $xong = $luc;
    foreach ($ps as [$p, $ong]) {
        $ra = stream_get_contents($ong[1]);
        $r = json_decode($ra, true) ?? throw new RuntimeException('Worker lỗi: '.$ra.stream_get_contents($ong[2]));
        proc_close($p);
        if ($r['tre']) {
            fwrite(STDERR, "(!) có worker xuất phát muộn, kết quả lượt này kém tin cậy\n");
        }
        foreach ($r['kq'] as $k => $n) {
            $tong[$k] = ($tong[$k] ?? 0) + $n;
        }
        $xong = max($xong, $r['xong']);
    }
    ksort($tong);

    return [$tong, ($xong - $luc) * 1000];
}

function kiemTra(string $ten, bool $dat): string
{
    global $loi;
    $dat || $loi++;

    return ($dat ? '[ĐẠT] ' : '[KHÔNG ĐẠT] ').$ten;
}

$demDK = fn (int $lop) => (int) $db->query("SELECT COUNT(*) FROM enrollments WHERE section_id = $lop")->fetchColumn();
$demCot = fn (int $lop) => (int) $db->query("SELECT enrolled_count FROM sections WHERE id = $lop")->fetchColumn();
$chu = fn (array $kq) => implode(', ', array_map(fn ($k, $n) => "$k=$n", array_keys($kq), $kq));

echo "== 1. 300 sinh viên giành 40 slot, $soTienTrinh tiến trình song song ==\n";
printf("%-18s %8s %12s %8s  %s\n", 'cach', 'thuc_te', 'cot_dem', 'ms', 'ket_qua');
$viec = array_fill(0, $soTienTrinh, []);
foreach (range(1, 300) as $i) {
    $viec[$i % $soTienTrinh][] = "$i:1";
}
$viec = array_filter($viec);
$phaiDung = ['khoaBiQuan', 'khoaLacQuan', 'nguyenTu', 'hoanChinh'];
foreach (['ngayTho', 'chiTransaction', 'saiThuTu', ...$phaiDung] as $cach) {
    datLai($db);
    [$kq, $ms] = chayDua($cach, $viec, 3000);
    [$tt, $cot] = [$demDK(1), $demCot(1)];
    printf("%-18s %5d/40 %9d/40 %8d  %s\n", $cach, $tt, $cot, $ms, $chu($kq));
    if (in_array($cach, $phaiDung, true)) {
        echo '    ', kiemTra('đủ 40, không vượt, cột đếm khớp số dòng', $tt === 40 && $cot === 40), "\n";
    }
}

echo "\n== 2. Một sinh viên mở 2 tab, đăng ký 2 lớp 12 tín chỉ (tối đa 20) ==\n";
foreach (['quenKhoaSinhVien', 'hoanChinh'] as $cach) {
    datLai($db);
    [$kq] = chayDua($cach, [['1:2'], ['1:3']], 50000);
    $tc = (int) $db->query('SELECT COALESCE(SUM(s.credits),0) FROM enrollments e JOIN sections s ON s.id=e.section_id WHERE e.student_id=1')->fetchColumn();
    printf("%-18s %d tín chỉ  (%s)\n", $cach, $tc, $chu($kq));
    if ($cach === 'hoanChinh') {
        echo '    ', kiemTra('không vượt 20 tín chỉ', $tc === 12), "\n";
    }
}

echo "\n== 3. Bấm đúp: cùng sinh viên, cùng lớp, 5 request ==\n";
foreach (['nguyenTu', 'hoanChinh'] as $cach) {
    datLai($db);
    [$kq] = chayDua($cach, array_fill(0, 5, ['1:1']), 3000);
    printf("%-18s %s\n    %s\n", $cach, $chu($kq), kiemTra('1 dòng, cột đếm = 1', $demDK(1) === 1 && $demCot(1) === 1));
}

echo "\n== 4. Bấm huỷ 5 lần cùng lúc ==\n";
datLai($db);
chayDua('hoanChinh', [['1:1'], ['2:1']], 0);
[$kq] = chayDua('huy', array_fill(0, 5, ['1:1']), 0);
printf("%-18s %s\n    %s\n", 'huy', $chu($kq), kiemTra('chỉ trả lại đúng 1 slot', $demDK(1) === 1 && $demCot(1) === 1));

echo "\n", $loi === 0 ? "TẤT CẢ KIỂM TRA ĐẠT\n" : "$loi KIỂM TRA KHÔNG ĐẠT\n";
exit($loi === 0 ? 0 : 1);
