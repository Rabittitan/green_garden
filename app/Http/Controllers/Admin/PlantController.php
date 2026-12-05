<?php

namespace App\Http\Controllers\Admin;

use App\Enums\FlashSaleStatus;
use App\Enums\GoodsReceiptStatus;
use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\FlashSaleItem;
use App\Models\GoodsReceiptItem;
use App\Models\Plant;
use App\Services\PlantService;
use App\Support\Format;
use App\Support\Search;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

/**
 * CRUD cây. Tồn kho / giá vốn KHÔNG sửa ở đây:
 *  - lúc thêm cây: nhập tồn đầu kỳ + giá vốn -> bút toán 'opening'
 *  - sau đó: dùng màn hình Kho (kiểm kê, hư hỏng) hoặc phiếu nhập hàng
 * Phân quyền (chủ shop, 01/12): chỉ quản trị viên thêm cây, xóa cây và sửa giá bán, phí ship, mã SKU, bật / tắt bán, ngưỡng tồn
 * (PlantService::ADMIN_ONLY); nhân viên nhóm Cây cảnh chỉ sửa thông tin mô tả (tên, danh mục, ảnh, mô tả, chăm sóc...).
 */
class PlantController extends Controller
{
    /**
     * @return array<string, mixed>
     */
    private function rules(?Plant $plant = null): array
    {
        return [
            'category_id' => ['required', 'exists:categories,id'],
            'name' => ['required', 'string', 'max:150'],
            'sku' => ['nullable', 'string', 'max:50', 'alpha_dash', Rule::unique('plants', 'sku')->ignore($plant?->id)],
            'price' => ['required', 'integer', 'min:1'],
            // Ngưỡng nhập thêm: chỉ quản trị viên đặt (30/11); nhân viên gửi lên cũng bị bỏ qua ở PlantService
            'reorder_point' => [auth()->user()?->isAdmin() ? 'required' : 'nullable', 'integer', 'min:0', 'max:100000'],
            'light' => ['required', Rule::in(array_keys(Plant::LIGHTS))],
            'element' => ['required', Rule::in(array_keys(Plant::ELEMENTS))],
            'image' => ['nullable', 'url', 'max:500'],
            'description' => ['nullable', 'string'],
            'height' => ['nullable', 'string', 'max:60'],
            'pot_size' => ['nullable', 'string', 'max:80'],
            'ship_base_fee' => ['required', 'integer', 'min:1', 'max:10000000'],
            'ship_extra_fee' => ['required', 'integer', 'min:0', 'lte:ship_base_fee'],
            'growth_rate' => ['nullable', Rule::in(array_keys(Plant::GROWTH_RATES))],
            'watering' => ['nullable', 'string', 'max:100'],
            'growth_info' => ['nullable', 'string', 'max:5000'],
            'care_guide' => ['nullable', 'string', 'max:5000'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }

    public function index(Request $request): View
    {
        $unprofitable = $request->user()?->isAdmin() && $request->query('bien-ln') === 'lo';
        $q = Search::clean($request->query('q'));
        $plants = Plant::withTrashed()->with('category')
            ->when($q !== '', fn ($b) => $b->where(fn ($w) => $w->where('name', 'like', Search::contains($q))
                ->orWhere('sku', 'like', Search::contains($q))))
            ->when($unprofitable, fn ($b) => $b->whereNull('deleted_at')->where('is_active', true)->where('cost_price', '>', 0)->whereColumn('price', '<=', 'cost_price'))
            ->orderByRaw('deleted_at IS NOT NULL')->latest('id')->paginate(15)->withQueryString();

        return view('admin.plants.index', ['plants' => $plants, 'unprofitable' => $unprofitable]);
    }

    public function create(): View
    {
        return view('admin.plants.create', ['categories' => Category::orderBy('sort_order')->get()]);
    }

    public function store(Request $request, PlantService $plants): RedirectResponse
    {
        $data = $request->validate($this->rules() + [
            'opening_stock' => ['required', 'integer', 'min:0'],
            'cost_price' => ['required', 'integer', 'min:0'],
        ], [], ['opening_stock' => 'tồn đầu kỳ', 'cost_price' => 'giá vốn']);
        try {
            $plants->create(Arr::except($data, ['opening_stock', 'cost_price', 'is_active']), (int) $data['opening_stock'], (int) $data['cost_price'],
                $request->boolean('is_active', true), $request->user()->id);
        } catch (BusinessException $e) {
            return back()->with('error', $e->getMessage())->withInput();
        }

        return redirect()->route('admin.plants.index')->with('success', 'Đã thêm cây mới!');
    }

    public function edit(Plant $plant): View
    {
        // 5 lần nhập gần nhất của cây (phiếu đã nhập kho): để thấy giá nhập lên xuống thế nào so với giá vốn bình quân
        $recentReceipts = GoodsReceiptItem::with('receipt.supplier')->where('plant_id', $plant->id)
            ->whereHas('receipt', fn ($q) => $q->where('status', GoodsReceiptStatus::Completed->value))
            ->latest('id')->take(5)->get();

        return view('admin.plants.edit', ['plant' => $plant, 'categories' => Category::orderBy('sort_order')->get(), 'recentReceipts' => $recentReceipts]);
    }

    public function update(Request $request, Plant $plant, PlantService $plants): RedirectResponse
    {
        $isAdmin = $request->user()->isAdmin();
        // Nhân viên: chỉ kiểm / nhận các ô mô tả; form của họ hiện giá, phí ship, SKU, bật / tắt bán ở dạng chỉ đọc
        $data = $request->validate($isAdmin ? $this->rules($plant) : Arr::except($this->rules($plant), PlantService::ADMIN_ONLY));
        if ($isAdmin) {
            $data['sku'] = ($data['sku'] ?? null) ?: $plant->sku;
            $data['is_active'] = $request->boolean('is_active');
        }
        $plants->update($plant, $data, $request->user());               // stock / cost_price không có trong $data

        // Cây đang / sắp có flash sale đã duyệt mà giá mới không còn cao hơn giá sale: đợt sale đó thôi tác dụng với cây này
        $outpriced = FlashSaleItem::with('sale')->where('plant_id', $plant->id)->where('sale_price', '>=', $plant->price)
            ->whereHas('sale', fn ($q) => $q->where('status', FlashSaleStatus::Approved->value)->where('ends_at', '>', now()))->get();
        $redirect = redirect()->route('admin.plants.index')->with('success', 'Đã cập nhật cây!');

        return $outpriced->isEmpty() ? $redirect : $redirect->with('warning', 'Lưu ý: giá mới '.Format::money($plant->price)
            .' không cao hơn giá flash sale ('.$outpriced->map(fn ($i) => "\"{$i->sale->name}\" ".Format::money($i->sale_price))->implode(', ')
            .'). Khách sẽ trả giá thường; đợt sale không áp cho cây này nữa.');
    }

    /** Xóa mềm: đơn cũ, sổ kho, đánh giá vẫn giữ nguyên tham chiếu. */
    public function destroy(Request $request, Plant $plant, PlantService $plants): RedirectResponse
    {
        try {
            $plants->delete($plant, $request->user());
        } catch (BusinessException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', "Đã ngừng bán và ẩn cây \"{$plant->name}\".");
    }
}
