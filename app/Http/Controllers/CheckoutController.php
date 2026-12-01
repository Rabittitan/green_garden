<?php

namespace App\Http\Controllers;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Exceptions\BusinessException;
use App\Exceptions\CouponNotApplicableException;
use App\Exceptions\PriceChangedException;
use App\Http\Requests\PlaceOrderRequest;
use App\Models\User;
use App\Notifications\OrderReceived;
use App\Services\AddressService;
use App\Services\CartService;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\Pricing\Quote;
use App\Services\PricingService;
use App\Support\Format;
use App\Support\Notifier;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Xem lại đơn (báo giá) -> áp mã -> đặt hàng.
 * Con số khách thấy (expected_total) được gửi kèm khi đặt; giá đổi thì không tạo đơn.
 */
class CheckoutController extends Controller
{
    private const COUPON_KEY = 'checkout.coupon';

    /** Khách đã tự chọn / tự bỏ mã: hệ thống không tự đổi sang mã tốt nhất nữa (tới khi đặt xong đơn). */
    private const CHOICE_KEY = 'checkout.coupon_manual';

    private const TOKEN_KEY = 'checkout.token';

    /** Tỉnh nhận hàng gửi kèm khi đổi tỉnh / áp / bỏ mã (tính phí ship theo vùng). */
    private const PROVINCE_RULE = ['nullable', 'string', 'max:100'];

    public function __construct(private CartService $cart, private PricingService $pricing) {}

    public function form(Request $request): RedirectResponse|View
    {
        foreach ($this->cart->reconcile() as $notice) {
            session()->now('warning', $notice);
        }
        if ($this->cart->isEmpty()) {
            return redirect()->route('cart.index')->with('error', 'Giỏ hàng đang trống!');
        }

        $user = $request->user()->load('tier');
        // Phí ship theo vùng: tính theo tỉnh đang điền sẵn (vừa nhập lỗi / địa chỉ mặc định); đổi tỉnh thì JS gọi shippingQuote
        $addresses = $user->addresses()->get();
        $default = $addresses->firstWhere('is_default', true) ?? $addresses->first();
        try {
            $summary = $this->summary($user, old('province', $default?->province));
        } catch (BusinessException $e) {
            return redirect()->route('cart.index')->with('error', $e->getMessage());
        }
        foreach (['success' => $summary['notice'], 'error' => $summary['error']] as $type => $message) {
            if ($message !== null) {
                session()->now($type, $message);
            }
        }

        if (! session()->has(self::TOKEN_KEY)) {
            session([self::TOKEN_KEY => (string) Str::uuid()]);
        }

        return view('checkout.form', $summary['view'] + [
            'addresses' => $addresses,
            'methods' => PaymentMethod::available(),
            'token' => session(self::TOKEN_KEY),
        ]);
    }

    /**
     * Trang đặt hàng đổi tỉnh nhận hàng -> tính lại phí ship, danh sách voucher và tổng (01/12: khách chưa tự chọn mã thì
     * tự đổi sang mã tốt nhất theo phí ship mới, giống lúc mở trang). Không ghi DB, chỉ ghi mã đang dùng vào session.
     * JS thay khung tóm tắt đơn + expected_total; không có JS thì lúc đặt hàng server vẫn tính lại và báo "giá đã thay đổi" nếu khác.
     */
    public function shippingQuote(Request $request): JsonResponse
    {
        $province = $request->validate(['province' => self::PROVINCE_RULE])['province'] ?? null;

        return $this->summaryJson($request, $province);
    }

    public function applyCoupon(Request $request): RedirectResponse|JsonResponse
    {
        $data = $request->validate(['coupon_code' => ['required', 'string', 'max:40'], 'province' => self::PROVINCE_RULE]);
        try {
            $quote = $this->pricing->quoteCart($request->user(), $this->cart->items(), $data['coupon_code'], $data['province'] ?? null);
        } catch (BusinessException $e) {
            return $request->expectsJson() ? response()->json(['message' => $e->getMessage()], 422) : back()->with('error', $e->getMessage())->withInput();
        }
        if ($quote->coupon === null) {                                // mã không cộng dồn, ưu đãi hạng lợi hơn
            $message = $quote->notices[0] ?? 'Mã không được áp dụng.';

            return $request->expectsJson() ? response()->json(['message' => $message], 422) : back()->with('warning', $message);
        }
        session([self::COUPON_KEY => $quote->coupon->code, self::CHOICE_KEY => true]);
        $message = "Đã áp dụng mã {$quote->coupon->code}: giảm ".Format::money($quote->couponBenefit()).'.';

        // Trang thanh toán có JS: đổi mã tại chỗ, không tải lại trang (không mất địa chỉ khách đang gõ)
        return $request->expectsJson() ? $this->summaryJson($request, $data['province'] ?? null, $message) : back()->with('success', $message);
    }

    public function removeCoupon(Request $request): RedirectResponse|JsonResponse
    {
        session()->forget(self::COUPON_KEY);
        session([self::CHOICE_KEY => true]);                        // khách tự bỏ mã: không tự áp lại
        if (! $request->expectsJson()) {
            return back()->with('success', 'Đã bỏ mã giảm giá.');
        }
        $province = $request->validate(['province' => self::PROVINCE_RULE])['province'] ?? null;

        return $this->summaryJson($request, $province, 'Đã bỏ mã giảm giá.');
    }

