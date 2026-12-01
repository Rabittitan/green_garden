<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Models\Order;
use App\Models\User;
use App\Notifications\Admin\BankTransferWaiting;
use App\Support\Notifier;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Nhắc quản trị viên xác nhận đơn chuyển khoản (01/12). Chỉ quản trị viên xác nhận được tiền vào (admin:admin);
 * quá hạn giữ hàng (shop.payment.hold_minutes.bank_transfer) mà chưa xác nhận thì orders:expire-unpaid hủy đơn,
 * tiền khách chuyển sau đó thành khoản phải hoàn. Không ghi DB nghiệp vụ: chỉ gửi email (sau commit, qua hàng đợi).
 */
class BankTransferAlertService
{
    /** Khách vừa đặt đơn chuyển khoản (gọi trong transaction đặt hàng; email đi sau commit). */
    public function orderPlaced(Order $order, User $customer): void
    {
        if ($order->payment_method !== PaymentMethod::BankTransfer || $order->status !== OrderStatus::PendingPayment) {
            return;
        }
        foreach ($this->admins() as $admin) {
            Notifier::send($admin, BankTransferWaiting::for($order, $customer->name));
        }
    }

    /**
     * Đơn chuyển khoản còn chờ xác nhận và chỉ còn <= shop.payment.bank_transfer_remind_before_minutes phút trước giờ tự hủy:
     * nhắc 1 lần mỗi đơn (khóa cache add nguyên tử; lỡ một lượt chạy thì lượt sau vẫn nhắc). Trả số đơn đã nhắc.
     */
    public function remindExpiring(int $limit = 200): int
    {
        $lead = (int) config('shop.payment.bank_transfer_remind_before_minutes');
        $orders = Order::with('user:id,name')->where('status', OrderStatus::PendingPayment->value)
            ->where('payment_method', PaymentMethod::BankTransfer->value)
            ->where('payment_expires_at', '>', now())
            ->where('payment_expires_at', '<=', now()->addMinutes($lead))
            ->orderBy('payment_expires_at')->limit($limit)->get();
        if ($orders->isEmpty()) {
            return 0;
        }
        $admins = $this->admins();
        $sent = 0;
        foreach ($orders as $order) {
            if (! Cache::add("bank-transfer-reminded:{$order->id}", 1, now()->addMinutes($lead)->addDay())) {
                continue;                                                    // đã nhắc đơn này rồi
            }
            foreach ($admins as $admin) {
                Notifier::send($admin, BankTransferWaiting::for($order, $order->user->name, reminder: true));
            }
            $sent++;
        }

        return $sent;
    }

    /** @return Collection<int, User> */
    private function admins(): Collection
    {
        return User::where('role', UserRole::Admin->value)->where('is_active', true)->orderBy('id')->get();
    }
}
