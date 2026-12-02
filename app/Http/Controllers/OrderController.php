<?php

namespace App\Http\Controllers;

use App\Enums\ActorType;
use App\Enums\OrderStatus;
use App\Exceptions\BusinessException;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PlantReview;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Support\LiveToken;
use App\Support\Search;
use App\Support\VietQr;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/** Đơn hàng của khách: lịch sử, chi tiết, thanh toán lại, hủy, yêu cầu trả hàng. */
class OrderController extends Controller
{
    public function __construct(private OrderService $orders) {}

    public function index(Request $request): View
    {
        $q = Search::clean($request->query('q'));                           // 01/12: tìm theo mã đơn hoặc tên cây
        $orders = $request->user()->orders()
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('code', 'like', Search::contains($q))
                ->orWhereHas('items', fn ($i) => $i->where('plant_name', 'like', Search::contains($q)))))
            ->latest('id')->paginate(10)->withQueryString();

        return view('orders.index', ['orders' => $orders, 'toReview' => $this->awaitingReview($request->user()->id),
            'liveToken' => LiveToken::orders($request->user()->orders()->getQuery()),
            'tab' => $request->query('tab') === 'cho-danh-gia' ? 'review' : 'orders']);
    }

    /**
     * Cây khách đã NHẬN (dòng hàng của đơn hoàn thành) mà chưa đánh giá, mỗi cây 1 dòng, mới nhất trước.
     * Cùng điều kiện với ReviewService::proofOfPurchase; cây ngừng bán bị bỏ (trang cây 404). 1 câu SQL + nạp cây.
     *
     * @return Collection<int, OrderItem>
     */
    private function awaitingReview(int $userId): Collection
    {
        return OrderItem::with(['plant', 'order'])
            ->whereHas('order', fn ($q) => $q->where('user_id', $userId)->where('status', OrderStatus::Completed->value))
            ->whereHas('plant', fn ($q) => $q->where('is_active', true)->whereNull('deleted_at'))
            ->whereNotIn('plant_id', PlantReview::where('user_id', $userId)->select('plant_id'))
            ->latest('id')->take(30)->get()->unique('plant_id')->values();
    }

    /** Trang đơn của khách tự cập nhật (01/12): dấu phiên bản của đơn. Chỉ đọc (không tự hủy đơn quá hạn ở đây). */
    public function live(Order $order): JsonResponse
    {
        Gate::authorize('view', $order);

        return response()->json(['token' => LiveToken::order($order),
            'message' => "Đơn {$order->code} vừa cập nhật: {$order->status->label()}."]);
    }

    /** Danh sách "Đơn hàng của tôi" tự cập nhật: dấu phiên bản của mọi đơn của khách. Chỉ đọc. */
    public function liveList(Request $request): JsonResponse
    {
        return response()->json(['token' => LiveToken::orders($request->user()->orders()->getQuery()),
            'message' => 'Đơn hàng của bạn vừa có cập nhật.']);
    }

    public function show(Order $order): View
    {
        Gate::authorize('view', $order);
        $this->orders->expireIfOverdue($order);                         // hết hạn thì hủy ngay, không chờ lệnh định kỳ
        $order->refresh()->load(['items.plant', 'payments', 'histories', 'tier']);

        // Đơn đã nhận hàng: mỗi cây có nút đánh giá; 1 truy vấn lấy đánh giá sẵn có của khách cho các cây trong đơn
        $myReviews = $order->status === OrderStatus::Completed
            ? PlantReview::where('user_id', $order->user_id)->whereIn('plant_id', $order->items->pluck('plant_id'))->get()->keyBy('plant_id')
            : collect();

        return view('orders.show', ['order' => $order, 'bank' => config('shop.bank_transfer'), 'myReviews' => $myReviews,
            'vietqr' => VietQr::forOrder($order)]);                       // 02/12: mã QR chuyển khoản (null = chỉ hiện thông tin chữ)
    }

    /** Sang cổng thanh toán (lần đầu hoặc trả tiếp: cùng một giao dịch đang chờ). */
    public function pay(Request $request, Order $order, PaymentService $payments): RedirectResponse
    {
        Gate::authorize('view', $order);
        if ($this->orders->expireIfOverdue($order) || $request->user()->cannot('pay', $order->refresh())) {
            return redirect()->route('orders.show', $order)->with('error', 'Đơn hàng không còn ở trạng thái chờ thanh toán.');
        }
        try {
            $url = $payments->checkoutUrl($order, route('payment.vnpay.return'), (string) $request->ip());
        } catch (BusinessException $e) {
            return redirect()->route('orders.show', $order)->with('error', $e->getMessage());
        }

        return redirect()->away($url);
    }

    public function cancel(Request $request, Order $order): RedirectResponse
    {
        Gate::authorize('cancel', $order);
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        try {
            $this->orders->cancel($order, ActorType::Customer, $request->user(), $data['reason']);
        } catch (BusinessException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('orders.show', $order)->with('success', 'Đã hủy đơn hàng.');
    }

    public function updateNote(Request $request, Order $order): RedirectResponse
    {
        Gate::authorize('view', $order);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:'.OrderService::NOTE_MAX]], [], ['note' => 'ghi chú']);
        try {
            $this->orders->updateNote($order, $request->user(), $data['note'] ?? null);
        } catch (BusinessException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('orders.show', $order)->with('success', 'Đã lưu ghi chú cho shop.');
    }

    /** Hóa đơn bán lẻ để in / lưu PDF (chỉ đọc: không chạy hủy đơn quá hạn như trang chi tiết). */
    public function invoice(Order $order): View
    {
        Gate::authorize('view', $order);

        return view('invoices.order', ['order' => $order->load(['items', 'tier']), 'backUrl' => route('orders.show', $order)]);
    }

    public function requestReturn(Request $request, Order $order): RedirectResponse
    {
        Gate::authorize('requestReturn', $order);
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        try {
            $this->orders->markReturning($order, ActorType::Customer, $request->user(), $data['reason']);
        } catch (BusinessException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('orders.show', $order)->with('success', 'Đã gửi yêu cầu trả hàng. Shop sẽ liên hệ để nhận lại cây.');
    }
}
