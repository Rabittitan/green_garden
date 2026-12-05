<?php

namespace App\Services\Coupons;

use App\Enums\CouponType;
use App\Models\CouponGiftRule;
use Illuminate\Validation\Validator;

/** Quyền lợi của 1 mã quà tặng (luật tặng tự động hoặc tặng tay) + kiểm tra giá trị giảm dùng chung mọi form mã giảm giá. */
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

    /** Kiểm tra chéo giữa loại mã (percent / fixed / free_shipping) và mức giảm; dùng thống nhất cho mã chung, luật tặng và tặng tay. */
    public static function validateDiscount(Validator $v, ?string $type, mixed $rawValue): void
    {
        $value = (int) $rawValue;
        match ($type) {
            CouponType::Percent->value => ($value < 1 || $value > 100) && $v->errors()->add('value', 'Giảm theo % phải từ 1 đến 100.'),
            CouponType::Fixed->value => $value < 1 && $v->errors()->add('value', 'Số tiền giảm phải lớn hơn 0.'),
            default => null,
        };
    }
}
