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
use App\Services\PurchaseService;
use App\Support\Search;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/** Phiếu nhập kho: lập theo yêu cầu nhập đã đặt NCC (nháp) -> kiểm hàng -> hoàn tất (cộng kho) | hủy (nháp). Không còn nhập lẻ (02/12). */
class GoodsReceiptController extends Controller
{
    public function __construct(private PurchaseService $purchases) {}

    public function index(Request $request): View
    {
        $q = Search::clean($request->query('q'));                           // mã phiếu, số HĐ NCC, tên NCC hoặc mã yêu cầu
        $status = GoodsReceiptStatus::tryFrom((string) $request->query('status'));   // vd phiếu nháp chưa nhập kho (trang Việc cần làm)
        $receipts = GoodsReceipt::with(['supplier', 'purchaseRequest', 'receiver'])
            ->when($status, fn ($w) => $w->where('status', $status->value))
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('code', 'like', Search::contains($q))
                ->orWhere('supplier_invoice_no', 'like', Search::contains($q))
                ->orWhereHas('supplier', fn ($s) => $s->where('name', 'like', Search::contains($q)))
                ->orWhereHas('purchaseRequest', fn ($r) => $r->where('code', 'like', Search::contains($q)))))
            ->latest('id')->paginate(20)->withQueryString();

        return view('admin.goods-receipts.index', compact('receipts'));
    }

    /**
     * Lập phiếu nhập (02/12: không còn phiếu nhập lẻ). Gõ / quét / chọn mã yêu cầu nhập đã đặt hàng NCC (?ma=YCN-…, gõ vài số
     * cuối cũng được) hoặc bấm từ trang yêu cầu (?purchase_request=id): trang tự điền NCC và các cây còn phải nhận.
     * Chưa chọn yêu cầu nào: hiện ô gõ mã + danh sách yêu cầu đang chờ hàng về.
     */
    public function create(Request $request): RedirectResponse|View
    {
        $code = Search::clean($request->query('ma'));
        [$pr, $matches] = match (true) {
            $request->filled('purchase_request') => [PurchaseRequest::findOrFail($request->integer('purchase_request')), collect()],
            $code !== '' => $this->findByCode($code),
            default => [null, collect()],
        };
        if ($pr && ! $pr->status->isReceivable()) {
            return redirect()->route('admin.purchase-requests.show', $pr)->with('error', $pr->status === PurchaseRequestStatus::Approved
                ? "Yêu cầu {$pr->code} chưa đặt hàng nhà cung cấp: chọn NCC và bấm \"Đã đặt hàng với NCC\" trước khi lập phiếu nhập."
                : "Yêu cầu {$pr->code} đang \"{$pr->status->label()}\", không lập phiếu nhập được.");
        }

        return view('admin.goods-receipts.create', [
            'pr' => $pr?->load(['items.plant', 'supplier', 'requester']),
            'code' => $pr->code ?? $code,
            'matches' => $matches,                                           // gõ mã không khớp đúng 1 yêu cầu: các yêu cầu gần đúng
            'receivable' => $this->receivable(),                             // gợi ý mã khi gõ (cả lúc đổi sang yêu cầu khác)
        ]);
    }

    /**
     * Mã gõ / quét: khớp đúng mã (không phân biệt hoa thường) thì lấy yêu cầu đó, kể cả khi chưa nhận hàng được (để báo lý do);
     * không thì tìm gần đúng trong các yêu cầu đang chờ hàng về: đúng 1 kết quả thì lấy luôn.
     *
     * @return array{0: ?PurchaseRequest, 1: Collection<int, PurchaseRequest>}
     */
    private function findByCode(string $code): array
    {
        $exact = PurchaseRequest::where('code', $code)->first();
        if ($exact) {
            return [$exact, collect()];
        }
        $matches = $this->receivable()->filter(fn (PurchaseRequest $r) => str_contains(mb_strtoupper($r->code), mb_strtoupper($code))
            || str_contains(mb_strtolower((string) $r->supplier?->name), mb_strtolower($code)))->values();

        return $matches->count() === 1 ? [$matches->first(), collect()] : [null, $matches];
    }

    /** @return Collection<int, PurchaseRequest> yêu cầu đã đặt NCC, chưa nhận đủ (cũ nhất trước: hàng về theo thứ tự đặt) */
    private function receivable(): Collection
    {
        return PurchaseRequest::with(['supplier', 'items'])
            ->whereIn('status', array_map(fn (PurchaseRequestStatus $s) => $s->value, PurchaseRequestStatus::receivable()))
            ->orderBy('id')->limit(200)->get();
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'purchase_request_id' => ['required', 'integer', 'exists:purchase_requests,id'],
            'supplier_invoice_no' => ['nullable', 'string', 'max:50'],
            'note' => ['nullable', 'string', 'max:1000'],
            'lines' => ['required', 'array'],
            'lines.*.quantity_received' => ['nullable', 'integer', 'min:0'],
            'lines.*.quantity_rejected' => ['nullable', 'integer', 'min:0'],
        ], [], ['purchase_request_id' => 'yêu cầu nhập']);

        $lines = [];
        foreach ($data['lines'] as $plantId => $l) {
            $lines[(int) $plantId] = ['quantity_received' => (int) ($l['quantity_received'] ?? 0), 'quantity_rejected' => (int) ($l['quantity_rejected'] ?? 0)];
        }
        try {
            // NCC lấy từ bước "Đặt hàng nhà cung cấp" (30/11), giá nhập lấy từ giá đã duyệt của yêu cầu (02/12): form không gửi 2 thứ này
            $receipt = $this->purchases->createReceipt($request->user(), PurchaseRequest::findOrFail($data['purchase_request_id']), $lines,
                $data['supplier_invoice_no'] ?? null, $data['note'] ?? null);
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
