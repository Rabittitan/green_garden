<?php

use App\Support\DbCheck;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phí ship theo TỪNG CÂY + SỐ LƯỢNG + VÙNG (chủ shop duyệt 30/11/2026), thay cho phí theo vùng + khối lượng (25/11):
 *  - plants.ship_base_fee: phí gốc khi đơn có cây này (đơn tính 1 lần phí gốc cao nhất);
 *    plants.ship_extra_fee: cộng thêm cho mỗi cây còn lại (lũy tiến, không nhân phí gốc theo số lượng).
 *  - shipping_zones.fee_percent: hệ số % của vùng nhân lên phí cả đơn (tỉnh -> vùng giữ nguyên).
 *  - BỎ (chủ shop duyệt xóa cột không còn dùng): shipping_zones.base_fee / base_weight_grams / extra_fee_per_kg, plants.weight_grams.
 * Cây đang có được điền sẵn phí mặc định trong config/shop.php (30.000đ / 5.000đ); vùng đang có = 100%.
 */
return new class extends Migration
{
    public function up(): void
    {
        DbCheck::assertSupportedEngine();
        $base = (int) config('shop.shipping.default_base_fee', 30000);
        $extra = (int) config('shop.shipping.default_extra_fee', 5000);

        Schema::table('plants', function (Blueprint $table) use ($base, $extra) {
            $table->unsignedInteger('ship_base_fee')->default($base)->after('pot_size');
            $table->unsignedInteger('ship_extra_fee')->default($extra)->after('ship_base_fee');
        });
        DbCheck::add('plants', 'chk_plants_ship_fee', 'ship_base_fee >= 1 AND ship_extra_fee <= ship_base_fee');

        Schema::table('shipping_zones', function (Blueprint $table) {
            $table->unsignedSmallInteger('fee_percent')->default(100)->after('name');
        });
        DbCheck::add('shipping_zones', 'chk_sz_fee_percent', 'fee_percent BETWEEN 1 AND 1000');

        DB::statement('ALTER TABLE `plants` DROP CHECK `chk_plants_weight`');
        Schema::table('plants', function (Blueprint $table) {
            $table->dropColumn('weight_grams');
        });
        Schema::table('shipping_zones', function (Blueprint $table) {
            $table->dropColumn(['base_fee', 'base_weight_grams', 'extra_fee_per_kg']);
        });
    }

    public function down(): void
    {
        Schema::table('shipping_zones', function (Blueprint $table) {
            $table->unsignedBigInteger('base_fee')->default(30000)->after('name');
            $table->unsignedInteger('base_weight_grams')->default(2000)->after('base_fee');
            $table->unsignedBigInteger('extra_fee_per_kg')->default(0)->after('base_weight_grams');
        });
        Schema::table('plants', function (Blueprint $table) {
            $table->unsignedInteger('weight_grams')->nullable()->after('pot_size');
        });
        DbCheck::add('plants', 'chk_plants_weight', 'weight_grams IS NULL OR weight_grams BETWEEN 1 AND 200000');

        DB::statement('ALTER TABLE `shipping_zones` DROP CHECK `chk_sz_fee_percent`');
        Schema::table('shipping_zones', function (Blueprint $table) {
            $table->dropColumn('fee_percent');
        });
        DB::statement('ALTER TABLE `plants` DROP CHECK `chk_plants_ship_fee`');
        Schema::table('plants', function (Blueprint $table) {
            $table->dropColumn(['ship_base_fee', 'ship_extra_fee']);
        });
    }
};
