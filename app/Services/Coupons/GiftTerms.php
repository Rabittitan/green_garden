<?php

namespace App\Services\Coupons;

use App\Enums\CouponType;
use App\Models\CouponGiftRule;

/** Quyền lợi của 1 mã quà tặng (luật tặng tự động hoặc tặng tay): gói 6 giá trị đi cùng nhau thay cho 6 tham số rời. */
final class GiftTerms
{
    public function __construct(
        public readonly string $name,
        public readonly CouponType $type,
        public readonly int $value,
        public readonly ?int $maxDiscount,
        public readonly int $minOrder,
        public readonly int $validDays,
    ) {}

    public static function fromRule(CouponGiftRule $rule): self
    {
        return new self($rule->name, $rule->type, $rule->value, $rule->max_discount_amount, $rule->min_order_amount, $rule->valid_days);
    }
}
