<?php

namespace App\Support;

use Illuminate\Support\Facades\File;

/**
 * Đọc / lưu cấu hình tài khoản ngân hàng nhận chuyển khoản VietQR của cửa hàng (không cần sửa .env).
 * Ưu tiên dữ liệu Quản trị viên lưu tại storage/app/bank_transfer.json, dự phòng về config('shop.bank_transfer').
 */
final class BankTransferConfig
{
    /** Danh sách ngân hàng hỗ trợ sinh mã EMVCo Napas247 (VietQR). */
    public const BANKS = [
        'Vietcombank' => 'Vietcombank (Ngân hàng TMCP Ngoại thương VN)',
        'MBBank' => 'MBBank (Ngân hàng TMCP Quân đội)',
        'Techcombank' => 'Techcombank (Ngân hàng TMCP Kỹ thương VN)',
        'VietinBank' => 'VietinBank (Ngân hàng TMCP Công thương VN)',
        'BIDV' => 'BIDV (Ngân hàng TMCP Đầu tư & Phát triển VN)',
        'ACB' => 'ACB (Ngân hàng TMCP Á Châu)',
        'TPBank' => 'TPBank (Ngân hàng TMCP Tiên Phong)',
        'VPBank' => 'VPBank (Ngân hàng TMCP Việt Nam Thịnh Vượng)',
        'Agribank' => 'Agribank (Ngân hàng NN & PTNT VN)',
        'Sacombank' => 'Sacombank (Ngân hàng TMCP Sài Gòn Thương Tín)',
        'VIB' => 'VIB (Ngân hàng TMCP Quốc tế VN)',
        'HDBank' => 'HDBank (Ngân hàng TMCP Phát triển TP.HCM)',
    ];

    public static function path(): string
    {
        return storage_path('app/bank_transfer.json');
    }

    /** Nạp cấu hình đã lưu từ file vào config('shop.bank_transfer') lúc khởi động ứng dụng. */
    public static function boot(): void
    {
        if (app()->runningUnitTests()) {
            return;
        }
        $file = self::path();
        if (! is_file($file)) {
            return;
        }
        $decoded = json_decode((string) File::get($file), true);
        if (! is_array($decoded)) {
            return;
        }
        config([
            'shop.bank_transfer' => [
                'bank_name' => trim((string) ($decoded['bank_name'] ?? config('shop.bank_transfer.bank_name', 'Vietcombank'))),
                'account_no' => trim((string) ($decoded['account_no'] ?? '')),
                'account_name' => trim((string) ($decoded['account_name'] ?? config('shop.bank_transfer.account_name', 'GREENGARDEN SHOP'))),
            ],
        ]);
    }

    /**
     * Lưu cấu hình mới từ trang Quản trị và cập nhật ngay config trong bộ nhớ.
     *
     * @param  array{bank_name: string, account_no: string, account_name: string}  $data
     */
    public static function save(array $data): void
    {
        $clean = [
            'bank_name' => trim($data['bank_name']),
            'account_no' => preg_replace('/\s+/', '', trim($data['account_no'])) ?? '',
            'account_name' => mb_strtoupper(trim($data['account_name'])),
        ];
        config(['shop.bank_transfer' => $clean]);
        if (! app()->runningUnitTests()) {
            File::ensureDirectoryExists(dirname(self::path()));
            File::put(self::path(), (string) json_encode($clean, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        }
    }
}
