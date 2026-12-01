<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Khu quản trị.  ->middleware('admin')          : nhân viên + quản trị
 *                ->middleware('admin:orders')   : quản trị, hoặc nhân viên được cấp quyền đó (App\Enums\StaffPermission)
 *                ->middleware('admin:orders,fulfillment') : có MỘT trong các nhóm (vd đơn hàng xem được cả bán hàng lẫn kho)
 *                ->middleware('admin:admin')    : CHỈ quản trị (tiền, chính sách, nhân viên)
 * Chạy TRƯỚC khi nạp model từ URL (bootstrap/app.php): không có quyền luôn nhận 403, kể cả với id không tồn tại.
 */
class AdminMiddleware
{
    public function handle(Request $request, Closure $next, string ...$levels): Response
    {
        $user = $request->user();
        $levels = $levels === [] ? ['staff'] : $levels;
        $ok = $user && $user->is_active && match ($levels[0]) {
            'admin' => $user->isAdmin(),
            'staff' => $user->isBackOffice(),
            default => $user->isBackOffice() && $user->hasAnyPermission(...$levels),
        };
        if (! $ok) {
            abort(403, 'Bạn không có quyền truy cập chức năng này.');
        }

        return $next($request);
    }
}
