<?php

namespace App\Http\Controllers\Admin;

use App\Enums\CouponScope;
use App\Enums\CouponType;
use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Coupon;
use App\Models\MembershipTier;
use App\Models\Plant;
use App\Services\CouponService;
use App\Support\Search;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/** Mã giảm giá. Mã đã có người dùng thì KHÓA code / loại / giá trị / phạm vi (chỉ đổi thời hạn, lượt, bật tắt). */
class CouponController extends Controller
{
    /** Trạng thái lọc trên danh sách (30/11): đang chạy / sắp chạy / hết hạn hoặc hết lượt / đang tắt / đã xóa. */
    public const FILTERS = ['dang-chay' => 'Đang chạy', 'sap-chay' => 'Sắp chạy', 'het-han' => 'Hết hạn / hết lượt', 'tat' => 'Đang tắt', 'da-xoa' => 'Đã xóa'];

    public function index(Request $request): View
    {
        // Mã tặng riêng (ví khách) để ở tab riêng cho danh sách mã chung không bị lấp
        $gifted = $request->query('loai') === 'tang';
        $filter = array_key_exists((string) $request->query('trang-thai'), self::FILTERS) ? (string) $request->query('trang-thai') : null;
        $q = Search::clean($request->query('q'));
        $now = now();
        $coupons = Coupon::withTrashed()->with(['minTier', 'owner', 'creator'])
            ->when($gifted, fn ($w) => $w->whereNotNull('owner_user_id'), fn ($w) => $w->whereNull('owner_user_id'))
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('code', 'like', Search::contains($q))->orWhere('name', 'like', Search::contains($q))))
            ->when($filter === 'da-xoa', fn ($w) => $w->onlyTrashed(), fn ($w) => $filter === null ? $w : $w->whereNull('deleted_at'))
            ->when($filter === 'tat', fn ($w) => $w->where('is_active', false))
            ->when($filter === 'dang-chay', fn ($w) => $w->where('is_active', true)
                ->where(fn ($x) => $x->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
                ->where(fn ($x) => $x->whereNull('ends_at')->orWhere('ends_at', '>', $now))
                ->where(fn ($x) => $x->whereNull('usage_limit')->orWhereColumn('used_count', '<', 'usage_limit')))
            ->when($filter === 'sap-chay', fn ($w) => $w->where('is_active', true)->where('starts_at', '>', $now))
            ->when($filter === 'het-han', fn ($w) => $w->where('is_active', true)
                ->where(fn ($x) => $x->where('ends_at', '<=', $now)->orWhereColumn('used_count', '>=', 'usage_limit')))
            ->latest('id')->paginate(20)->withQueryString();

        return view('admin.coupons.index', compact('coupons', 'gifted', 'filter', 'q'));
    }

    /** Chi tiết mã: số lượt đã dùng, tổng tiền đã giảm, các đơn đã dùng (mới nhất trước). */
    public function show(Coupon $coupon): View
    {
        $coupon->load(['minTier', 'owner', 'creator', 'plants', 'categories']);
        $redemptions = $coupon->redemptions()->with(['order', 'user'])->latest('id')->paginate(20);
        $totals = $coupon->redemptions()->toBase()->selectRaw('status, COUNT(*) c, COALESCE(SUM(discount_amount), 0) s')->groupBy('status')->get()->keyBy('status');

        return view('admin.coupons.show', compact('coupon', 'redemptions', 'totals'));
    }

    /** Tạo mã mới; ?tu=<id mã> = nhân bản mã đó (mã mới để trống, tên "… (bản sao)", tắt sẵn để kiểm lại rồi bật). */
    public function create(Request $request): View
    {
        $from = $request->filled('tu') ? Coupon::withTrashed()->with(['plants', 'categories'])->find($request->integer('tu')) : null;
        if ($from !== null && $from->owner_user_id === null) {
            $copy = $from->replicate(['code', 'used_count', 'created_by', 'owner_user_id', 'gift_rule_id', 'source_order_id', 'deleted_at']);
            $copy->code = '';
            $copy->name = mb_substr($from->name.' (bản sao)', 0, 150);
            $copy->is_active = false;
            $copy->setRelation('plants', $from->plants);
            $copy->setRelation('categories', $from->categories);

            return view('admin.coupons.create', $this->formData($copy) + ['copiedFrom' => $from]);
        }

        return view('admin.coupons.create', $this->formData(new Coupon(['type' => 'percent', 'scope' => 'order', 'usage_limit_per_user' => 1, 'combinable_with_tier' => true, 'is_active' => true])));
    }

    /** Bật / tắt nhanh từ danh sách. */
    public function toggle(Coupon $coupon, CouponService $coupons): RedirectResponse
    {
        $c = $coupons->toggle($coupon);

        return back()->with('success', "Đã {$this->onOff($c->is_active)} mã {$c->code}.");
    }

    private function onOff(bool $on): string
    {
        return $on ? 'bật' : 'tắt';
    }

    public function store(Request $request, CouponService $coupons): RedirectResponse
    {
        $data = $this->validated($request, null);
        $coupons->create($data['attrs'], $data['plant_ids'], $data['category_ids'], $request->user());

        return redirect()->route('admin.coupons.index')->with('success', 'Đã tạo mã giảm giá.');
    }

    public function edit(Coupon $coupon): View
    {
        return view('admin.coupons.edit', $this->formData($coupon->load(['plants', 'categories'])));
    }

    public function update(Request $request, Coupon $coupon, CouponService $coupons): RedirectResponse
    {
        $data = $this->validated($request, $coupon);
        try {
            $coupons->update($coupon, $data['attrs'], $data['plant_ids'], $data['category_ids']);
        } catch (BusinessException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('admin.coupons.index')->with('success', 'Đã cập nhật mã giảm giá.');
    }

    /** Xóa mềm: đơn cũ vẫn tham chiếu được; code không được tái sử dụng. */
    public function destroy(Coupon $coupon, CouponService $coupons): RedirectResponse
    {
        $coupons->delete($coupon);

        return back()->with('success', "Đã xóa mã {$coupon->code}.");
    }

    /**
     * @return array<string, mixed>
     */
    private function formData(Coupon $coupon): array
    {
        return [
            'coupon' => $coupon,
            'tiers' => MembershipTier::ordered()->get(),
            'plants' => Plant::active()->orderBy('name')->get(['id', 'name', 'sku']),
            'categories' => Category::orderBy('sort_order')->get(['id', 'name']),
        ];
    }

    /**
     * @return array{attrs: array<string, mixed>, plant_ids: array<int, int>, category_ids: array<int, int>}
     */
    private function validated(Request $request, ?Coupon $coupon): array
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:40', 'alpha_dash', Rule::unique('coupons', 'code')->ignore($coupon?->id)],
            'name' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:1000'],
            'type' => ['required', Rule::enum(CouponType::class)],
            'value' => ['required', 'integer', 'min:0'],
            'max_discount_amount' => ['nullable', 'integer', 'min:1'],
            'min_order_amount' => ['required', 'integer', 'min:0'],
            'scope' => ['required', Rule::enum(CouponScope::class)],
            'min_tier_id' => ['nullable', 'exists:membership_tiers,id'],
            'usage_limit' => ['nullable', 'integer', 'min:'.max(1, $coupon->used_count ?? 1)],
            'usage_limit_per_user' => ['required', 'integer', 'min:1'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after:starts_at'],
            'plant_ids' => ['array'], 'plant_ids.*' => ['integer', 'exists:plants,id'],
            'category_ids' => ['array'], 'category_ids.*' => ['integer', 'exists:categories,id'],
        ], [
            'usage_limit.min' => 'Tổng lượt không được nhỏ hơn số lượt đã dùng.',
        ], ['code' => 'mã', 'value' => 'giá trị', 'ends_at' => 'ngày kết thúc']);

        // Ràng buộc chéo (khớp CHECK trong DB, báo lỗi đẹp thay vì lỗi SQL)
        $v = validator($data, []);
        $locked = $coupon?->isLocked() ?? false;
        $v->after(function (Validator $v) use ($data, $locked) {
            match ($data['type']) {
                'percent' => ($data['value'] < 1 || $data['value'] > 100) && $v->errors()->add('value', 'Giảm theo % phải từ 1 đến 100.'),
                'fixed' => $data['value'] < 1 && $v->errors()->add('value', 'Số tiền giảm phải lớn hơn 0.'),
                'free_shipping' => $data['scope'] !== 'order' && $v->errors()->add('scope', 'Mã miễn phí ship chỉ áp cho cả đơn.'),
                default => null,
            };
            if ($locked) {
                return;                                                     // phạm vi đã khóa, giữ nguyên danh sách cũ
            }
            if ($data['scope'] === 'plants' && empty($data['plant_ids'])) {
                $v->errors()->add('plant_ids', 'Chọn ít nhất 1 cây.');
            }
            if ($data['scope'] === 'categories' && empty($data['category_ids'])) {
                $v->errors()->add('category_ids', 'Chọn ít nhất 1 danh mục.');
            }
        });
        $v->validate();

        $attrs = Arr::except($data, ['plant_ids', 'category_ids']);
        $attrs['value'] = $data['type'] === 'free_shipping' ? 0 : (int) $data['value'];
        $attrs['combinable_with_tier'] = $request->boolean('combinable_with_tier');
        $attrs['first_order_only'] = $request->boolean('first_order_only');
        $attrs['is_active'] = $request->boolean('is_active');
        $attrs['is_public'] = $request->boolean('is_public');

        return [
            'attrs' => $attrs,
            'plant_ids' => $data['scope'] === 'plants' ? ($data['plant_ids'] ?? []) : [],
            'category_ids' => $data['scope'] === 'categories' ? ($data['category_ids'] ?? []) : [],
        ];
    }
}
