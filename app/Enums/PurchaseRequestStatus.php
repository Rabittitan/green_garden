<?php

namespace App\Enums;

enum PurchaseRequestStatus: string
{
    case Draft = 'draft';
    case Submitted = 'submitted';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Ordered = 'ordered';
    case PartiallyReceived = 'partially_received';
    case Received = 'received';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Nháp',
            self::Submitted => 'Chờ duyệt',
            self::Approved => 'Đã duyệt',
            self::Rejected => 'Từ chối',
            self::Ordered => 'Đã đặt NCC',
            self::PartiallyReceived => 'Đã nhận một phần',
            self::Received => 'Đã nhận đủ',
            self::Cancelled => 'Đã hủy',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Draft => 'secondary',
            self::Submitted => 'warning',
            self::Approved, self::Ordered => 'info',
            self::PartiallyReceived => 'primary',
            self::Received => 'success',
            self::Rejected, self::Cancelled => 'danger',
        };
    }

    /**
     * Trạng thái "đang chờ hàng về": được lập / hoàn tất phiếu nhập. 30/11: phải qua bước "Đặt nhà cung cấp" (chọn NCC 1 lần)
     * rồi mới lập phiếu nhập; 02/12: trang "Lập phiếu nhập" liệt kê đúng các yêu cầu này để gõ / chọn mã.
     *
     * @return list<self>
     */
    public static function receivable(): array
    {
        return [self::Ordered, self::PartiallyReceived];
    }

    public function isReceivable(): bool
    {
        return in_array($this, self::receivable(), true);
    }

    /** Chuyển trạng thái THỦ CÔNG (các trạng thái "đã nhận" do phiếu nhập tự đặt, không qua đây). */
    public function canTransitionTo(self $to): bool
    {
        return in_array($to, match ($this) {
            self::Draft => [self::Submitted, self::Cancelled],
            self::Submitted => [self::Approved, self::Rejected, self::Draft],
            self::Approved => [self::Ordered, self::Cancelled],
            self::Ordered => [self::PartiallyReceived, self::Received, self::Cancelled],
            self::PartiallyReceived => [self::Received],   // đóng yêu cầu: chấp nhận NCC giao thiếu
            self::Rejected, self::Received, self::Cancelled => [],
        }, true);
    }
}
