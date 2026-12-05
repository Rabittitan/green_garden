<?php

namespace App\Http\Controllers\Admin;

use App\Enums\PurchaseRequestStatus;
use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\Plant;
use App\Models\PurchaseRequest;
use App\Models\Supplier;
use App\Services\PurchaseService;
use App\Support\Search;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

/** Yêu cầu nhập hàng: nhân viên lập / gửi duyệt; quản trị (khác người lập) duyệt / từ chối. */
class PurchaseRequestController extends Controller
{
    public function __construct(private PurchaseService $purchases) {}

    public function index(Request $request): View
    {
        $rawStatus = (string) $request->query('status', '');
        $waitingDelivery = $rawStatus === 'cho-hang';
        $status = $waitingDelivery ? 'cho-hang' : PurchaseRequestStatus::tryFrom($rawStatus)?->value;
        $q = Search::clean($request->query('q'));                           // mã yêu cầu hoặc tên cây trong yêu cầu
        $requests = PurchaseRequest::with(['requester', 'supplier'])->withCount('items')
            ->when($waitingDelivery, fn ($w) => $w->whereIn('status', [PurchaseRequestStatus::Ordered->value, PurchaseRequestStatus::PartiallyReceived->value]),
                fn ($w) => $w->when($status, fn ($x) => $x->where('status', $status)))
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('code', 'like', Search::contains($q))
                ->orWhereHas('items.plant', fn ($p) => $p->where('name', 'like', Search::contains($q))->orWhere('sku', 'like', Search::contains($q)))))
            ->latest('id')->paginate(20)->withQueryString();

        return view('admin.purchase-requests.index', compact('requests', 'status'));
    }

    public function create(Request $request): View|RedirectResponse
    {
        if ($request->user()->isAdmin()) {                                   // quản trị viên chỉ duyệt, không lập
            return redirect()->route('admin.purchase-requests.index')->with('error', 'Quản trị viên chỉ duyệt yêu cầu nhập. Yêu cầu nhập do nhân viên lập.');
        }

        return view('admin.purchase-requests.form', $this->formData(new PurchaseRequest(['priority' => 'normal'])));
    }

    public function store(Request $request): RedirectResponse
    {
        [$items, $meta] = $this->validated($request);

        return $this->run(fn () => $this->purchases->createRequest($request->user(), $items, $meta), 'Đã tạo yêu cầu nhập.', true);
    }

    public function fromLowStock(Request $request): RedirectResponse
    {
        try {
            $pr = $this->purchases->draftFromLowStock($request->user());
        } catch (BusinessException $e) {
            return back()->with('error', $e->getMessage());
        }

        return $pr ? redirect()->route('admin.purchase-requests.show', $pr)->with('success', "Đã lập yêu cầu {$pr->code} từ các cây dưới ngưỡng.")
            : back()->with('warning', 'Không có cây nào dưới ngưỡng tồn kho.');
    }

    public function show(PurchaseRequest $purchaseRequest): View
    {
        return view('admin.purchase-requests.show', [
            'pr' => $purchaseRequest->load(['items.plant', 'requester', 'approver', 'supplier', 'goodsReceipts.receiver']),
            'suppliers' => Supplier::where('is_active', true)->orderBy('name')->get(),
        ]);
    }

    public function edit(Request $request, PurchaseRequest $purchaseRequest): View|RedirectResponse
    {
        if ($request->user()->isAdmin()) {
            return redirect()->route('admin.purchase-requests.show', $purchaseRequest)
                ->with('error', 'Quản trị viên chỉ duyệt yêu cầu nhập; việc sửa nháp do nhân viên thực hiện.');
        }
        abort_unless($purchaseRequest->status === PurchaseRequestStatus::Draft, 404);

        return view('admin.purchase-requests.form', $this->formData($purchaseRequest->load('items')));
    }

    public function update(Request $request, PurchaseRequest $purchaseRequest): RedirectResponse
    {
        [$items, $meta] = $this->validated($request);

        return $this->run(fn () => $this->purchases->updateDraft($purchaseRequest, $items, $meta, $request->user()), 'Đã cập nhật yêu cầu nhập.', true);
    }

    /** Gửi duyệt / trả về nháp / hủy / đóng (chấp nhận nhận thiếu). */
    public function transition(Request $request, PurchaseRequest $purchaseRequest): RedirectResponse
    {
        $data = $request->validate([
            'to' => ['required', Rule::in(array_map(fn (PurchaseRequestStatus $s) => $s->value, [PurchaseRequestStatus::Submitted,
                PurchaseRequestStatus::Draft, PurchaseRequestStatus::Cancelled, PurchaseRequestStatus::Received]))],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        return $this->run(fn () => $this->purchases->transition($purchaseRequest, PurchaseRequestStatus::from($data['to']), $request->user(), $data['reason'] ?? null),
            'Đã cập nhật trạng thái yêu cầu.');
    }

    public function approve(Request $request, PurchaseRequest $purchaseRequest): RedirectResponse
    {
        $data = $request->validate([
            'approved' => ['array'],
            'approved.*' => ['integer', 'min:0'],
            'approved_costs' => ['nullable', 'array'],
            'approved_costs.*' => ['integer', 'min:1'],
        ]);

        return $this->run(
            fn () => $this->purchases->approve(
                $purchaseRequest,
                $request->user(),
                array_map('intval', $data['approved'] ?? []),
                array_map('intval', $data['approved_costs'] ?? []),
            ),
            'Đã duyệt yêu cầu nhập.'
        );
    }

    public function reject(Request $request, PurchaseRequest $purchaseRequest): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']], [], ['reason' => 'lý do từ chối']);

        return $this->run(fn () => $this->purchases->transition($purchaseRequest, PurchaseRequestStatus::Rejected, $request->user(), $data['reason']), 'Đã từ chối yêu cầu nhập.');
    }

    public function order(Request $request, PurchaseRequest $purchaseRequest): RedirectResponse
    {
        $data = $request->validate(['supplier_id' => ['required', 'exists:suppliers,id']], [], ['supplier_id' => 'nhà cung cấp']);

        return $this->run(fn () => $this->purchases->markOrdered($purchaseRequest, Supplier::findOrFail($data['supplier_id']), $request->user()), 'Đã ghi nhận đặt hàng nhà cung cấp.');
    }

    /** @return array{0: array<int, array{quantity:int, estimated_unit_cost:int, note:?string}>, 1: array<string,mixed>} */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
            'needed_by' => ['nullable', 'date', 'after_or_equal:today'],
            'priority' => ['required', Rule::in(['low', 'normal', 'urgent'])],
            'supplier_id' => ['nullable', 'exists:suppliers,id'],
            'items' => ['required', 'array'],
            'items.*.quantity' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'items.*.estimated_unit_cost' => ['nullable', 'integer', 'min:0'],
            'items.*.note' => ['nullable', 'string', 'max:255'],
        ], [], ['needed_by' => 'ngày cần hàng']);

        $items = [];
        foreach ($data['items'] as $plantId => $i) {
            if ((int) ($i['quantity'] ?? 0) > 0) {
                $plantCost = (int) (Plant::whereKey((int) $plantId)->value('cost_price') ?? 0);
                $estCost = isset($i['estimated_unit_cost']) && (int) $i['estimated_unit_cost'] > 0
                    ? (int) $i['estimated_unit_cost']
                    : max(1, $plantCost);
                $items[(int) $plantId] = ['quantity' => (int) $i['quantity'], 'estimated_unit_cost' => $estCost, 'note' => $i['note'] ?? null];
            }
        }

        return [$items, Arr::only($data, ['reason', 'needed_by', 'priority', 'supplier_id'])];
    }

    /**
     * @return array<string, mixed>
     */
    private function formData(PurchaseRequest $pr): array
    {
        return [
            'pr' => $pr,
            'plants' => Plant::active()->orderByRaw('stock <= reorder_point DESC')->orderBy('name')->get(),
            'suppliers' => Supplier::where('is_active', true)->orderBy('name')->get(),
            'current' => $pr->exists ? $pr->items->keyBy('plant_id') : collect(),
        ];
    }

    private function run(callable $action, string $success, bool $toShow = false): RedirectResponse
    {
        try {
            $result = $action();
        } catch (BusinessException $e) {
            return back()->with('error', $e->getMessage())->withInput();
        }

        return $toShow && $result instanceof PurchaseRequest
            ? redirect()->route('admin.purchase-requests.show', $result)->with('success', $success)
            : back()->with('success', $success);
    }
}
