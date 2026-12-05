<?php

namespace App\Http\Controllers\Admin;

use App\Enums\UserRole;
use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\StaffNotice;
use App\Models\User;
use App\Services\StaffNoticeService;
use App\Support\Search;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * Quản trị viên giao việc cho nhân viên (01/12, admin:admin): ra lệnh kiểm kê, yêu cầu tạo flash sale, lập yêu cầu nhập...
 * Theo dõi từng người: đã xem lúc nào, đã xong lúc nào.
 */
class AssignmentController extends Controller
{
    public function __construct(private StaffNoticeService $notices) {}

    public function index(Request $request): View
    {
        $q = Search::clean($request->query('q'));
        $filter = $request->query('loc') === 'chua-xong' ? 'chua-xong' : 'tat-ca';
        $assignments = StaffNotice::where('kind', 'assignment')
            ->withCount([
                'recipients',
                'recipients as read_count' => fn ($r) => $r->whereNotNull('read_at'),
                'recipients as done_count' => fn ($r) => $r->whereNotNull('done_at'),
                'recipients as open_active_count' => fn ($r) => $r->whereNull('done_at')->whereHas('user', fn ($u) => $u->where('is_active', true)),
            ])
            ->when($filter === 'chua-xong', fn ($w) => $w->whereHas('recipients', fn ($r) => $r->whereNull('done_at')
                ->whereHas('user', fn ($u) => $u->where('is_active', true))))
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('title', 'like', Search::contains($q))->orWhere('body', 'like', Search::contains($q))))
            ->latest('id')->paginate(20)->withQueryString();

        return view('admin.assignments.index', [
            'assignments' => $assignments,
            'filter' => $filter,
            'employees' => User::whereIn('role', [UserRole::Staff->value, UserRole::Warehouse->value])->where('is_active', true)
                ->orderBy('role')->orderBy('name')->get(['id', 'name', 'role']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'audience' => ['required', Rule::in(array_keys(StaffNotice::AUDIENCES))],
            'user_id' => ['nullable', 'required_if:audience,user', 'integer'],
            'category' => ['required', Rule::in(array_keys(StaffNoticeService::CATEGORY_TARGETS))],
            'title' => ['required', 'string', 'max:150'],
            'body' => ['nullable', 'string', 'max:2000'],
            'due_at' => ['nullable', 'date_format:Y-m-d\TH:i'],
        ], [], ['audience' => 'người nhận', 'user_id' => 'nhân viên', 'category' => 'loại việc', 'title' => 'việc cần làm', 'body' => 'nội dung',
            'due_at' => 'hạn chót']);
        $due = isset($data['due_at']) ? Carbon::createFromFormat('Y-m-d\TH:i', $data['due_at'], (string) config('shop.display_timezone'))?->utc() : null;
        if ($due !== null && $due->isPast()) {
            return back()->withInput()->with('error', 'Hạn chót phải ở tương lai.');
        }
        try {
            $notice = $this->notices->assign($request->user(), ['audience' => $data['audience'], 'user_id' => isset($data['user_id']) ? (int) $data['user_id'] : null,
                'category' => $data['category'], 'title' => $data['title'], 'body' => $data['body'] ?? null, 'due_at' => $due]);
        } catch (BusinessException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('admin.assignments.show', $notice)
            ->with('success', 'Đã giao việc cho '.$notice->recipients()->count().' nhân viên. Họ thấy thông báo ngay trên màn hình.');
    }

    public function show(StaffNotice $notice): View
    {
        abort_unless($notice->isAssignment(), 404);
        $notice->load(['sender', 'recipients.user']);

        return view('admin.assignments.show', ['notice' => $notice]);
    }
}
