<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Exceptions\InvalidSignatureException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Lỗi 403 (không có quyền / link ký sai) trên TRANG WEB: thay vì trang lỗi, đưa người dùng về trang đầu của vai trò
 * kèm thông báo nổi (yêu cầu chủ shop 26/11):
 *  - quản trị viên -> Thống kê; nhân viên -> Việc cần làm (01/12);
 *  - khách / chưa đăng nhập -> trang chủ shop.
 * Giữ nguyên 403 khi: gọi JSON (máy quét, AJAX), hoặc route không có phiên (VD /storage/...).
 * Kiểm quyền vẫn chạy trước khi nạp model từ URL: id có hay không đều nhận cùng một phản hồi (không dò được id).
 */
final class NoAccessRedirect
{
    public const DENIED = 'Bạn không có quyền truy cập trang đó.';

    public static function for(HttpExceptionInterface $e, Request $request): ?RedirectResponse
    {
        if ($e->getStatusCode() !== 403 || $request->expectsJson() || ! $request->hasSession()) {
            return null;
        }
        $user = $request->user();
        $home = $user instanceof User && $user->isBackOffice() ? route(self::adminLanding($user)) : route('home');
        if ($home === $request->url()) {                                     // phòng vòng lặp: chính trang đầu cũng bị chặn
            $home = route('home');
        }
        $message = $e instanceof InvalidSignatureException
            ? 'Liên kết không hợp lệ hoặc đã hết hạn.'
            : self::DENIED;

        return redirect()->to($home)->with('error', $message);
    }

    /**
     * Trang đầu khu quản trị: quản trị viên -> Thống kê; nhân viên -> Việc cần làm (01/12; nhân viên chưa được cấp nhóm quyền nào
     * thấy trang "chưa được cấp quyền" ở đó). Trang này không bao giờ trả 403 nên chuyển 1 lần, giữ được thông báo.
     */
    public static function adminLanding(User $user): string
    {
        return $user->isAdmin() ? 'admin.dashboard' : 'admin.tasks';
    }
}
