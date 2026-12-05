<?php

namespace App\Http\Controllers\Admin;

use App\Enums\PlantUnitStatus;
use App\Enums\StockCountStatus;
use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\StockCount;
use App\Services\StockCountService;
use App\Support\Search;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Phiếu kiểm kê (chỉ quản trị viên): lập phiếu, quét mã từng chậu, xem báo cáo chênh lệch, chốt để điều chỉnh kho. */
class StockCountController extends Controller
{
    public function __construct(private StockCountService $counts) {}

    public function index(Request $request): View
    {
        $q = Search::clean($request->query('q'));                           // 01/12: tìm theo mã phiếu / ghi chú
        $status = StockCountStatus::tryFrom((string) $request->query('status'))?->value;

        return view('admin.stock-counts.index', [
            'counts' => StockCount::with(['creator', 'category'])->withCount('items')
                ->when($status, fn ($w) => $w->where('status', $status))
                ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('code', 'like', Search::contains($q))->orWhere('note', 'like', Search::contains($q))))
                ->latest('id')->paginate(20)->withQueryString(),
            'categories' => Category::orderBy('sort_order')->get(['id', 'name']),
            'status' => $status,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(['category_id' => ['nullable', 'exists:categories,id'], 'note' => ['nullable', 'string', 'max:255']]);
        try {
            $count = $this->counts->create($request->user(), $data['category_id'] ?? null, $data['note'] ?? null);
        } catch (BusinessException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('admin.stock-counts.show', $count)->with('success', "Đã lập phiếu {$count->code}. Quét tem từng chậu trên kệ; quét xong thì báo quản trị viên chốt phiếu.");
    }

    public function show(StockCount $stockCount): View
    {
        $stockCount->load(['items' => fn ($q) => $q->with('plant')->orderBy('id'), 'creator', 'completer', 'category']);

        $preview = $stockCount->status === StockCountStatus::Draft ? $this->counts->preview($stockCount) : [];

        return view('admin.stock-counts.show', [
            'count' => $stockCount,
            'preview' => $preview,
            'shortfalls' => $preview === [] ? [] : $this->counts->previewShortfalls($stockCount, $preview),
            'secondAdmin' => $preview === [] ? null : $this->counts->previewSecondAdmin($stockCount, $preview),
        ]);
    }

    /** Lưu ghi chú từng dòng (NV kho / quản trị viên). Số đếm lấy từ các lần quét, không gõ tay. */
    public function update(Request $request, StockCount $stockCount): RedirectResponse
    {
        $data = $request->validate(['notes' => ['nullable', 'array'], 'notes.*' => ['nullable', 'string', 'max:255']]);
        try {
            $this->counts->saveNotes($stockCount, $request->user(), array_map(fn ($n) => $n === null ? null : (string) $n, $data['notes'] ?? []));
        } catch (BusinessException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('admin.stock-counts.show', $stockCount)->with('success', 'Đã lưu ghi chú.');
    }

    /** Chốt phiếu (chỉ quản trị viên, route admin:admin): lưu ghi chú đang sửa rồi chốt. */
    public function complete(Request $request, StockCount $stockCount): RedirectResponse
    {
        $data = $request->validate(['notes' => ['nullable', 'array'], 'notes.*' => ['nullable', 'string', 'max:255']]);
        try {
            $this->counts->saveNotes($stockCount, $request->user(), array_map(fn ($n) => $n === null ? null : (string) $n, $data['notes'] ?? []));
            $this->counts->complete($stockCount, $request->user());
        } catch (BusinessException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('admin.stock-counts.show', $stockCount)->with('success', 'Đã chốt phiếu: chậu không thấy đã ghi thất lạc, chậu tìm lại đã về kho.');
    }

    /** Quét 1 chậu (gọi từ trang phiếu sau mỗi lần quét). */
    public function scan(Request $request, StockCount $stockCount): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:20'], 'remove' => ['nullable', 'boolean']]);
        try {
            if ($request->boolean('remove')) {
                $this->counts->unscan($stockCount, $request->user(), $data['code']);

                return response()->json(['ok' => true, 'removed' => true]);
            }
            ['unit' => $unit, 'item' => $item] = $this->counts->scan($stockCount, $request->user(), $data['code']);
        } catch (BusinessException $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json(['ok' => true, 'item' => $item->id, 'code' => $unit->code, 'display' => $unit->displayCode(), 'plant_name' => $unit->plant->name,
            'found' => $unit->status === PlantUnitStatus::Lost]);
    }

    public function cancel(Request $request, StockCount $stockCount): RedirectResponse
    {
        try {
            $this->counts->cancel($stockCount, $request->user());
        } catch (BusinessException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('admin.stock-counts.index')->with('success', 'Đã hủy phiếu kiểm kê (kho không thay đổi).');
    }
}
