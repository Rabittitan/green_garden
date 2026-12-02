<?php

namespace App\Http\Controllers\Admin;

use App\Enums\DefectReportStatus;
use App\Enums\GoodsReceiptStatus;
use App\Enums\PlantUnitStatus;
use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\DefectReport;
use App\Models\DefectReportItem;
use App\Models\GoodsReceipt;
use App\Models\PlantUnit;
use App\Services\DefectReportService;
use App\Services\ImageStorage;
use App\Services\PlantUnitService;
use App\Support\Search;
use App\Support\UnitCode;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Phiếu báo hàng lỗi: nhân viên nhóm Kho lập (quét chậu lỗi), quản trị viên duyệt / từ chối; báo cáo hàng lỗi theo kỳ.
 */
class DefectReportController extends Controller
{
    /** Kỳ báo cáo: giống trang Thống kê. */
    public const PERIODS = ['7' => ['7 ngày', 7], '30' => ['30 ngày', 30], '90' => ['90 ngày', 90], 'thang' => ['Tháng này', null]];

    public function __construct(private DefectReportService $defects) {}

    public function index(Request $request): View
    {
        $status = DefectReportStatus::tryFrom((string) $request->query('status'))?->value;
        $q = Search::clean($request->query('q'));                           // mã phiếu, mã chậu hoặc tên cây
        $unit = UnitCode::normalize($q);
        $reports = DefectReport::with(['creator', 'decider'])->withCount('items')
            ->when($status, fn ($w) => $w->where('status', $status))
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('code', 'like', Search::contains($q))
                ->orWhereHas('items.plant', fn ($p) => $p->where('name', 'like', Search::contains($q)))
                ->when($unit !== null, fn ($y) => $y->orWhereHas('items.unit', fn ($u) => $u->where('code', $unit)))))
            ->latest('id')->paginate(20)->withQueryString();

        return view('admin.defect-reports.index', [
            'reports' => $reports, 'status' => $status,
            'counts' => DefectReport::selectRaw('status, COUNT(*) c')->groupBy('status')->pluck('c', 'status'),
        ]);
    }

    /**
     * Lập phiếu báo lỗi: quét tem từng chậu lỗi; hoặc (02/12, hàng NCC giao lỗi) gõ / quét mã phiếu nhập (?phieu=PN-…) để mở
     * danh sách chậu của phiếu đó, tích chậu lỗi, loại lỗi đặt sẵn "Nhà cung cấp giao lỗi".
     */
    public function create(Request $request): View|RedirectResponse
    {
        if ($request->user()->isAdmin()) {                                   // shop có 1 quản trị viên: người duyệt khác người lập
            return redirect()->route('admin.defect-reports.index')->with('error', 'Quản trị viên chỉ duyệt phiếu báo lỗi. NV kho quét chậu lỗi và lập phiếu.');
        }
        $code = mb_strtoupper(Search::clean($request->query('phieu')));
        $receipt = $code === '' ? null : GoodsReceipt::with('supplier')->where('code', $code)->where('status', GoodsReceiptStatus::Completed->value)->first();
        $pots = $receipt ? PlantUnit::with('plant')->whereIn('goods_receipt_item_id', $receipt->items()->select('id'))
            ->orderBy('plant_id')->orderBy('id')->get() : new EloquentCollection;

        return view('admin.defect-reports.create', [
            'receiptCode' => $code,
            'receipt' => $receipt,
            'receiptPots' => $pots->groupBy('plant_id'),
            'heldBy' => PlantUnitService::heldBy($pots->modelKeys()),        // chậu đang nằm trong phiếu khác chờ duyệt: không chọn được
            // Gợi ý mã khi gõ: phiếu nhập đã nhập kho gần đây còn chậu trong kho
            'recentReceipts' => GoodsReceipt::with('supplier')->where('status', GoodsReceiptStatus::Completed->value)
                ->whereExists(fn ($q) => $q->from('plant_units as u')->join('goods_receipt_items as gi', 'gi.id', '=', 'u.goods_receipt_item_id')
                    ->whereColumn('gi.goods_receipt_id', 'goods_receipts.id')->where('u.status', PlantUnitStatus::InStock->value))
                ->latest('received_at')->limit(50)->get(['id', 'code', 'supplier_id', 'received_at']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'lines' => ['required', 'array', 'max:200'],
            'lines.*.type' => ['required', Rule::in(array_keys(DefectReportItem::TYPES))],
            'lines.*.note' => ['nullable', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:1000'],
            'photos' => ['nullable', 'array', 'max:'.DefectReportService::MAX_PHOTOS],
            'photos.*' => ImageStorage::RULES,
        ], ['lines.required' => 'Quét tem của ít nhất 1 chậu lỗi.'],
            ['lines' => 'chậu lỗi', 'lines.*.type' => 'loại lỗi', 'note' => 'ghi chú', 'photos' => 'ảnh', 'photos.*' => 'ảnh']);
        try {
            $report = $this->defects->create($request->user(), $data['lines'], $data['note'] ?? null, array_values($request->file('photos', [])));
        } catch (BusinessException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('admin.defect-reports.show', $report)->with('success', "Đã gửi phiếu {$report->code}, chờ quản trị viên duyệt.");
    }

    public function show(DefectReport $defectReport): View
    {
        $defectReport->load(['creator', 'decider', 'items.unit', 'items.plant']);

        return view('admin.defect-reports.show', ['report' => $defectReport]);
    }

    public function approve(Request $request, DefectReport $defectReport): RedirectResponse
    {
        return $this->attempt(fn () => $this->defects->approve($defectReport, $request->user()),
            'Đã duyệt: các chậu lỗi đã được xuất hủy khỏi kho.', route('admin.defect-reports.show', $defectReport));
    }

    public function reject(Request $request, DefectReport $defectReport): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']], [], ['reason' => 'lý do từ chối']);

        return $this->attempt(fn () => $this->defects->reject($defectReport, $request->user(), $data['reason']), 'Đã từ chối phiếu.',
            route('admin.defect-reports.show', $defectReport));
    }

    /** Báo cáo hàng lỗi theo kỳ (giờ Việt Nam): số chậu + giá trị thiệt hại theo loại lỗi / cây / nhà cung cấp. */
    public function report(Request $request): View
    {
        $key = array_key_exists((string) $request->query('ky'), self::PERIODS) ? (string) $request->query('ky') : '30';
        $tz = (string) config('shop.display_timezone');
        $today = now($tz)->startOfDay();
        $days = self::PERIODS[$key][1] ?? (int) $today->day;
        $from = $today->copy()->subDays($days - 1);

        return view('admin.defect-reports.report', [
            'period' => $key, 'periodLabel' => self::PERIODS[$key][0],
            'summary' => $this->defects->summary($from->copy()->utc(), $today->copy()->addDay()->utc()),
            'pending' => DefectReport::where('status', DefectReportStatus::Submitted->value)->count(),
        ]);
    }
}
