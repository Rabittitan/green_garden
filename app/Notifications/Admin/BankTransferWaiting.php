<?php

namespace App\Notifications\Admin;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Support\Format;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Đơn chuyển khoản chờ quản trị viên xác nhận đã nhận tiền (01/12): báo ngay khi khách đặt ($reminder = false)
 * và nhắc 1 lần khi sắp tới giờ tự hủy ($reminder = true). Quên xác nhận = đơn tự hủy dù khách đã chuyển tiền.
 * Chỉ giữ số liệu thô (không giữ model): hàng đợi chạy sau vẫn gửi đúng, không cần nạp quan hệ.
 */
class BankTransferWaiting extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public int $orderId,
        public string $code,
        public int $amount,
        public string $customer,
        public CarbonInterface $expiresAt,
        public bool $reminder = false,
    ) {}

    public static function for(Order $order, string $customer, bool $reminder = false): self
    {
        return new self($order->id, $order->code, $order->total, $customer, $order->payment_expires_at ?? now(), $reminder);
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /** Hàng đợi chậm: tới lúc gửi mà đơn đã được xác nhận / đã hủy thì thôi, không nhắc việc đã xong. */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        return Order::whereKey($this->orderId)->where('status', OrderStatus::PendingPayment->value)->exists();
    }

    public function toMail(object $notifiable): MailMessage
    {
        $money = Format::money($this->amount);
        $deadline = Format::datetime($this->expiresAt);
        $mail = (new MailMessage)->greeting('Xin chào '.$notifiable->name.',');
        if ($this->reminder) {
            $mail->error()
                ->subject("[Nhắc] Đơn {$this->code} sẽ tự hủy lúc {$deadline}: chưa xác nhận chuyển khoản - GreenGarden")
                ->line("Đơn {$this->code} của khách {$this->customer} ({$money}, chuyển khoản) vẫn chưa được xác nhận đã nhận tiền.");
        } else {
            $mail->subject("Đơn chuyển khoản mới {$this->code}: chờ xác nhận {$money} - GreenGarden")
                ->line("Khách {$this->customer} vừa đặt đơn {$this->code} và chọn chuyển khoản {$money}.");
        }

        return $mail
            ->line("Tìm trong sao kê ngân hàng giao dịch đúng {$money}, nội dung {$this->code}, rồi bấm \"Xác nhận chuyển khoản\" trên trang đơn.")
            ->line("Chưa xác nhận trước {$deadline} (giờ Việt Nam) thì đơn tự hủy và hàng về kho; tiền khách chuyển sau lúc đó phải hoàn lại cho khách.")
            ->action('Mở đơn '.$this->code, route('admin.orders.show', $this->orderId))
            ->salutation('Hệ thống GreenGarden');
    }
}
