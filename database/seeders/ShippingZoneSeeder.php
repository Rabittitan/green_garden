<?php

namespace Database\Seeders;

use App\Models\ShippingZone;
use App\Services\ShippingZoneService;
use Illuminate\Database\Seeder;

/**
 * Vùng phí ship MẪU để thử (KHÔNG chạy trong DatabaseSeeder: dữ liệu mẫu / test không có vùng nào, mọi tỉnh hệ số 100%):
 *   php artisan db:seed --class=ShippingZoneSeeder
 * Shop thật tự cấu hình ở Admin → Phí vận chuyển.
 */
class ShippingZoneSeeder extends Seeder
{
    public function run(ShippingZoneService $zones): void
    {
        if (app()->isProduction()) {
            throw new \RuntimeException('Không chạy dữ liệu mẫu ở production. Cấu hình vùng ở Admin → Phí vận chuyển.');
        }
        if (ShippingZone::exists()) {
            return;
        }
        $zones->save(null, ['name' => 'Nội thành TP.HCM', 'fee_percent' => 100, 'is_default' => false, 'sort_order' => 1],
            ['Thành phố Hồ Chí Minh']);
        $zones->save(null, ['name' => 'Miền Nam lân cận', 'fee_percent' => 130, 'is_default' => false, 'sort_order' => 2],
            ['Đồng Nai', 'Tây Ninh', 'Đồng Tháp', 'Vĩnh Long', 'An Giang', 'Thành phố Cần Thơ', 'Cà Mau', 'Lâm Đồng']);
        $zones->save(null, ['name' => 'Các tỉnh còn lại', 'fee_percent' => 160, 'is_default' => true, 'sort_order' => 3], []);
    }
}
