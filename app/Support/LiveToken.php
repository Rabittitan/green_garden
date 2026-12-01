<?php

namespace App\Support;

use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;

/**
 * "Dấu phiên bản" để trang tự nhận ra dữ liệu đã đổi mà không cần tải lại (01/12, js/live-status.js):
 * trang in dấu lúc hiển thị, JS hỏi lại dấu mới mỗi 20 giây; khác nhau = đơn vừa đổi trạng thái / tiền / ghi chú.
 * Chỉ đọc, không chứa dữ liệu nhạy cảm (trạng thái + mốc cập nhật).
 */
final class LiveToken
{
    public static function order(Order $order): string
    {
        return implode('|', [$order->status->value, $order->payment_status->value, $order->updated_at?->getTimestamp() ?? 0]);
    }

    /** @param Builder<Order> $orders */
    public static function orders(Builder $orders): string
    {
        $row = $orders->toBase()->selectRaw('COUNT(*) AS n, MAX(updated_at) AS last')->first();

        return ($row->n ?? 0).'|'.($row->last ?? '');
    }
}
