<?php

namespace App\Enums;

/** Trạng thái của TỪNG chậu cây (bảng plant_units). */
enum PlantUnitStatus: string
{
    case InStock = 'in_stock';      // đang trên kệ (kể cả chậu đã có đơn đặt nhưng chưa quét giao)
    case Sold = 'sold';             // đã quét giao cho một dòng đơn
    case Damaged = 'damaged';       // xuất hủy: chết, dập, sâu bệnh... (phiếu báo lỗi / hàng hoàn bị hỏng)
    case Lost = 'lost';             // kiểm kê không thấy
    case ToSupplier = 'to_supplier'; // đã trả lại nhà cung cấp (phiếu điều chỉnh nhập)
    case Void = 'void';             // hủy mã: phiếu nhập ghi thừa, chậu không có thật (phiếu điều chỉnh nhập)

    public function label(): string
    {
        return match ($this) {
            self::InStock => 'Trong kho',
            self::Sold => 'Đã giao',
            self::Damaged => 'Đã hủy (lỗi)',
            self::Lost => 'Thất lạc',
            self::ToSupplier => 'Đã trả NCC',
            self::Void => 'Hủy mã (nhập thừa)',
        };
    }

    public function badge(): string
    {
        return match ($this) {
            self::InStock => 'bg-success',
            self::Sold => 'bg-primary',
            self::Damaged => 'bg-danger',
            self::Lost => 'bg-warning text-dark',
            self::ToSupplier => 'bg-info text-dark',
            self::Void => 'bg-secondary',
        };
    }
}
