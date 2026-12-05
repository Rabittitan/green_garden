<?php

namespace App\Support;

/**
 * Tạo chuỗi dữ liệu mã QR thanh toán chuẩn EMVCo Napas247 (VietQR / VNPAY-QR) ngay trên server, không phụ thuộc API ngoài.
 * Quét bằng ứng dụng ngân hàng sẽ tự điền: Ngân hàng + Số tài khoản + Số tiền chính xác + Nội dung chuyển khoản = Mã đơn hàng.
 */
final class VietQr
{
    /** Mã BIN 6 chữ số theo chuẩn Napas cho các ngân hàng phổ biến tại Việt Nam. */
    private const BANK_BINS = [
        'vietcombank' => '970436',
        'vcb' => '970436',
        'mbbank' => '970422',
        'mb' => '970422',
        'techcombank' => '970407',
        'tcb' => '970407',
        'vietinbank' => '970415',
        'ctg' => '970415',
        'bidv' => '970418',
        'agribank' => '970405',
        'acb' => '970416',
        'tpbank' => '970423',
        'vpbank' => '970432',
        'sacombank' => '970403',
        'vib' => '970441',
        'hdbank' => '970437',
        'shb' => '970443',
        'ocb' => '970448',
        'msb' => '970426',
        'eximbank' => '970431',
    ];

    /** Tài khoản mẫu khi chạy môi trường dev chưa cấu hình SHOP_BANK_ACCOUNT_NO để khung mã EMVCo vẫn hợp lệ chuẩn. */
    private const DEMO_ACCOUNT = '0011009999999';

    /**
     * Sinh chuỗi EMVCo QR động (Point of Initiation = 12) kèm số tiền VND và nội dung chuyển khoản = mã đơn hàng.
     */
    public static function payload(int $amount, string $orderCode, ?string $bankName = null, ?string $accountNo = null): string
    {
        $bin = self::bankBin($bankName ?? (string) config('shop.bank_transfer.bank_name', 'Vietcombank'));
        $acct = preg_replace('/[^A-Za-z0-9]/', '', (string) ($accountNo ?? config('shop.bank_transfer.account_no', ''))) ?: '';
        if ($acct === '') {
            $acct = self::DEMO_ACCOUNT;
        }
        $ndck = preg_replace('/[^A-Za-z0-9 \-]/', '', trim($orderCode)) ?: 'DONHANG';
        $ndck = substr($ndck, 0, 50);

        $beneficiary = self::tlv('00', $bin).self::tlv('01', $acct);
        $napas = self::tlv('00', 'A000000727').self::tlv('01', $beneficiary).self::tlv('02', 'QRIBFTTA');
        $additional = self::tlv('08', $ndck);

        $body = self::tlv('00', '01')
            .self::tlv('01', '12')
            .self::tlv('38', $napas)
            .self::tlv('53', '704')
            .($amount > 0 ? self::tlv('54', (string) $amount) : '')
            .self::tlv('58', 'VN')
            .self::tlv('62', $additional)
            .'6304';

        return $body.self::crc16($body);
    }

    public static function bankBin(string $bankName): string
    {
        $key = strtolower((string) preg_replace('/\s+/', '', trim($bankName)));
        foreach (self::BANK_BINS as $alias => $bin) {
            if ($key !== '' && str_contains($key, $alias)) {
                return $bin;
            }
        }

        return '970436';
    }

    private static function tlv(string $id, string $value): string
    {
        return $id.str_pad((string) strlen($value), 2, '0', STR_PAD_LEFT).$value;
    }

    /** CRC-16/CCITT-FALSE (đa thức 0x1021, khởi tạo 0xFFFF) theo đặc tả EMVCo. */
    public static function crc16(string $data): string
    {
        $crc = 0xFFFF;
        $len = strlen($data);
        for ($i = 0; $i < $len; $i++) {
            $crc ^= ord($data[$i]) << 8;
            for ($b = 0; $b < 8; $b++) {
                $crc = ($crc & 0x8000) !== 0 ? (($crc << 1) ^ 0x1021) & 0xFFFF : ($crc << 1) & 0xFFFF;
            }
        }

        return strtoupper(str_pad(dechex($crc), 4, '0', STR_PAD_LEFT));
    }
}
