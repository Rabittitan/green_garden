<?php

namespace App\Enums;

/** Trạng thái phiếu báo lỗi (bảng defect_reports, CHECK chk_dr_status). NV kho lập = chờ duyệt; quản trị viên duyệt hoặc từ chối. */
enum DefectReportStatus: string
{
    case Submitted = 'submitted';
    case Approved = 'approved';
    case Rejected = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::Submitted => 'Chờ duyệt',
            self::Approved => 'Đã duyệt, đã xuất hủy',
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
