<?php

namespace App\Http\Controllers\Admin;

use App\Enums\CouponType;
use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\CouponGiftRule;
use App\Models\Order;
use App\Models\User;
use App\Services\CouponGiftService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/** Quà tặng khi mua (chỉ quản trị viên): luật tặng mã tự động + tặng tay 1 mã cho 1 khách. */
class CouponGiftRuleController extends Controller
{
    public function index(): View
    {
        return view('admin.coupon-gifts.index', ['rules' => CouponGiftRule::withCount('coupons')->latest('id')->get()]);
    }

    public function create(): View
    {
        return view('admin.coupon-gifts.create', ['rule' => new CouponGiftRule(['type' => 'fixed', 'valid_days' => 30, 'is_active' => true])]);
    }

    public function store(Request $request, CouponGiftService $gifts): RedirectResponse
    {
        $gifts->saveRule(null, $this->validated($request, true), $request->user());

        return redirect()->route('admin.coupon-gifts.index')->with('success', 'Đã tạo luật tặng mã. Chỉ áp cho đơn hoàn thành từ bây giờ.');
    }

    public function edit(CouponGiftRule $rule): View
    {
        return view('admin.coupon-gifts.edit', compact('rule'));
    }

    public function update(Request $request, CouponGiftRule $rule, CouponGiftService $gifts): RedirectResponse
    {
        $gifts->saveRule($rule, $this->validated($request, true), $request->user());

        return redirect()->route('admin.coupon-gifts.index')->with('success', 'Đã cập nhật luật tặng mã (mã đã tặng trước đó giữ nguyên).');
    }

    /** Tặng tay 1 mã cho 1 khách (từ trang chi tiết khách hàng, chỉ quản trị viên). */
    public function giftToCustomer(Request $request, User $user, CouponGiftService $gifts): RedirectResponse
    {
        $data = $this->validated($request, false);
        try {
            $coupon = $gifts->giftManually($user, $data, $request->user(), $request->input('reason'));
        } catch (BusinessException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', "Đã tặng mã {$coupon->code} cho {$user->name} (đã gửi email báo khách).");
    }

    /** NV bán hàng / quản trị viên tặng mã cho khách của đơn (trang chi tiết đơn, 30/11): nhân viên có hạn mức (config/shop.php). */
    public function giftFromOrder(Request $request, Order $order, CouponGiftService $gifts): RedirectResponse
    {
        $data = $this->validated($request, false);
        $reason = $request->validate(['reason' => [$request->user()->isAdmin() ? 'nullable' : 'required', 'string', 'max:255']], [], ['reason' => 'lý do'])['reason'] ?? null;
        try {
            $coupon = $gifts->giftManually($order->user, $data, $request->user(), $reason, $order);
        } catch (BusinessException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return back()->with('success', "Đã tặng mã {$coupon->code} cho {$order->user->name} (đã gửi email báo khách).");
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $isRule): array
    {
        $rules = [
            'name' => ['required', 'string', 'max:150'],
            'type' => ['required', Rule::enum(CouponType::class)],
            'value' => ['nullable', 'integer', 'min:0'],
            'max_discount_amount' => ['nullable', 'integer', 'min:1'],
            'min_order_amount' => ['nullable', 'integer', 'min:0'],
            'valid_days' => ['required', 'integer', 'between:1,365'],
        ];
        if ($isRule) {
            $rules['min_order_total'] = ['required', 'integer', 'min:0'];
        }
        $v = validator($request->all(), $rules, [], ['name' => 'tên', 'type' => 'loại', 'value' => 'giá trị', 'valid_days' => 'số ngày hạn dùng',
            'min_order_total' => 'tiền hàng thực trả tối thiểu', 'min_order_amount' => 'đơn tối thiểu khi dùng mã', 'max_discount_amount' => 'giảm tối đa']);
        $v->after(function (Validator $v) use ($request) {
            $value = (int) $request->input('value');
            match ($request->input('type')) {
                'percent' => ($value < 1 || $value > 100) && $v->errors()->add('value', 'Giảm theo % phải từ 1 đến 100.'),
                'fixed' => $value < 1 && $v->errors()->add('value', 'Số tiền giảm phải lớn hơn 0.'),
                default => null,
            };
        });
        $data = $v->validate();
        $data['value'] = $data['type'] === 'free_shipping' ? 0 : (int) ($data['value'] ?? 0);
        $data['min_order_amount'] = (int) ($data['min_order_amount'] ?? 0);
        $data['max_discount_amount'] = $data['type'] === 'percent' ? ($data['max_discount_amount'] ?? null) : null;
        if ($isRule) {
            $data['is_active'] = $request->boolean('is_active');
        }

        return $data;
    }
}
