<?php

namespace App\Http\Controllers\Admin;

use App\Enums\GoodsReceiptStatus;
use App\Enums\PlantUnitStatus;
use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\GoodsReceipt;
use App\Models\Plant;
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
        $kind = in_array($request->query('loai'), ['le', 'yeu-cau'], true) ? (string) $request->query('loai') : null;
        $receipts = GoodsReceipt::with(['supplier', 'purchaseRequest', 'receiver'])
            ->when($status, fn ($w) => $w->where('status', $status))
            ->when($kind === 'le', fn ($w) => $w->whereNull('purchase_request_id'))
            ->when($kind === 'yeu-cau', fn ($w) => $w->whereNotNull('purchase_request_id'))
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('code', 'like', Search::contains($q))
                ->orWhere('supplier_invoice_no', 'like', Search::contains($q))
                ->orWhereHas('supplier', fn ($s) => $s->where('name', 'like', Search::contains($q)))
                ->orWhereHas('purchaseRequest', fn ($r) => $r->where('code', 'like', Search::contains($q)))))
            ->latest('id')->paginate(20)->withQueryString();

        return view('admin.goods-receipts.index', compact('receipts', 'status', 'kind'));
    }

    public function create(Request $request): RedirectResponse|View
    {
        $pr = $request->filled('purchase_request') ? PurchaseRequest::with(['items.plant', 'supplier'])->findOrFail($request->integer('purchase_request')) : null;
        if ($request->user()->isAdmin()) {                                   // NV kho lập mọi phiếu nhập; quản trị viên chỉ duyệt YCN hoặc nhập kho phiếu lẻ
            return redirect()->to($pr ? route('admin.purchase-requests.show', $pr) : route('admin.goods-receipts.index'))
                ->with('error', 'Phiếu nhập kho do NV kho lập khi hàng về; quản trị viên không lập phiếu nhập.');
        }
        if ($pr && ! $pr->status->isReceivable()) {
            return redirect()->route('admin.purchase-requests.show', $pr)->with('error', "Yêu cầu {$pr->code} chưa đặt hàng nhà cung cấp hoặc đã đóng.");
        }

        return view('admin.goods-receipts.create', [
            'pr' => $pr,
            'suppliers' => Supplier::where('is_active', true)->orderBy('name')->get(),
            'plants' => $pr ? collect() : Plant::active()->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'supplier_id' => ['required_without:purchase_request_id', 'nullable', 'exists:suppliers,id'],
            'purchase_request_id' => ['nullable', 'exists:purchase_requests,id'],
            'supplier_invoice_no' => ['nullable', 'string', 'max:50'],
            'note' => ['nullable', 'string', 'max:1000'],
            'lines' => ['required', 'array'],
            'lines.*.quantity_received' => ['nullable', 'integer', 'min:0'],
            'lines.*.quantity_rejected' => ['nullable', 'integer', 'min:0'],
            'lines.*.unit_cost' => ['nullable', 'integer', 'min:0'],
        ], [], ['supplier_id' => 'nhà cung cấp']);

        $lines = [];
        foreach ($data['lines'] as $plantId => $l) {
            $lines[(int) $plantId] = ['quantity_received' => (int) ($l['quantity_received'] ?? 0),
                'quantity_rejected' => (int) ($l['quantity_rejected'] ?? 0), 'unit_cost' => (int) ($l['unit_cost'] ?? 0)];
        }
        $pr = isset($data['purchase_request_id']) ? PurchaseRequest::findOrFail($data['purchase_request_id']) : null;
        // Theo yêu cầu: NCC lấy từ bước "Đặt hàng nhà cung cấp", không chọn lại ở phiếu nhập (30/11)
        $supplierId = $pr ? $pr->supplier_id : (int) $data['supplier_id'];
        try {
            $receipt = $this->purchases->createReceipt($request->user(),
                Supplier::find($supplierId) ?? throw new BusinessException('Yêu cầu nhập chưa có nhà cung cấp: bấm "Đã đặt hàng với NCC" trên trang yêu cầu trước.'),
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
