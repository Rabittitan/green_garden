<?php

use App\Support\DbCheck;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Bỏ cột / bảng không còn dùng (chủ shop duyệt 30/11/2026, sau khi rà toàn bộ CSDL):
 *  - orders.confirmed_at / shipped_at / returned_at / cancelled_at: chỉ được ghi, không ai đọc; thời điểm + người đổi trạng thái
 *    đã có đủ trong order_status_histories. Bỏ kèm 3 CHECK chỉ ràng buộc các cột này (chk_o_cancel, chk_o_shipped_at, chk_o_returned_at).
 *  - users.tier_achieved_at: chỉ được ghi; đã có trong membership_tier_histories.
 *  - job_batches: bảng mặc định của khung, shop không chạy việc theo lô.
 * Giữ lại các cột chỉ-ghi làm bằng chứng (log VNPay, IP hỏi đáp, người ẩn đánh giá…).
 */
return new class extends Migration
{
    private const ORDER_TIMES = ['confirmed_at', 'shipped_at', 'returned_at', 'cancelled_at'];

    public function up(): void
    {
        DbCheck::assertSupportedEngine();
        foreach (['chk_o_cancel', 'chk_o_shipped_at', 'chk_o_returned_at'] as $check) {
            DB::statement("ALTER TABLE `orders` DROP CHECK `{$check}`");
        }
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(self::ORDER_TIMES);
        });
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('tier_achieved_at');
        });
        Schema::dropIfExists('job_batches');
    }

    public function down(): void
    {
        Schema::create('job_batches', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('name');
            $table->integer('total_jobs');
            $table->integer('pending_jobs');
            $table->integer('failed_jobs');
            $table->longText('failed_job_ids');
            $table->mediumText('options')->nullable();
            $table->integer('cancelled_at')->nullable();
            $table->integer('created_at');
            $table->integer('finished_at')->nullable();
        });
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('tier_achieved_at')->nullable()->after('lifetime_spend');
        });
        Schema::table('orders', function (Blueprint $table) {
            foreach (self::ORDER_TIMES as $col) {
                $table->timestamp($col)->nullable();
            }
        });
        // Dựng lại từ lịch sử đơn để 3 CHECK cũ thêm lại được
        $from = fn (array $statuses) => '(SELECT MIN(h.created_at) FROM order_status_histories h WHERE h.order_id = orders.id AND h.to_status IN ('
            .implode(',', array_map(fn ($s) => "'{$s}'", $statuses)).'))';
        DB::statement('UPDATE orders SET confirmed_at = '.$from(['confirmed']).', shipped_at = '.$from(['shipping'])
            .', returned_at = '.$from(['returned']).', cancelled_at = '.$from(['cancelled']));
        DB::statement("UPDATE orders SET shipped_at = COALESCE(shipped_at, updated_at) WHERE status IN ('shipping','completed','returning','returned')");
        DB::statement("UPDATE orders SET returned_at = CASE WHEN status = 'returned' THEN COALESCE(returned_at, updated_at) ELSE NULL END");
        DB::statement("UPDATE orders SET cancelled_at = CASE WHEN status = 'cancelled' THEN COALESCE(cancelled_at, updated_at) ELSE NULL END");
        DbCheck::addMany('orders', [
            'chk_o_cancel' => "(status = 'cancelled') = (cancelled_at IS NOT NULL)",
            'chk_o_shipped_at' => "status NOT IN ('shipping','completed','returning','returned') OR shipped_at IS NOT NULL",
            'chk_o_returned_at' => "(status = 'returned') = (returned_at IS NOT NULL)",
        ]);
    }
};
