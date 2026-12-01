<?php

namespace App\Enums;

/** Loại sự kiện trong lịch sử từng chậu (bảng plant_unit_events chỉ ghi thêm, CHECK chk_pue_type). */
enum PlantUnitEventType: string
{
    case Created = 'created';
    case Shipped = 'shipped';
    case Returned = 'returned';
    case Damaged = 'damaged';
    case Lost = 'lost';
    case Found = 'found';
    case ToSupplier = 'to_supplier';
    case Voided = 'voided';

    public function label(): string
    {
        return match ($this) {
            self::Created => 'Nhập kho / phát mã',
            self::Shipped => 'Giao cho đơn',
            self::Returned => 'Hoàn về kho',
            self::Damaged => 'Xuất hủy (lỗi)',
            self::Lost => 'Kiểm kê: thất lạc',
            self::Found => 'Kiểm kê: tìm thấy lại',
            self::ToSupplier => 'Trả nhà cung cấp',
            self::Voided => 'Hủy mã: phiếu nhập ghi thừa',
        };
    }
}
