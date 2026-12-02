<?php

namespace App\Support;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Models\Order;
use Illuminate\Support\Str;

/**
 * Mã QR chuyển khoản theo chuẩn VietQR (NAPAS 247, định dạng EMVCo "merchant-presented"), 02/12: app ngân hàng nào quét cũng
 * tự điền ngân hàng, số tài khoản, số tiền và nội dung chuyển khoản. Lớp này chỉ dựng CHUỖI dữ liệu (không gọi dịch vụ ngoài);
 * trình duyệt vẽ ảnh QR bằng thư viện tự host public/js/vendor/qrcode-generator (public/js/vietqr.js).
 *
 * Mỗi trường = mã 2 số + độ dài 2 số + giá trị:
 *   00 "01" phiên bản · 01 "12" QR động (có số tiền)
 *   38 tài khoản nhận: 00 GUID NAPAS "A000000727" · 01 (00 BIN ngân hàng 6 số, 01 số tài khoản) · 02 "QRIBFTTA" chuyển tới số tài khoản
 *   53 "704" VND · 54 số tiền · 58 "VN" · 62 dữ liệu thêm: 08 nội dung chuyển khoản
 *   63 CRC-16/CCITT-FALSE của cả chuỗi phía trước, tính cả "6304"
 */
final class VietQr
{
    public const NAPAS_GUID = 'A000000727';

    public const SERVICE_TO_ACCOUNT = 'QRIBFTTA';

    /** Nội dung chuyển khoản dài nhất (trường 62-08 của VietQR). */
    public const MEMO_MAX = 25;

    /**
     * Chuỗi VietQR cho đơn chuyển khoản còn chờ thanh toán; null khi không phải đơn đó hoặc shop chưa khai đủ
     * mã ngân hàng (SHOP_BANK_BIN) + số tài khoản: khi đó trang chỉ hiện thông tin chữ như trước.
     */
    public static function forOrder(Order $order): ?string
    {
        if ($order->payment_method !== PaymentMethod::BankTransfer || $order->status !== OrderStatus::PendingPayment) {
            return null;
        }
        $bank = (array) config('shop.bank_transfer');

        return self::payload($bank['bank_bin'] ?? null, $bank['account_no'] ?? null, $order->total, $order->code);
    }

    /** Chuỗi VietQR; null khi BIN không đủ 6 số, số tài khoản rỗng / sai ký tự hoặc số tiền không hợp lệ. */
    public static function payload(?string $bin, ?string $accountNo, int $amount, string $memo): ?string
    {
        $bin = trim((string) $bin);
        $account = (string) preg_replace('/\s+/', '', (string) $accountNo);
        if (preg_match('/^\d{6}$/', $bin) !== 1 || preg_match('/^[0-9A-Za-z]{1,19}$/', $account) !== 1 || $amount < 1 || $amount > 9_999_999_999_999) {
            return null;
        }
        $merchant = self::field('00', self::NAPAS_GUID)
            .self::field('01', self::field('00', $bin).self::field('01', $account))
            .self::field('02', self::SERVICE_TO_ACCOUNT);
        $memo = self::memo($memo);
        $data = self::field('00', '01').self::field('01', '12').self::field('38', $merchant)
            .self::field('53', '704').self::field('54', (string) $amount).self::field('58', 'VN')
            .($memo !== '' ? self::field('62', self::field('08', $memo)) : '')
            .'6304';

        return $data.self::crc16($data);
    }

    /** Nội dung chuyển khoản: bỏ dấu, chỉ giữ chữ, số, khoảng trắng (app ngân hàng hay cắt ký tự khác), tối đa 25 ký tự. */
    public static function memo(string $text): string
    {
        $plain = (string) preg_replace('/[^A-Za-z0-9 ]+/', ' ', Str::ascii($text, 'vi'));

        return trim(substr((string) preg_replace('/\s+/', ' ', trim($plain)), 0, self::MEMO_MAX));
    }

    /** CRC-16/CCITT-FALSE (đa thức 0x1021, khởi tạo 0xFFFF, không đảo bit), 4 ký tự hex in hoa. */
    public static function crc16(string $data): string
    {
        $crc = 0xFFFF;
        for ($i = 0, $n = strlen($data); $i < $n; $i++) {
            $crc ^= ord($data[$i]) << 8;
            for ($bit = 0; $bit < 8; $bit++) {
                $crc = ($crc & 0x8000) !== 0 ? (($crc << 1) ^ 0x1021) & 0xFFFF : ($crc << 1) & 0xFFFF;
            }
        }

        return sprintf('%04X', $crc);
    }

    private static function field(string $id, string $value): string
    {
        return $id.str_pad((string) strlen($value), 2, '0', STR_PAD_LEFT).$value;
    }
}
