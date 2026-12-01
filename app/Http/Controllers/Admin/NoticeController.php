<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\StaffNoticeRecipient;
use App\Services\StaffNoticeService;
use App\Services\WorkQueueService;
use App\Support\Search;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Thông báo của chính người đang đăng nhập (01/12): việc quản trị viên giao + thông báo tự động.
 * Trang và JSON chỉ đọc; đã xem / đã xong là POST. Mỗi người chỉ thấy / đổi dòng của mình (dòng người khác -> 404).
 */
class NoticeController extends Controller
{
    public const FILTERS = ['chua-xem' => 'Chưa xem', 'chua-xong' => 'Việc chưa xong', 'tat-ca' => 'Tất cả'];

    public function __construct(private StaffNoticeService $notices) {}

    public function index(Request $request): View
    {
        $filter = array_key_exists((string) $request->query('loc'), self::FILTERS) ? (string) $request->query('loc') : 'tat-ca';
        $q = Search::clean($request->query('q'));
        $rows = StaffNoticeRecipient::with(['notice.sender'])->where('user_id', $request->user()->id)
            ->when($filter === 'chua-xem', fn ($w) => $w->whereNull('read_at'))
            ->when($filter === 'chua-xong', fn ($w) => $w->whereNull('done_at')->whereHas('notice', fn ($n) => $n->where('kind', 'assignment')))
            ->when($q !== '', fn ($w) => $w->whereHas('notice', fn ($n) => $n->where(fn ($x) => $x->where('title', 'like', Search::contains($q))
                ->orWhere('body', 'like', Search::contains($q)))))
            ->latest('id')->paginate(20)->withQueryString();

        return view('admin.notices.index', ['rows' => $rows, 'filter' => $filter]);
    }

    /**
     * Cho JS (chuông + thông báo nổi + số việc trên menu): số chưa xem, số việc, các thông báo chưa xem mới hơn ?sau=<id>.
     * Chỉ đọc; 2 câu SQL (đếm chung với trang Việc cần làm + danh sách mới).
     */
    public function poll(Request $request, WorkQueueService $queue): JsonResponse
    {
        $user = $request->user();
        $since = max(0, (int) $request->query('sau', 0));

        return response()->json([
            'unread' => $queue->unreadNotices($user),
            'todo' => $queue->badge($user),
            'items' => $since > 0 || $request->boolean('dau') ? $this->notices->freshFor($user, $since) : [],
            'open_url' => route('admin.notices.open', ['recipient' => '__ID__']),
        ]);
    }

    /** Mở một thông báo: đánh dấu đã xem rồi tới đúng trang cần làm (hoặc về danh sách thông báo). */
    public function open(Request $request, StaffNoticeRecipient $recipient): RedirectResponse
    {
        abort_unless($recipient->user_id === $request->user()->id, 404);
        $this->notices->markRead($recipient, $request->user());
        $url = $recipient->notice->url;

        return $url !== null && str_starts_with($url, '/admin') ? redirect($url) : redirect()->route('admin.notices.index');
    }

    public function readAll(Request $request): RedirectResponse
    {
        $n = $this->notices->markAllRead($request->user());

        return back()->with('success', $n > 0 ? "Đã đánh dấu {$n} thông báo là đã xem." : 'Không còn thông báo nào chưa xem.');
    }

    public function done(Request $request, StaffNoticeRecipient $recipient): RedirectResponse
    {
        abort_unless($recipient->user_id === $request->user()->id, 404);
        try {
            $this->notices->markDone($recipient, $request->user());
        } catch (BusinessException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Đã báo quản trị viên: việc "'.$recipient->notice->title.'" đã xong.');
    }
}
