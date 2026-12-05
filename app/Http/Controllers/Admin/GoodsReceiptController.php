<?php

namespace App\Http\Controllers\Admin;

use App\Enums\GoodsReceiptStatus;
use App\Enums\PlantUnitStatus;
use App\Enums\PurchaseRequestStatus;
use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\GoodsReceipt;
use App\Models\PlantUnit;
use App\Models\PurchaseRequest;
use App\Models\Supplier;
use App\Services\PurchaseService;
use App\Support\Search;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Phiếu nhập kho: lập (nháp) -> kiểm hàng -> hoàn tất (cộng kho) | hủy (nháp). */
class GoodsReceiptController extends Controller
{
    public function __construct(private PurchaseService $purchases) {}

    public function index(Request $request): View
    {
        $q = Search::clean($request->query('q'));                           // mã phiếu, số HĐ NCC, tên NCC hoặc mã yêu cầu
        $status = GoodsReceiptStatus::tryFrom((string) $request->query('status'))?->value;
        $receipts = GoodsReceipt::with(['supplier', 'purchaseRequest', 'receiver'])
            ->when($status, fn ($w) => $w->where('status', $status))
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('code', 'like', Search::contains($q))
                ->orWhere('supplier_invoice_no', 'like', Search::contains($q))
                ->orWhereHas('supplier', fn ($s) => $s->where('name', 'like', Search::contains($q)))
                ->orWhereHas('purchaseRequest', fn ($r) => $r->where('code', 'like', Search::contains($q)))))
            ->latest('id')->paginate(20)->withQueryString();

        return view('admin.goods-receipts.index', compact('receipts', 'status'));
    }

    public function create(Request $request): RedirectResponse|View
    {
        $pr = null;
        if ($request->filled('purchase_request')) {
            $pr = PurchaseRequest::with(['items.plant', 'supplier'])->findOrFail($request->integer('purchase_request'));
        } elseif ($request->filled('pr_code')) {
            $code = strtoupper(trim((string) $request->query('pr_code')));
            $pr = PurchaseRequest::with(['items.plant', 'supplier'])->where('code', $code)->first();
            if (! $pr) {
                return redirect()->route('admin.goods-receipts.create')
                    ->with('error', "Không tìm thấy yêu cầu nhập mang mã \"{$code}\".");
            }
        }
        if ($request->user()->isAdmin()) {                                   // NV kho lập mọi phiếu nhập; quản trị viên chỉ duyệt YCN
            return redirect()->to($pr ? route('admin.purchase-requests.show', $pr) : route('admin.goods-receipts.index'))
                ->with('error', 'Phiếu nhập kho do NV kho lập khi hàng về; quản trị viên không lập phiếu nhập.');
        }
        if ($pr && ! $pr->status->isReceivable()) {
            return redirect()->route('admin.purchase-requests.show', $pr)->with('error', "Yêu cầu {$pr->code} chưa đặt hàng nhà cung cấp hoặc đã đóng.");
        }

        $receivableRequests = PurchaseRequest::with(['supplier', 'items.plant'])
            ->whereIn('status', [PurchaseRequestStatus::Ordered->value, PurchaseRequestStatus::PartiallyReceived->value])
            ->latest('id')
            ->get();

        return view('admin.goods-receipts.create', [
            'pr' => $pr,
            'receivableRequests' => $receivableRequests,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'purchase_request_id' => ['required', 'exists:purchase_requests,id'],
            'supplier_invoice_no' => ['nullable', 'string', 'max:50'],
            'note' => ['nullable', 'string', 'max:1000'],
            'lines' => ['required', 'array'],
            'lines.*.quantity_received' => ['nullable', 'integer', 'min:0'],
            'lines.*.quantity_rejected' => ['nullable', 'integer', 'min:0'],
        ], [
            'purchase_request_id.required' => 'Vui lòng chọn hoặc nhập mã Yêu cầu nhập (YCN-...) trước khi lập phiếu nhập kho.',
        ], ['purchase_request_id' => 'yêu cầu nhập']);

        $pr = PurchaseRequest::with('items')->findOrFail((int) $data['purchase_request_id']);
        $prItems = $pr->items->keyBy('plant_id');

        $lines = [];
        foreach ($data['lines'] as $plantId => $l) {
            $pid = (int) $plantId;
            $prItem = $prItems->get($pid);
            $unitCost = max(1, (int) ($prItem?->estimated_unit_cost ?: $prItem?->plant?->cost_price ?: 0));
            $lines[$pid] = [
                'quantity_received' => (int) ($l['quantity_received'] ?? 0),
                'quantity_rejected' => (int) ($l['quantity_rejected'] ?? 0),
                'unit_cost' => $unitCost,
            ];
        }
        // Theo yêu cầu: 100% phiếu nhập kho gắn với YCN đã đặt NCC; giá nhập kế thừa từ YCN đã duyệt (Blind Receiving)
        try {
            $receipt = $this->purchases->createReceipt($request->user(),
                Supplier::find($pr->supplier_id) ?? throw new BusinessException('Yêu cầu nhập chưa có nhà cung cấp: bấm "Đã đặt hàng với NCC" trên trang yêu cầu trước.'),
                $pr, $lines, $data['supplier_invoice_no'] ?? null, $data['note'] ?? null);
        } catch (BusinessException $e) {
            return back()->with('error', $e->getMessage())->withInput();
        }

        return redirect()->route('admin.goods-receipts.show', $receipt)->with('success', "Đã lập phiếu {$receipt->code}. Kiểm hàng xong bấm \"Nhập kho\".");
    }

    public function show(Request $request, GoodsReceipt $goodsReceipt): View
    {
        return view('admin.goods-receipts.show', [
            'receipt' => $goodsReceipt->load(['items.plant', 'supplier', 'purchaseRequest', 'receiver', 'adjustments.creator']),
            'unlabeled' => PlantUnit::whereIn('goods_receipt_item_id', $goodsReceipt->items->modelKeys())
                ->where('status', PlantUnitStatus::InStock->value)->whereNull('label_printed_at')->count(),
            'canComplete' => $this->purchases->canComplete($goodsReceipt, $request->user()),
        ]);
    }

    public function complete(Request $request, GoodsReceipt $goodsReceipt): RedirectResponse
    {
        try {
            $this->purchases->completeReceipt($goodsReceipt, $request->user());
        } catch (BusinessException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Đã nhập kho, tồn kho và giá vốn đã được cập nhật.');
    }

    public function cancel(GoodsReceipt $goodsReceipt): RedirectResponse
    {
        try {
            $this->purchases->cancelReceipt($goodsReceipt);
        } catch (BusinessException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Đã hủy phiếu nhập.');
    }
}
