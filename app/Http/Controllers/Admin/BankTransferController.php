<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\BankTransferConfig;
use App\Support\VietQr;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Quản trị viên cấu hình tài khoản ngân hàng nhận thanh toán mã QR (VietQR) trên trang Đặt hàng. */
class BankTransferController extends Controller
{
    public function index(): View
    {
        $cfg = (array) config('shop.bank_transfer');
        $sampleCode = config('shop.order_code_prefix', 'GL').'261205DEMO';

        return view('admin.bank-transfer.index', [
            'banks' => BankTransferConfig::BANKS,
            'bankName' => (string) ($cfg['bank_name'] ?? 'Vietcombank'),
            'accountNo' => (string) ($cfg['account_no'] ?? ''),
            'accountName' => (string) ($cfg['account_name'] ?? 'GREENGARDEN SHOP'),
            'sampleCode' => $sampleCode,
            'samplePayload' => VietQr::payload(280000, $sampleCode),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'bank_name' => ['required', 'string', 'max:80'],
            'account_no' => ['nullable', 'string', 'max:30', 'regex:/^[A-Za-z0-9\s]*$/'],
            'account_name' => ['required', 'string', 'max:100'],
        ], [
            'account_no.regex' => 'Số tài khoản chỉ gồm chữ cái và chữ số.',
        ], [
            'bank_name' => 'ngân hàng',
            'account_no' => 'số tài khoản',
            'account_name' => 'tên chủ tài khoản',
        ]);

        BankTransferConfig::save([
            'bank_name' => (string) $data['bank_name'],
            'account_no' => (string) ($data['account_no'] ?? ''),
            'account_name' => (string) $data['account_name'],
        ]);

        $enabled = trim((string) ($data['account_no'] ?? '')) !== '';

        return redirect()->route('admin.bank-transfer.index')->with(
            'success',
            $enabled
                ? 'Đã lưu tài khoản nhận mã QR (VietQR). Khách đặt hàng đã có thể chọn quét mã QR.'
                : 'Đã xóa số tài khoản: phương thức Chuyển khoản ngân hàng (VietQR) tạm ẩn trên trang Đặt hàng.'
        );
    }
}
