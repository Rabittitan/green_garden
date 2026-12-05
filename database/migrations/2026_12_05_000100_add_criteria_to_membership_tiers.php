<?php

use App\Support\DbCheck;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Bổ sung tiêu chí đa chiều xét Hạng thành viên (chủ shop duyệt 05/12/2026):
 *  - min_orders: số đơn hoàn thành đã qua hạn đổi trả tối thiểu (0 = không yêu cầu).
 *  - min_customer_days: số ngày gắn bó tính từ ngày tạo tài khoản tối thiểu (0 = không yêu cầu).
 *  - Hạng cơ bản (rank = 0) luôn có min_orders = 0 và min_customer_days = 0.
 */
return new class extends Migration
{
    public function up(): void
    {
        DbCheck::assertSupportedEngine();

        Schema::table('membership_tiers', function (Blueprint $table) {
            $table->unsignedInteger('min_orders')->default(0)->after('min_spend');
            $table->unsignedInteger('min_customer_days')->default(0)->after('min_orders');
        });

        DbCheck::add('membership_tiers', 'chk_mt_base_criteria', 'rank <> 0 OR (min_orders = 0 AND min_customer_days = 0)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE `membership_tiers` DROP CHECK `chk_mt_base_criteria`');

        Schema::table('membership_tiers', function (Blueprint $table) {
            $table->dropColumn(['min_orders', 'min_customer_days']);
        });
    }
};
