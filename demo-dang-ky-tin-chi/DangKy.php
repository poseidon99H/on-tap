<?php

declare(strict_types=1);

/**
 * Các cách xử lý "đăng ký lớp học phần còn slot", từ sai đến đúng.
 * Mỗi hàm trả về: 'ok' | 'het_cho' | 'da_dang_ky' | 'qua_tin_chi' | 'trung_lich' | 'het_luot_thu'
 *
 * $nghi: số micro giây giả lập thời gian xử lý giữa lúc ĐỌC và lúc GHI
 * (kiểm tra môn tiên quyết, gọi service khác...). Mọi cách đều chịu cùng độ trễ này.
 */
final class DangKy
{
    public function __construct(private PDO $db, private int $nghi = 3000) {}

    /** SAI 1: đọc rồi ghi, không khoá. */
    public function ngayTho(int $sv, int $lop): string
    {
        $l = $this->one('SELECT enrolled_count, capacity FROM sections WHERE id = ?', [$lop]);
        if ($l['enrolled_count'] >= $l['capacity']) {
            return 'het_cho';
        }
        usleep($this->nghi);   // <- lúc này request khác cũng đọc thấy "còn chỗ"

        $this->run('UPDATE sections SET enrolled_count = ? WHERE id = ?', [$l['enrolled_count'] + 1, $lop]);
        $this->ghiDanh($sv, $lop);

        return 'ok';
    }

    /** SAI 2: y hệt trên nhưng bọc transaction. Transaction KHÔNG tự khoá dòng đã SELECT. */
    public function chiTransaction(int $sv, int $lop): string
    {
        return $this->tx(fn () => $this->ngayTho($sv, $lop));
    }

    /** SAI 3: UPDATE nguyên tử nhưng INSERT trước. Không vượt sĩ số, nhưng rất dễ deadlock. */
    public function saiThuTu(int $sv, int $lop): string
    {
        return $this->tx(function () use ($sv, $lop) {
            $this->ghiDanh($sv, $lop);   // khoá ngoại đặt khoá CHIA SẺ (S) lên dòng sections
            usleep($this->nghi);

            return $this->giuCho($lop) ? 'ok' : 'het_cho';   // cần khoá ĐỘC QUYỀN (X): hai bên chờ nhau
        });
    }

    /** ĐÚNG A: khoá bi quan, SELECT ... FOR UPDATE (Laravel: lockForUpdate()). */
    public function khoaBiQuan(int $sv, int $lop): string
    {
        return $this->tx(function () use ($sv, $lop) {
            $l = $this->one('SELECT enrolled_count, capacity FROM sections WHERE id = ? FOR UPDATE', [$lop]);
            if ($l['enrolled_count'] >= $l['capacity']) {
                return 'het_cho';
            }
            usleep($this->nghi);   // người khác phải xếp hàng chờ suốt đoạn này

            $this->run('UPDATE sections SET enrolled_count = enrolled_count + 1 WHERE id = ?', [$lop]);
            $this->ghiDanh($sv, $lop);

            return 'ok';
        });
    }

    /** ĐÚNG B: khoá lạc quan, cột version. Ghi thất bại thì đọc lại và thử lại. */
    public function khoaLacQuan(int $sv, int $lop, int $toiDa = 5): string
    {
        for ($lan = 1; $lan <= $toiDa; $lan++) {
            // Mỗi lần thử là transaction MỚI. Thử lại trong cùng transaction REPEATABLE READ
            // sẽ đọc mãi snapshot cũ, version không bao giờ khớp.
            $kq = $this->tx(function () use ($sv, $lop) {
                $l = $this->one('SELECT enrolled_count, capacity, version FROM sections WHERE id = ?', [$lop]);
                if ($l['enrolled_count'] >= $l['capacity']) {
                    return 'het_cho';
                }
                usleep($this->nghi);

                $n = $this->run(
                    'UPDATE sections SET enrolled_count = enrolled_count + 1, version = version + 1
                     WHERE id = ? AND version = ?',
                    [$lop, $l['version']],
                );
                if ($n === 0) {
                    return 'thu_lai';
                }
                $this->ghiDanh($sv, $lop);

                return 'ok';
            });
            if ($kq !== 'thu_lai') {
                return $kq;
            }
            usleep(random_int(1000, 5000) * $lan);
        }

        return 'het_luot_thu';
    }

    /** ĐÚNG C: UPDATE có điều kiện. Kiểm tra và ghi là MỘT câu lệnh, giữ khoá ngắn nhất. */
    public function nguyenTu(int $sv, int $lop): string
    {
        usleep($this->nghi);   // việc chậm làm TRƯỚC khi giữ khoá

        return $this->tx(function () use ($sv, $lop) {
            if (! $this->giuCho($lop)) {
                return 'het_cho';
            }
            $this->ghiDanh($sv, $lop);   // trùng -> 1062 -> rollback, slot được trả lại

            return 'ok';
        });
    }

