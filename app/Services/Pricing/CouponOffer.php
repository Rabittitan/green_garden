<?php

namespace App\Services\Pricing;

use App\Models\Coupon;

/**
 * Một voucher trong danh sách ở trang thanh toán: dùng được thì kèm báo giá + số tiền khách tiết kiệm thêm
 * (so với không dùng mã), không dùng được thì kèm lý do cụ thể (thiếu tiền, sai hạng, hết lượt...).
 */
final class CouponOffer
{
    public function __construct(
        public readonly Coupon $coupon,
        public readonly ?Quote $quote,
        public readonly int $saving,
        public readonly ?string $reason,
        public bool $best = false,
    ) {}

    public function usable(): bool
    {
        return $this->quote !== null && $this->reason === null && $this->saving > 0;
    }
}
