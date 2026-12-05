<?php

use App\Support\DbCheck;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bổ sung 3 chỉ mục cho các câu đếm chạy trên thanh menu quản trị và chuông thông báo (WorkQueueService, 04/12/2026):
 *  - payments (type, status): đếm khoản hoàn tiền đang chờ chuyển cho khách (trước chỉ có index bắt đầu bằng order_id).
 *  - plant_units (status, label_printed_at): kiểm tra còn chậu trong kho chưa in tem không (trước chỉ có index bắt đầu bằng plant_id).
 *  - stock_counts (status): đếm phiếu kiểm kê đang quét / chờ chốt.
 * CHỈ THÊM INDEX; không đổi cột, dữ liệu hay CHECK constraint nào.
 */
return new class extends Migration
{
    public function up(): void
    {
        DbCheck::assertSupportedEngine();

        Schema::table('payments', function (Blueprint $table) {
            $table->index(['type', 'status'], 'idx_pay_type_status');
        });

        Schema::table('plant_units', function (Blueprint $table) {
            $table->index(['status', 'label_printed_at'], 'idx_pu_status_printed');
        });

        Schema::table('stock_counts', function (Blueprint $table) {
            $table->index('status', 'idx_sc_status');
        });
    }

    public function down(): void
    {
        Schema::table('stock_counts', function (Blueprint $table) {
            $table->dropIndex('idx_sc_status');
        });

        Schema::table('plant_units', function (Blueprint $table) {
            $table->dropIndex('idx_pu_status_printed');
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex('idx_pay_type_status');
        });
    }
};
