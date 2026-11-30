<?php

namespace App\Notifications\Admin;

use App\Support\Format;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Nhắc hàng sắp hết (inventory:low-stock-digest, mỗi sáng): cây đang bán có tồn <= ngưỡng đặt hàng lại.
 * Gửi quản trị viên + nhân viên nhóm Nhập hàng; không có cây nào dưới ngưỡng thì không gửi.
 */
class LowStockDigest extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * @param  list<array{name: string, sku: string, stock: int, reorder_point: int, requests: list<string>}>  $rows  ít tồn trước
     */
    public function __construct(public array $rows, public DateTimeInterface $at) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $out = count(array_filter($this->rows, fn (array $r) => $r['stock'] === 0));
        $mail = (new MailMessage)
            ->subject('Hàng sắp hết: '.count($this->rows).' cây dưới ngưỡng'.($out > 0 ? ", {$out} cây đã hết" : '').' - GreenGarden')
            ->greeting('Xin chào '.$notifiable->name.',')
            ->line('Tồn kho lúc '.Format::datetime($this->at).' (tồn bán được / ngưỡng đặt hàng lại):');
        foreach ($this->rows as $r) {
            $mail->line('• '.$r['name'].' ('.$r['sku'].'): '.$r['stock'].' / '.$r['reorder_point']
                .($r['requests'] !== [] ? ' · đang có yêu cầu nhập '.implode(', ', $r['requests']) : ' · chưa có yêu cầu nhập'));
        }

        return $mail
            ->line('Cây đã có yêu cầu nhập đang mở thì không cần lập thêm; kiểm tra yêu cầu đó đã được duyệt / đặt hàng chưa.')
            ->action('Mở danh sách hàng sắp hết', route('admin.inventory.index', ['low' => 1]))
            ->salutation('Hệ thống GreenGarden');
    }
}
