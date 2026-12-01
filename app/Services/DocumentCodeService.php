<?php

namespace App\Services;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Mã chứng từ tăng dần, đánh số lại theo tháng (giờ VN): YCN-2612-0001 (yêu cầu nhập), PN (phiếu nhập kho),
 * DC (điều chỉnh nhập / trả NCC), KK (phiếu kiểm kê), BL (phiếu báo lỗi). Dùng chung cho mọi loại chứng từ
 * (trước 01/12 nằm trong PurchaseService nên các service kho phải phụ thuộc service nhập hàng chỉ để lấy mã).
 *
 * Hai giao dịch song song có thể đọc cùng số lớn nhất -> trùng UNIQUE: thử lại với số kế tiếp.
 * (MySQL chỉ rollback câu INSERT lỗi, transaction bên ngoài vẫn tiếp tục.)
 */
class DocumentCodeService
{
    private const MAX_ATTEMPTS = 10;

    /**
     * Tạo chứng từ: gọi $create với mã kế tiếp, trùng mã thì thử lại.
     *
     * @template T of \Illuminate\Database\Eloquent\Model
     *
     * @param  callable(string): T  $create
     * @return T
     */
    public function create(string $prefix, string $table, callable $create)
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $create($this->next($prefix, $table));
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt >= self::MAX_ATTEMPTS || ! str_contains($e->getMessage(), "{$table}_code_unique")) {
                    throw $e;
                }
                usleep(random_int(1000, 20000));
            }
        }
    }

    /** Mã kế tiếp của tháng hiện tại, vd "PN-2612-0007". */
    public function next(string $prefix, string $table): string
    {
        $base = $prefix.'-'.now(config('shop.display_timezone'))->format('ym').'-';
        $last = DB::table($table)->where('code', 'like', $base.'%')->max('code');
        $seq = $last ? ((int) substr($last, -4)) + 1 : 1;

        return $base.str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
    }
}