    /**
     * Báo giá + danh sách voucher cho tỉnh $province. Khách chưa tự chọn / tự bỏ mã: tự áp mã tốt nhất (ghi session).
     * Mã đang dùng hết hiệu lực: gỡ mã, báo lỗi. Ném BusinessException khi giỏ không đặt được (giỏ trống, cây ngừng bán...).
     *
     * @return array{view: array<string, mixed>, notice: string|null, error: string|null}
     */
    private function summary(User $user, ?string $province): array
    {
        $user->loadMissing('tier');
        $couponCode = session(self::COUPON_KEY);
        $offers = null;
        $notice = $error = null;
        try {
            // Danh sách voucher (mã của khách + mã chung hiện cho khách) và mã tốt nhất cho đơn này (30/11)
            $offers = $this->pricing->couponOffers($user, $this->cart->items(), $province);
            if (! session(self::CHOICE_KEY) && ($offers['best']?->coupon->code) !== $couponCode) {
                $previous = $couponCode;
                $couponCode = $offers['best']?->coupon->code;                  // chưa tự chọn: tự áp mã tốt nhất
                $couponCode === null ? session()->forget(self::COUPON_KEY) : session([self::COUPON_KEY => $couponCode]);
                $notice = match (true) {
                    $offers['best'] !== null => "Đã tự áp mã tốt nhất {$couponCode}: tiết kiệm thêm ".Format::money($offers['best']->saving).'. Bạn có thể đổi mã khác.',
                    $previous !== null => "Mã {$previous} không còn lợi cho đơn này nên đã được bỏ.",
                    default => null,
                };
            }
            $match = collect($offers['offers'])->first(fn ($o) => $o->usable() && $o->coupon->code === $couponCode);
            $quote = match (true) {
                $couponCode === null => $offers['base'],
                $match !== null => $match->quote,
                default => $this->pricing->quoteCart($user, $this->cart->items(), $couponCode, $province),   // mã gõ tay không có trong danh sách
            };
        } catch (CouponNotApplicableException $e) {
            session()->forget(self::COUPON_KEY);                     // mã hết hiệu lực -> bỏ mã, báo khách
            $error = $e->getMessage().' Mã đã được gỡ khỏi đơn.';
            $quote = $offers !== null ? $offers['base'] : $this->pricing->quoteCart($user, $this->cart->items(), null, $province);
        }

        return ['notice' => $notice, 'error' => $error, 'view' => [
            'quote' => $quote,
            'user' => $user,
            'nextTier' => $user->tier->next(),
            'offers' => $offers !== null ? $offers['offers'] : [],
            'autoCoupon' => ! session(self::CHOICE_KEY),
        ]];
    }

    /** Khung tóm tắt đơn (báo giá + voucher) dạng JSON cho JS của trang đặt hàng. */
    private function summaryJson(Request $request, ?string $province, ?string $message = null): JsonResponse
    {
        try {
            $summary = $this->summary($request->user(), $province);
        } catch (BusinessException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        /** @var Quote $quote */
        $quote = $summary['view']['quote'];

        return response()->json([
            'shipping_fee' => $quote->shippingFee, 'shipping_discount' => $quote->shippingDiscount, 'total' => $quote->total(),
            'shipping_fee_text' => $quote->shippingFee > 0 ? Format::money($quote->shippingFee) : 'Miễn phí',
            'total_text' => Format::money($quote->total()),
            'coupon' => $quote->coupon?->code,
            'summary_html' => view('checkout._summary', $summary['view'])->render(),
            'messages' => array_values(array_filter([
                $message !== null ? ['type' => 'success', 'text' => $message] : null,
                $summary['notice'] !== null ? ['type' => 'success', 'text' => $summary['notice']] : null,
                $summary['error'] !== null ? ['type' => 'error', 'text' => $summary['error']] : null,
            ])),
        ]);
    }

    public function store(PlaceOrderRequest $request, OrderService $orders, PaymentService $payments, AddressService $addresses): RedirectResponse
    {
        if ($this->cart->isEmpty()) {
            return redirect()->route('cart.index')->with('error', 'Giỏ hàng đang trống!');
        }
        $user = $request->user();

        try {
            $order = $orders->place($user, $request->toData($this->cart->items(), session(self::COUPON_KEY)));
        } catch (PriceChangedException $e) {
            return redirect()->route('checkout.form')->with('error', $e->getMessage())->withInput();
        } catch (CouponNotApplicableException $e) {
            session()->forget(self::COUPON_KEY);

            return redirect()->route('checkout.form')->with('error', $e->getMessage().' Mã đã được gỡ, vui lòng kiểm tra lại đơn.')->withInput();
        } catch (BusinessException $e) {
            return redirect()->route('checkout.form')->with('error', $e->getMessage())->withInput();
        }

        $isNew = $order->wasRecentlyCreated;
        $this->cart->clear();
        session()->forget([self::COUPON_KEY, self::CHOICE_KEY, self::TOKEN_KEY]);

        if ($isNew) {
            if ($request->boolean('save_address') || ! $user->addresses()->exists()) {
                $addresses->rememberFromOrder($user->id,
                    $request->safe()->only(['recipient_name', 'phone', 'province', 'district', 'ward', 'address_line']));
            }
            Notifier::send($user, new OrderReceived($order));        // sau commit, qua hàng đợi; lỗi gửi mail không làm hỏng đơn
        }

        if ($order->status === OrderStatus::PendingPayment && $order->payment_method === PaymentMethod::Vnpay) {
            try {
                return redirect()->away($payments->checkoutUrl($order, route('payment.vnpay.return'), (string) $request->ip()));
            } catch (BusinessException $e) {
                return redirect()->route('orders.show', $order)->with('error', $e->getMessage());
            }
        }

        return redirect()->route('orders.show', $order)->with('success', "Đặt hàng thành công! Mã đơn: {$order->code}.");
    }
}
