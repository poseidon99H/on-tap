<?php

namespace App\Services;

use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/** Bản Laravel của DangKy::hoanChinh(). Chép vào app/Services để dùng (cần 3 bảng trong schema.sql). */
class DangKyService
{
    /** @throws DomainException khi vi phạm quy định hoặc hết chỗ */
    public function dangKy(int $studentId, int $sectionId): void
    {
        try {
            // Tham số 3: tự chạy lại cả closure tối đa 3 lần nếu gặp deadlock (1213).
            DB::transaction(function () use ($studentId, $sectionId) {
                // 1. Khoá dòng sinh viên: các tab của CÙNG một người phải xếp hàng, người khác không bị ảnh hưởng.
                $student = DB::table('students')->where('id', $studentId)->lockForUpdate()->first()
                    ?? throw new DomainException('Không tìm thấy sinh viên');
                $moi = DB::table('sections')->where('id', $sectionId)->first()
                    ?? throw new DomainException('Không tìm thấy lớp học phần');

                // 2. Kiểm tra quy định, đọc SAU khi đã khoá.
                $daCo = DB::table('enrollments as e')->join('sections as s', 's.id', '=', 'e.section_id')
                    ->where('e.student_id', $studentId)->get(['s.*']);

                if ($daCo->contains('id', $sectionId)) {
                    throw new DomainException('Đã đăng ký lớp này');
                }
                if ($daCo->contains(fn ($s) => $s->weekday === $moi->weekday
                    && $s->start_period <= $moi->end_period && $moi->start_period <= $s->end_period)) {
                    throw new DomainException('Trùng lịch học');
                }
                if ($daCo->sum('credits') + $moi->credits > $student->max_credits) {
                    throw new DomainException('Vượt số tín chỉ tối đa');
                }

                // 3. Giữ chỗ bằng một câu UPDATE có điều kiện. 0 dòng bị ảnh hưởng = hết chỗ.
                $giuDuoc = DB::table('sections')->where('id', $sectionId)
                    ->whereColumn('enrolled_count', '<', 'capacity')
                    ->increment('enrolled_count');
                if ($giuDuoc === 0) {
                    throw new DomainException('Lớp đã hết chỗ');   // ném exception -> rollback
                }

                // 4. Ghi danh SAU khi giữ chỗ. INSERT trước sẽ dễ deadlock vì khoá ngoại.
                DB::table('enrollments')->insert(['student_id' => $studentId, 'section_id' => $sectionId]);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw new DomainException('Đã đăng ký lớp này');
        }

        // Gửi mail, thông báo: để NGOÀI transaction, hoặc dispatch(...)->afterCommit().
    }
}
