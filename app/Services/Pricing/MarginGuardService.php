<?php

namespace App\Services\Pricing;

use App\Enums\FlashSaleStatus;
use App\Models\FlashSaleItem;
use App\Models\Plant;
use App\Services\StaffNoticeService;
use App\Support\Format;

/**
 * Công thức biên lợi nhuận gộp (%) dùng chung và cảnh báo tự động khi giá nhập thay đổi làm giá vốn bình quân
 * chạm / vượt giá bán niêm yết hoặc giá Flash Sale đang / sắp chạy.
 */
final class MarginGuardService
{
    public function __construct(private StaffNoticeService $notices) {}

    /**
     * Biên lợi nhuận gộp (%) = (doanh thu − giá vốn) ÷ doanh thu × 100, làm tròn 1 chữ số thập phân.
     * Doanh thu <= 0 -> null (không chia cho 0).
     */
    public static function percent(int $revenue, int $cost): ?float
    {
        return $revenue > 0 ? round(($revenue - $cost) * 100 / $revenue, 1) : null;
    }

    /**
     * Kiểm tra các cây vừa cập nhật giá vốn bình quân (sau nhập kho hoặc duyệt điều chỉnh giá nhập):
     * nếu cây đang bán có giá vốn >= giá bán niêm yết hoặc >= giá trong đợt Flash Sale đã duyệt chưa kết thúc,
     * báo ngay cho quản trị viên qua chuông thông báo nội bộ.
     *
     * @param  iterable<int, Plant>  $plants
     */
    public function alertIfUnprofitable(iterable $plants, string $documentCode): void
    {
        $active = [];
        foreach ($plants as $plant) {
            if ($plant->is_active && ! $plant->trashed() && $plant->cost_price > 0) {
                $active[$plant->id] = $plant;
            }
        }
        if ($active === []) {
            return;
        }

        $saleItems = FlashSaleItem::with('sale')
            ->whereIn('plant_id', array_keys($active))
            ->whereHas('sale', fn ($q) => $q->where('status', FlashSaleStatus::Approved->value)->where('ends_at', '>', now()))
            ->get()
            ->groupBy('plant_id');

        $warnings = [];
        foreach ($active as $plantId => $plant) {
            if ($plant->cost_price >= $plant->price) {
                $warnings[] = "{$plant->name}: giá vốn BQ ".Format::money($plant->cost_price).' ≥ giá bán '.Format::money($plant->price);

                continue;
            }
            foreach ($saleItems->get($plantId, collect()) as $saleItem) {
                if ($saleItem->sale_price < $plant->price && $plant->cost_price >= $saleItem->sale_price) {
                    $warnings[] = "{$plant->name}: giá vốn BQ ".Format::money($plant->cost_price)
                        .' ≥ giá Flash Sale "'.$saleItem->sale->name.'" ('.Format::money($saleItem->sale_price).')';
                }
            }
        }

        if ($warnings === []) {
            return;
        }

        $this->notices->notifyAdmins(
            'catalog',
            "Cảnh báo biên lợi nhuận âm sau {$documentCode}",
            implode('; ', $warnings).'. Vui lòng kiểm tra lại giá bán hoặc đợt Flash Sale.',
            route('admin.plants.index', ['bien-ln' => 'lo'], false),
        );
    }
}
