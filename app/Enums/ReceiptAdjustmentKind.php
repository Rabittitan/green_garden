<?php

namespace App\Enums;

/** Loại dòng của phiếu điều chỉnh nhập (bảng receipt_adjustment_items, CHECK chk_rai_kind). */
enum ReceiptAdjustmentKind: string
{
    case Return = 'return';     // chậu trả nhà cung cấp
    case Excess = 'excess';     // phiếu nhập ghi thừa: chậu không có thật
    case Price = 'price';       // sửa giá nhập của 1 dòng phiếu nhập

    public function label(): string
    {
        return match ($this) {
            self::Return => 'Trả nhà cung cấp',
            self::Excess => 'Nhập thừa (chậu không có thật)',
            self::Price => 'Sửa giá nhập',
        };
    }

    /**
     * Hai loại quét theo từng chậu (giá nhập sửa ở bảng giá, không quét chậu).
     *
     * @return list<self>
     */
    public static function perPot(): array
    {
        return [self::Return, self::Excess];
    }
}
