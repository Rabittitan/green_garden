<?php

use App\Support\DbCheck;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Danh sách voucher ở trang thanh toán (chủ shop duyệt 30/11/2026). CHỈ THÊM 1 cột:
 * coupons.is_public = mã chung được hiện cho mọi khách ở trang thanh toán (hệ thống tự áp mã tốt nhất trong danh sách).
 * Mã chung không đánh dấu (vd mã KOL, mã nội bộ) vẫn phải gõ tay; mã riêng trong ví khách luôn hiện cho chủ ví.
 * Mã chung đang có mặc định KHÔNG hiện (giữ như cũ), quản trị viên tự bật từng mã.
 */
return new class extends Migration
{
    public function up(): void
    {
        DbCheck::assertSupportedEngine();
        Schema::table('coupons', function (Blueprint $table) {
            $table->boolean('is_public')->default(false)->after('is_active');
        });
    }

    public function down(): void
    {
        Schema::table('coupons', function (Blueprint $table) {
            $table->dropColumn('is_public');
        });
    }
};
