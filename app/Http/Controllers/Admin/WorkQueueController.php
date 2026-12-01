<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\WorkQueueService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * Trang "Việc cần làm" (01/12): trang đầu của nhân viên sau khi đăng nhập. Mỗi người thấy việc đang chờ trong nhóm quyền
 * của mình; quản trị viên thấy thêm khu "Chờ quản trị viên duyệt". Chỉ đọc (WorkQueueService).
 */
class WorkQueueController extends Controller
{
    public function index(Request $request, WorkQueueService $queue): View
    {
        $user = $request->user();
        if ($queue->hasNoGroups($user)) {
            return view('admin.no-permission');
        }
        $items = $queue->items($user);

        return view('admin.tasks.index', [
            'sections' => collect($items)->groupBy('section'),
            'todo' => $queue->badge($user),
        ]);
    }
}
