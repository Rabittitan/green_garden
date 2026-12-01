<?php

namespace App\Enums;

/** Trạng thái phiếu kiểm kê (bảng stock_counts, CHECK chk_sc_status). NV kho lập + quét; quản trị viên chốt. */
enum StockCountStatus: string
{
    case Draft = 'draft';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Đang kiểm',
            self::Completed => 'Đã chốt',
            self::Cancelled => 'Đã hủy',
        };
    }

    public function badge(): string
    {
        return match ($this) {
            self::Draft => 'bg-warning text-dark',
            self::Completed => 'bg-success',
            self::Cancelled => 'bg-secondary',
        };
    }
}
