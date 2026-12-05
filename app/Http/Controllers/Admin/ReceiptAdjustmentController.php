<?php

namespace App\Http\Controllers\Admin;

use App\Enums\GoodsReceiptStatus;
use App\Enums\PlantUnitStatus;
use App\Enums\ReceiptAdjustmentKind;
use App\Enums\ReceiptAdjustmentStatus;
use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\GoodsReceipt;
use App\Models\PlantUnit;
use App\Models\ReceiptAdjustment;
use App\Models\Supplier;
use App\Services\ReceiptAdjustmentService;
use App\Support\Search;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Phiếu điều chỉnh nhập / trả hàng nhà cung cấp: nhân viên nhóm Nhập hàng lập từ một phiếu nhập đã nhập kho,
 * quản trị viên khác người lập duyệt / từ chối (nhóm admin:admin).
 */
class ReceiptAdjustmentController extends Controller
{
    public function __construct(private ReceiptAdjustmentService $adjustments) {}

    public function index(Request $request): RedirectResponse|View
    {
        if ($request->filled('receipt_code') && ! $request->user()->isAdmin()) {
            $code = strtoupper(trim((string) $request->query('receipt_code')));
            $target = GoodsReceipt::where('code', $code)->first();
            if (! $target) {
                return redirect()->route('admin.receipt-adjustments.index')
                    ->with('error', "Không tìm thấy phiếu nhập kho mang mã \"{$code}\".");
            }

            return redirect()->route('admin.receipt-adjustments.create', $target);
        }

        $status = ReceiptAdjustmentStatus::tryFrom((string) $request->query('status'))?->value;
        $q = Search::clean($request->query('q'));                           // mã phiếu điều chỉnh hoặc mã phiếu nhập
        $rows = ReceiptAdjustment::with(['receipt.supplier', 'creator'])
            ->withCount(['items as returns_count' => fn ($q) => $q->where('kind', ReceiptAdjustmentKind::Return->value),
                'items as excess_count' => fn ($q) => $q->where('kind', ReceiptAdjustmentKind::Excess->value),
                'items as prices_count' => fn ($q) => $q->where('kind', ReceiptAdjustmentKind::Price->value)])
            ->when($status, fn ($q) => $q->where('status', $status))
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('code', 'like', Search::contains($q))
                ->orWhereHas('receipt', fn ($r) => $r->where('code', 'like', Search::contains($q)))))
            ->latest('id')->paginate(20)->withQueryString();

        return view('admin.receipt-adjustments.index', [
            'adjustments' => $rows, 'status' => $status,
            'counts' => ReceiptAdjustment::selectRaw('status, COUNT(*) c')->groupBy('status')->pluck('c', 'status'),
            'completedReceipts' => $request->user()->isAdmin()
                ? collect()
                : GoodsReceipt::with('supplier')->where('status', GoodsReceiptStatus::Completed->value)->latest('id')->limit(50)->get(),
        ]);
    }

    public function create(Request $request, GoodsReceipt $goodsReceipt): RedirectResponse|View
    {
        if ($request->user()->isAdmin()) {                                   // shop có 1 quản trị viên: người duyệt khác người lập
            return redirect()->route('admin.goods-receipts.show', $goodsReceipt)->with('error', 'Quản trị viên chỉ duyệt phiếu điều chỉnh nhập. NV kho lập phiếu.');
        }
        if ($goodsReceipt->status !== GoodsReceiptStatus::Completed) {
            return redirect()->route('admin.goods-receipts.show', $goodsReceipt)->with('error', 'Chỉ điều chỉnh / trả NCC cho phiếu nhập đã nhập kho.');
        }
        $pending = $goodsReceipt->adjustments()->where('status', ReceiptAdjustmentStatus::Submitted->value)->first();
        if ($pending !== null) {
            return redirect()->route('admin.receipt-adjustments.show', $pending)
                ->with('warning', "Phiếu nhập {$goodsReceipt->code} đang có phiếu điều chỉnh {$pending->code} chờ duyệt.");
        }
        $goodsReceipt->load(['items.plant', 'supplier', 'purchaseRequest']);

        return view('admin.receipt-adjustments.create', [
            'receipt' => $goodsReceipt,
            'onShelf' => PlantUnit::whereIn('goods_receipt_item_id', $goodsReceipt->items->modelKeys())->where('status', PlantUnitStatus::InStock->value)
                ->selectRaw('goods_receipt_item_id, COUNT(*) c')->groupBy('goods_receipt_item_id')->pluck('c', 'goods_receipt_item_id'),
            'suppliers' => $goodsReceipt->purchase_request_id === null ? Supplier::orderBy('name')->get(['id', 'code', 'name']) : collect(),
        ]);
    }

    public function store(Request $request, GoodsReceipt $goodsReceipt): RedirectResponse
    {
        $data = $request->validate([
            'pots' => ['nullable', 'array', 'max:500'],
            'pots.*.kind' => ['required', Rule::in(array_map(fn (ReceiptAdjustmentKind $k) => $k->value, ReceiptAdjustmentKind::perPot()))],
            'pots.*.note' => ['nullable', 'string', 'max:255'],
            'prices' => ['nullable', 'array', 'max:200'],
            'prices.*' => ['nullable', 'integer', 'min:1'],
            'supplier_id' => ['nullable', 'integer', 'exists:suppliers,id'],
            'reason' => ['required', 'string', 'max:1000'],
        ], [], ['pots' => 'chậu', 'pots.*.kind' => 'loại điều chỉnh', 'prices.*' => 'giá nhập đúng', 'supplier_id' => 'nhà cung cấp', 'reason' => 'lý do']);
        try {
            $adj = $this->adjustments->create($request->user(), $goodsReceipt, $data['pots'] ?? [], $data['prices'] ?? [],
                isset($data['supplier_id']) ? (int) $data['supplier_id'] : null, $data['reason']);
        } catch (BusinessException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('admin.receipt-adjustments.show', $adj)->with('success', "Đã gửi phiếu {$adj->code}, chờ một quản trị viên khác duyệt.");
    }

    public function show(ReceiptAdjustment $receiptAdjustment): View
    {
        $receiptAdjustment->load(['receipt.supplier', 'receipt.purchaseRequest', 'items.unit', 'items.plant', 'creator', 'decider', 'oldSupplier', 'newSupplier']);

        return view('admin.receipt-adjustments.show', ['adj' => $receiptAdjustment]);
    }

    public function approve(Request $request, ReceiptAdjustment $receiptAdjustment): RedirectResponse
    {
        return $this->attempt(fn () => $this->adjustments->approve($receiptAdjustment, $request->user()),
            'Đã duyệt: kho, giá vốn và phiếu nhập đã được điều chỉnh.', route('admin.receipt-adjustments.show', $receiptAdjustment));
    }

    public function reject(Request $request, ReceiptAdjustment $receiptAdjustment): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']], [], ['reason' => 'lý do từ chối']);

        return $this->attempt(fn () => $this->adjustments->reject($receiptAdjustment, $request->user(), $data['reason']), 'Đã từ chối phiếu.',
            route('admin.receipt-adjustments.show', $receiptAdjustment));
    }
}
