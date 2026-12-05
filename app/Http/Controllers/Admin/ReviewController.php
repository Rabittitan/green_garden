<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ReviewStatus;
use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\PlantReview;
use App\Services\ReviewService;
use App\Support\Search;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Kiểm duyệt đánh giá + trả lời của shop. */
class ReviewController extends Controller
{
    public function __construct(private ReviewService $reviews) {}

    public function index(Request $request): View
    {
        $counts = PlantReview::selectRaw('status, COUNT(*) c')->groupBy('status')->pluck('c', 'status');
        $lowCount = PlantReview::where('status', ReviewStatus::Approved->value)->where('rating', '<=', 2)->whereNull('shop_reply')->count();
        $filter = $request->query('loc') === 'sao-thap' ? 'sao-thap' : null;
        // Đánh giá mới hiện ngay (đã duyệt sẵn): mặc định mở tab "Chờ duyệt" khi còn việc, không thì mở tab đánh giá đang hiển thị
        $status = $filter === 'sao-thap' ? ReviewStatus::Approved->value : ($request->validate(['status' => ['nullable', Rule::enum(ReviewStatus::class)]])['status']
            ?? (($counts[ReviewStatus::Pending->value] ?? 0) > 0 ? ReviewStatus::Pending->value : ReviewStatus::Approved->value));
        $q = Search::clean($request->query('q'));                           // 01/12: tìm theo nội dung, tiêu đề, tên khách, tên cây
        $reviews = PlantReview::with(['plant', 'user', 'orderItem.order'])->where('status', $status)
            ->when($filter === 'sao-thap', fn ($w) => $w->where('rating', '<=', 2)->whereNull('shop_reply'))
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('content', 'like', Search::contains($q))->orWhere('title', 'like', Search::contains($q))
                ->orWhereHas('user', fn ($u) => $u->where('name', 'like', Search::contains($q)))
                ->orWhereHas('plant', fn ($p) => $p->where('name', 'like', Search::contains($q)))))
            ->latest('id')->paginate(20)->withQueryString();

        return view('admin.reviews.index', compact('reviews', 'counts', 'status', 'filter', 'lowCount'));
    }

    public function moderate(Request $request, PlantReview $review): RedirectResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in([ReviewStatus::Approved->value, ReviewStatus::Rejected->value])], 'reason' => ['nullable', 'string', 'max:255']]);
        try {
            $this->reviews->moderate($review, ReviewStatus::from($data['status']), $request->user(), $data['reason'] ?? null);
        } catch (BusinessException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $data['status'] === 'approved' ? 'Đã duyệt đánh giá.' : 'Đã từ chối đánh giá.');
    }

    public function reply(Request $request, PlantReview $review): RedirectResponse
    {
        $data = $request->validate(['shop_reply' => ['nullable', 'string', 'max:2000']]);
        $this->reviews->reply($review, $data['shop_reply'] ?? null);

        return back()->with('success', 'Đã lưu trả lời của shop.');
    }
}
