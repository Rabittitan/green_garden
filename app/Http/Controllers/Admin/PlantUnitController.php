<?php

namespace App\Http\Controllers\Admin;

use App\Enums\PlantUnitStatus;
use App\Http\Controllers\Controller;
use App\Models\GoodsReceipt;
use App\Models\Plant;
use App\Models\PlantUnit;
use App\Services\PlantUnitService;
use App\Support\UnitCode;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Từng chậu có mã riêng: tra cứu lịch sử, in tem QR, kiểm tra mã khi quét. Chỉ đọc. */
class PlantUnitController extends Controller
{
    /** Kho → Tra cứu chậu: quét / gõ mã để xem lịch sử; hoặc lọc chậu của một cây theo trạng thái. */
    public function index(Request $request): View
    {
        $code = UnitCode::normalize((string) $request->query('ma', ''));
        $unit = $code ? PlantUnit::with(['plant', 'receiptItem.receipt.supplier', 'orderItem.order',
            'events' => fn ($q) => $q->with(['creator', 'orderItem.order', 'movement'])])->firstWhere('code', $code) : null;

        $plant = $request->filled('plant') ? Plant::withTrashed()->find((int) $request->query('plant')) : null;
        $status = PlantUnitStatus::tryFrom((string) $request->query('status', 'in_stock')) ?? PlantUnitStatus::InStock;
        $units = $plant ? $plant->units()->where('status', $status->value)->orderBy('id')->paginate(50)->withQueryString() : null;
        $counts = $plant ? $plant->units()->selectRaw('status, COUNT(*) c')->groupBy('status')->pluck('c', 'status') : collect();

        return view('admin.units.index', [
            'query' => (string) $request->query('ma', ''), 'unit' => $unit,
            'heldBy' => $unit ? (PlantUnitService::heldBy([$unit->id])[$unit->id] ?? null) : null,
            'plant' => $plant, 'status' => $status, 'units' => $units, 'counts' => $counts,
        ]);
    }

    /**
     * Trang in tem (máy in tem nhiệt, mỗi tem 1 trang 50×30 mm). Chọn chậu theo:
     * ?receipt=<phiếu nhập> (chậu của phiếu) | ?plant=<cây> (chậu đang trong kho) | ?codes=MA1,MA2 (in lại vài tem).
     * &unprinted=1: chỉ chậu chưa đánh dấu đã in tem; chỉ ?unprinted=1: mọi chậu trong kho chưa in tem. Trang chỉ đọc; nút "Đã in xong" gửi POST markPrinted.
     */
    public function labels(Request $request): View
    {
        $query = PlantUnit::with('plant')->orderBy('plant_id')->orderBy('id');
        $title = 'Chưa chọn chậu nào để in';
        if ($request->filled('receipt') && ($receipt = GoodsReceipt::find((int) $request->query('receipt')))) {
            $query->whereIn('goods_receipt_item_id', $receipt->items()->select('id'))->where('status', '<>', PlantUnitStatus::Void->value);   // mã đã hủy (nhập thừa) không in
            $title = "Tem chậu của phiếu nhập {$receipt->code}";
        } elseif ($request->filled('plant') && ($plant = Plant::withTrashed()->find((int) $request->query('plant')))) {
            $query->where('plant_id', $plant->id)->where('status', PlantUnitStatus::InStock->value);
            $title = "Tem các chậu \"{$plant->name}\" đang trong kho";
        } elseif ($request->filled('codes')) {
            $codes = array_values(array_filter(array_map(fn ($c) => UnitCode::normalize($c), explode(',', (string) $request->query('codes')))));
            $query->whereIn('code', $codes);
            $title = 'In lại tem';
        } elseif ($request->boolean('unprinted')) {                         // mọi chậu trong kho chưa in tem (trang Việc cần làm)
            $query->where('status', PlantUnitStatus::InStock->value);
            $title = 'Tem các chậu trong kho';
        } else {
            $query->whereRaw('1 = 0');
        }
        $unprinted = $request->boolean('unprinted');
        if ($unprinted) {
            $query->whereNull('label_printed_at');
            $title .= ' (chưa in tem)';
        }
        $units = $query->limit(2000)->get();

        return view('admin.units.labels', ['units' => $units, 'title' => $title, 'unprinted' => $unprinted,
            'unprintedIds' => $units->whereNull('label_printed_at')->modelKeys()]);
    }

    /** "Đã in xong": đánh dấu các chậu vừa in tem (danh sách id do trang in tem gửi lên). */
    public function markPrinted(Request $request, PlantUnitService $units): RedirectResponse
    {
        $data = $request->validate(['ids' => ['required', 'string', 'max:30000', 'regex:/^\d+(,\d+)*$/']], [], ['ids' => 'danh sách chậu']);
        $count = $units->markLabelsPrinted(array_map('intval', explode(',', $data['ids'])));

        return back()->with('success', "Đã đánh dấu {$count} chậu đã in tem.");
    }

    /** Máy quét gọi sau mỗi lần quét: chậu nào, cây gì, thuộc lô nhập NCC nào, đang ở đâu. Không đổi dữ liệu. */
    public function check(Request $request): JsonResponse
    {
        $code = UnitCode::normalize((string) $request->query('code', ''));
        if ($code === null) {
            return response()->json(['message' => 'Không đọc được mã chậu (mã gồm 8 ký tự, ví dụ 7KQ2-M9XA).'], 422);
        }
        $unit = PlantUnit::with(['plant', 'receiptItem.receipt.supplier'])->firstWhere('code', $code);
        if ($unit === null) {
            return response()->json(['message' => 'Không có chậu mang mã '.UnitCode::format($code).'.'], 404);
        }
        $receipt = $unit->receiptItem?->receipt;
        $canAdjust = $receipt !== null
            && $receipt->status === \App\Enums\GoodsReceiptStatus::Completed
            && $request->user()?->hasPermission('purchasing')
            && ! $request->user()?->isAdmin();

        return response()->json([
            'code' => $unit->code, 'display' => $unit->displayCode(),
            'plant_id' => $unit->plant_id, 'plant_name' => $unit->plant->name,
            'status' => $unit->status->value, 'status_label' => $unit->status->label(),
            'goods_receipt_item_id' => $unit->goods_receipt_item_id,                              // phiếu điều chỉnh nhập: chậu của đúng phiếu nhập
            'receipt_id' => $receipt?->id,
            'receipt_code' => $receipt?->code,
            'supplier_name' => $receipt?->supplier?->name,
            'received_at' => $receipt?->received_at ? \App\Support\Format::datetime($receipt->received_at) : null,
            'adjust_url' => $canAdjust ? route('admin.receipt-adjustments.create', $receipt) : null,
            'held_by' => PlantUnitService::heldBy([$unit->id])[$unit->id] ?? null,    // phiếu báo lỗi / điều chỉnh nhập chờ duyệt (nếu có)
        ]);
    }
}