    /**
     * HOÀN CHỈNH: khoá dòng SINH VIÊN rồi mới kiểm tra tín chỉ/trùng lịch, sau đó giữ chỗ nguyên tử.
     * Khoá lớp học phần không cứu được trường hợp MỘT sinh viên mở 2 tab đăng ký 2 lớp KHÁC nhau.
     */
    public function hoanChinh(int $sv, int $lop): string
    {
        return $this->tx(function () use ($sv, $lop) {
            // Khoá TRƯỚC, đọc SAU. Một SELECT thường đặt trước câu này sẽ chốt snapshot cũ
            // (REPEATABLE READ) và các phép kiểm tra bên dưới đọc dữ liệu cũ.
            $s = $this->one('SELECT max_credits FROM students WHERE id = ? FOR UPDATE', [$sv]);
            if ($loi = $this->viPhamQuyDinh($sv, $lop, (int) $s['max_credits'])) {
                return $loi;
            }
            usleep($this->nghi);
            if (! $this->giuCho($lop)) {
                return 'het_cho';
            }
            $this->ghiDanh($sv, $lop);

            return 'ok';
        });
    }

    /** Như hoanChinh() nhưng QUÊN khoá sinh viên: dùng để thấy lỗi 2 tab. */
    public function quenKhoaSinhVien(int $sv, int $lop): string
    {
        return $this->tx(function () use ($sv, $lop) {
            $s = $this->one('SELECT max_credits FROM students WHERE id = ?', [$sv]);
            if ($loi = $this->viPhamQuyDinh($sv, $lop, (int) $s['max_credits'])) {
                return $loi;
            }
            usleep($this->nghi);
            if (! $this->giuCho($lop)) {
                return 'het_cho';
            }
            $this->ghiDanh($sv, $lop);

            return 'ok';
        });
    }

    /** Huỷ đăng ký: chỉ trả slot khi DELETE thật sự xoá được dòng (chống bấm huỷ nhiều lần). */
    public function huy(int $sv, int $lop): string
    {
        return $this->tx(function () use ($sv, $lop) {
            // Cùng thứ tự khoá với lúc đăng ký: sinh viên -> lớp -> enrollments.
            $this->one('SELECT id FROM students WHERE id = ? FOR UPDATE', [$sv]);
            $this->one('SELECT id FROM sections WHERE id = ? FOR UPDATE', [$lop]);
            if ($this->run('DELETE FROM enrollments WHERE student_id = ? AND section_id = ?', [$sv, $lop]) === 0) {
                return 'chua_dang_ky';
            }
            $this->run('UPDATE sections SET enrolled_count = enrolled_count - 1 WHERE id = ?', [$lop]);

            return 'ok';
        });
    }

    // ---------- phần dùng chung ----------

    private function giuCho(int $lop): bool
    {
        return $this->run(
            'UPDATE sections SET enrolled_count = enrolled_count + 1 WHERE id = ? AND enrolled_count < capacity',
            [$lop],
        ) === 1;
    }

    private function ghiDanh(int $sv, int $lop): void
    {
        $this->run('INSERT INTO enrollments (student_id, section_id) VALUES (?, ?)', [$sv, $lop]);
    }

    private function viPhamQuyDinh(int $sv, int $lop, int $toiDa): ?string
    {
        $moi = $this->one('SELECT credits, weekday, start_period, end_period FROM sections WHERE id = ?', [$lop]);
        $q = $this->db->prepare(
            'SELECT s.id, s.credits, s.weekday, s.start_period, s.end_period
             FROM enrollments e JOIN sections s ON s.id = e.section_id WHERE e.student_id = ?',
        );
        $q->execute([$sv]);
        $tong = (int) $moi['credits'];
        foreach ($q->fetchAll() as $c) {
            if ((int) $c['id'] === $lop) {
                return 'da_dang_ky';
            }
            if ($c['weekday'] === $moi['weekday']
                && $c['start_period'] <= $moi['end_period']
                && $moi['start_period'] <= $c['end_period']) {
                return 'trung_lich';
            }
            $tong += (int) $c['credits'];
        }

        return $tong > $toiDa ? 'qua_tin_chi' : null;
    }

    /** Chỉ COMMIT khi 'ok'. Mọi kết quả khác đều ROLLBACK. */
    private function tx(callable $viec): string
    {
        $this->db->beginTransaction();
        try {
            $kq = $viec();
            $kq === 'ok' ? $this->db->commit() : $this->db->rollBack();

            return $kq;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    private function one(string $sql, array $p): array
    {
        $q = $this->db->prepare($sql);
        $q->execute($p);

        return $q->fetch() ?: throw new RuntimeException('Không tìm thấy bản ghi');
    }

    private function run(string $sql, array $p): int
    {
        $q = $this->db->prepare($sql);
        $q->execute($p);

        return $q->rowCount();
    }
}
