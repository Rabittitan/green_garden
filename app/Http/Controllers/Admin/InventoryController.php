<?php

namespace App\Http\Controllers\Admin;

use App\Enums\PlantUnitStatus;
use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Plant;
use App\Services\PlantService;
use App\Support\Search;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Kho: tồn hiện tại, sổ kho từng cây. Hàng lỗi: phiếu báo lỗi (DefectReportController). Kiểm kê: phiếu kiểm kê (StockCountController). */
class InventoryController extends Controller
{
    /** Bộ lọc trang Kho (30/11): tình trạng tồn, đang bán, sắp xếp. */
    public const STOCK_STATES = ['het-hang' => 'Hết hàng', 'duoi-nguong' => 'Dưới ngưỡng', 'con-hang' => 'Còn hàng (trên ngưỡng)'];

    public const SALE_STATES = ['dang-ban' => 'Đang bán', 'ngung-ban' => 'Ngừng bán'];

    public const SORTS = ['can-nhap' => 'Cần nhập trước', 'ton-it' => 'Tồn ít trước', 'ton-nhieu' => 'Tồn nhiều trước', 'ten' => 'Tên A–Z',
        'gia-tri' => 'Giá trị tồn cao trước'];

    public function index(Request $request): View
    {
        $q = Search::clean($request->query('q'));
        $f = [
            'q' => $q,
            'category' => $request->integer('category') ?: null,
            'state' => $request->boolean('low') ? 'duoi-nguong' : $this->pick($request, 'tinh-trang', self::STOCK_STATES),
            'sale' => $this->pick($request, 'ban', self::SALE_STATES),
            'sort' => $this->pick($request, 'sap-xep', self::SORTS) ?? 'can-nhap',
        ];
        $plants = Plant::with('category')
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('name', 'like', Search::contains($q))->orWhere('sku', 'like', Search::contains($q))))
            ->when($f['category'], fn ($w, $id) => $w->where('category_id', $id))
            ->when($f['state'] === 'het-hang', fn ($w) => $w->where('stock', 0))
            ->when($f['state'] === 'duoi-nguong', fn ($w) => $w->needsReorder())
            ->when($f['state'] === 'con-hang', fn ($w) => $w->whereColumn('stock', '>', 'reorder_point'))
            ->when($f['sale'] === 'dang-ban', fn ($w) => $w->where('is_active', true))
            ->when($f['sale'] === 'ngung-ban', fn ($w) => $w->where('is_active', false))
            ->tap(fn ($w) => match ($f['sort']) {
                'ton-it' => $w->orderBy('stock')->orderBy('name'),
                'ton-nhieu' => $w->orderByDesc('stock')->orderBy('name'),
                'ten' => $w->orderBy('name'),
                'gia-tri' => $w->orderByRaw('stock * cost_price DESC')->orderBy('name'),
                default => $w->orderByRaw('stock <= reorder_point DESC')->orderBy('stock')->orderBy('name'),
            })
            ->paginate(20)->withQueryString();

        return view('admin.inventory.index', [
            'plants' => $plants, 'f' => $f, 'categories' => Category::orderBy('sort_order')->get(['id', 'name']),
        ]);
    }

    /**
     * Gợi ý khi gõ ở ô tìm trang Kho: tối đa 8 cây (kể cả ngừng bán) theo tên / SKU, kèm tồn và ngưỡng; bấm là mở sổ kho của cây.
     * Chỉ đọc.
     */
    public function suggest(Request $request): JsonResponse
    {
        $q = Search::clean($request->query('q'));
        $plants = $q === '' ? collect() : Plant::query()
            ->where(fn ($x) => $x->where('name', 'like', Search::contains($q))->orWhere('sku', 'like', Search::contains($q)))
            ->orderByRaw('name LIKE ? DESC', [Search::startsWith($q)])->orderBy('name')->limit(8)
            ->get(['id', 'name', 'sku', 'stock', 'reorder_point', 'is_active', 'image']);

        return response()->json([
            'items' => $plants->map(fn (Plant $p) => ['name' => $p->name, 'url' => route('admin.inventory.show', $p), 'image' => $p->image,
                'meta' => $p->sku.' · ngưỡng '.$p->reorder_point.($p->is_active ? '' : ' · ngừng bán'),
                'badge' => $p->stock <= $p->reorder_point ? ($p->stock === 0 ? 'Hết hàng' : 'Sắp hết') : null,
                'price' => 'Tồn '.$p->stock])->values(),
            'all_url' => route('admin.inventory.index', ['q' => $q]),
        ]);
    }

    /** @param array<string, string> $allowed */
    private function pick(Request $request, string $key, array $allowed): ?string
    {
        $v = (string) $request->query($key, '');

        return array_key_exists($v, $allowed) ? $v : null;
    }

    /** Quản trị viên lưu ngưỡng nhập thêm của các cây trên trang Kho. */
    public function thresholds(Request $request, PlantService $plants): RedirectResponse
    {
        $data = $request->validate(['thresholds' => ['required', 'array', 'max:200'], 'thresholds.*' => ['nullable', 'integer', 'min:0', 'max:100000']],
            [], ['thresholds' => 'ngưỡng', 'thresholds.*' => 'ngưỡng nhập thêm']);
        try {
            $n = $plants->updateThresholds($data['thresholds'], $request->user());
        } catch (BusinessException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $n > 0 ? "Đã lưu ngưỡng nhập thêm cho {$n} cây." : 'Ngưỡng không có gì thay đổi.');
    }

    public function show(Plant $plant): View
    {
        $movements = $plant->stockMovements()->with(['orderItem.order', 'goodsReceiptItem.receipt', 'defectItem', 'adjustmentItem', 'creator'])
            ->latest('id')->paginate(30);
        $unitsOnShelf = $plant->units()->where('status', PlantUnitStatus::InStock->value)->count();
        $unlabeled = $plant->units()->where('status', PlantUnitStatus::InStock->value)->whereNull('label_printed_at')->count();
        $reserved = \App\Services\InventoryService::reservedQuantities([$plant->id])[$plant->id] ?? 0;

        return view('admin.inventory.show', compact('plant', 'movements', 'unitsOnShelf', 'unlabeled', 'reserved'));
    }
}
