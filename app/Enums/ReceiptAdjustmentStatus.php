<?php

namespace App\Enums;

/** Trạng thái phiếu điều chỉnh nhập / trả NCC (bảng receipt_adjustments, CHECK chk_ra_status). */
enum ReceiptAdjustmentStatus: string
{
    case Submitted = 'submitted';
    case Approved = 'approved';
    case Rejected = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::Submitted => 'Chờ duyệt',
            self::Approved => 'Đã duyệt',
            self::Rejected => 'Từ chối',
        };
    }

    public function badge(): string
    {
        return match ($this) {
            self::Submitted => 'bg-warning text-dark',
            self::Approved => 'bg-success',
            self::Rejected => 'bg-secondary',
        };
    }
}
