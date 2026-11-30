<?php

namespace App\Services;

use App\Models\MembershipTier;
use App\Models\ShippingZone;
use App\Models\ShippingZoneProvince;
use Illuminate\Support\Collection;

/**
 * Phí vận chuyển theo TỪNG CÂY + SỐ LƯỢNG + VÙNG (chủ shop duyệt 30/11):
 *  - Tiền hàng (sau giảm) đạt ngưỡng miễn ship (chung hoặc riêng của hạng) -> 0đ.
 *  - Phí kiện = phí gốc CAO NHẤT trong đơn (tính 1 lần cho 1 cây) + phí "mỗi cây thêm" của từng cây còn lại
 *    (lũy tiến, không nhân phí gốc theo số lượng; đơn nhiều loại cây vẫn là 1 kiện).
 *  - Nhân hệ số % của vùng chứa tỉnh nhận hàng (chưa gán -> vùng mặc định; chưa có vùng nào -> 100%),
 *    rồi làm tròn LÊN tới shop.shipping.round_to.
 */
class ShippingFeeCalculator
{
    /** @var array{zones: Collection<int, ShippingZone>, map: array<string, int>}|null nạp 1 lần / request */
    private ?array $cache = null;

    public function freeShippingThreshold(MembershipTier $tier): int
    {
        return $tier->free_shipping_min_order ?? (int) config('shop.shipping.free_min_order');
    }

    /** @param  list<array{base: int, extra: int, qty: int}>  $parcel  mỗi dòng: phí gốc, phí mỗi cây thêm, số lượng */
    public function fee(int $merchandiseTotal, MembershipTier $tier, ?string $province, array $parcel): int
    {
        if ($merchandiseTotal >= $this->freeShippingThreshold($tier)) {
            return 0;
        }

        return $this->applyZone(self::parcelFee($parcel), $this->zoneFor($province));
    }

    /**
     * Phí kiện trước hệ số vùng: phí gốc cao nhất (1 cây) + phí thêm của mọi cây còn lại.
     *
     * @param  list<array{base: int, extra: int, qty: int}>  $parcel
     */
    public static function parcelFee(array $parcel): int
    {
        $parcel = array_values(array_filter($parcel, fn ($l) => $l['qty'] > 0));
        if ($parcel === []) {
            return 0;
        }
        $top = array_reduce($parcel, fn ($best, $l) => $best === null || $l['base'] > $best['base'] ? $l : $best);
        $extras = array_sum(array_map(fn ($l) => $l['extra'] * $l['qty'], $parcel));

        return $top['base'] + $extras - $top['extra'];                 // cây tính phí gốc không cộng thêm phí "mỗi cây thêm"
    }

    /** Nhân hệ số % của vùng rồi làm tròn lên. */
    public function applyZone(int $fee, ?ShippingZone $zone): int
    {
        if ($fee <= 0) {
            return 0;
        }
        $step = max(1, (int) config('shop.shipping.round_to', 1000));

        $den = 100 * $step;                                               // số nguyên: tránh sai số làm tròn của số thực

        return intdiv($fee * ($zone->fee_percent ?? 100) + $den - 1, $den) * $step;
    }

    /** Vùng áp cho tỉnh (null = chưa cấu hình vùng nào -> hệ số 100%). */
    public function zoneFor(?string $province): ?ShippingZone
    {
        $this->cache ??= [
            'zones' => ShippingZone::orderBy('sort_order')->orderBy('id')->get()->keyBy('id'),
            'map' => ShippingZoneProvince::pluck('shipping_zone_id', 'province')->map(fn ($v) => (int) $v)->all(),
        ];
        if ($this->cache['zones']->isEmpty()) {
            return null;
        }
        $id = $province !== null ? ($this->cache['map'][$province] ?? null) : null;

        return ($id !== null ? $this->cache['zones']->get($id) : null)
            ?? $this->cache['zones']->firstWhere('is_default', true)
            ?? $this->cache['zones']->first();
    }

    /** Admin vừa sửa vùng trong cùng request (test) -> nạp lại. */
    public function forget(): void
    {
        $this->cache = null;
    }
}
