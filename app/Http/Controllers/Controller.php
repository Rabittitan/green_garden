<?php

namespace App\Http\Controllers;

use App\Exceptions\BusinessException;
use Illuminate\Http\RedirectResponse;

abstract class Controller
{
    /**
     * Chạy 1 thao tác của service rồi quay về kèm thông báo nổi: lỗi nghiệp vụ (BusinessException, câu tiếng Việt cho người dùng)
     * -> "error"; xong -> "success". $to: trang đích; null = trang trước (khi lỗi giữ lại dữ liệu đã nhập).
     */
    protected function attempt(callable $action, string $success, ?string $to = null): RedirectResponse
    {
        try {
            $action();
        } catch (BusinessException $e) {
            return ($to === null ? back()->withInput() : redirect()->to($to))->with('error', $e->getMessage());
        }

        return ($to === null ? back() : redirect()->to($to))->with('success', $success);
    }
}
