<?php

namespace App\Services;

use App\Enums\GoodsReceiptStatus;
use App\Enums\PurchaseRequestStatus;
use App\Enums\StockMovementType;
use App\Exceptions\BusinessException;
use App\Models\GoodsReceipt;
use App\Models\Plant;
use App\Models\PurchaseRequest;
use App\Models\PurchaseRequestItem;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Pricing\MarginGuardService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * NHẬP HÀNG: yêu cầu nhập (đề xuất -> gửi duyệt -> duyệt 4 mắt -> đặt NCC) -> phiếu nhập (hàng thực về) -> cộng kho.
 *
 *  - Yêu cầu nhập KHÔNG đổi kho. Chỉ phiếu nhập "hoàn tất" mới cộng kho + tính lại giá vốn bình quân.
 *  - Phiếu theo yêu cầu: chỉ được nhập cây có trong yêu cầu, không vượt số đã duyệt còn lại.
 *  - Thứ tự khóa: phiếu nhập -> yêu cầu -> cây (id tăng dần) -> dòng yêu cầu.
 *    (cây khóa theo cùng thứ tự với đặt hàng nên nhập hàng song song với bán hàng không deadlock)
 */
class PurchaseService
{
    /** Yêu cầu nhập còn "mở" (hàng có thể còn về): dùng chung cho email hàng sắp hết và lập yêu cầu từ cây dưới ngưỡng. */
    public const OPEN_REQUEST_STATUSES = [PurchaseRequestStatus::Draft, PurchaseRequestStatus::Submitted, PurchaseRequestStatus::Approved,
        PurchaseRequestStatus::Ordered, PurchaseRequestStatus::PartiallyReceived];

    public function __construct(
        private InventoryService $inventory,
        private DocumentCodeService $codes,
        private StaffNoticeService $notices,
        private MarginGuardService $margins,
    ) {}

    // ================================================================ YÊU CẦU NHẬP

    /**
     * @param  array<int, array{quantity:int, estimated_unit_cost:int, note?:?string}>  $items  plant_id => ...
     * @param  array{reason?:?string, needed_by?:?string, priority?:string, supplier_id?:?int}  $meta
     */
    public function createRequest(User $by, array $items, array $meta = []): PurchaseRequest
    {
        // Phân vai (chủ shop chốt 25/11/2026): nhân viên lập yêu cầu, quản trị viên chỉ duyệt / từ chối
        if ($by->isAdmin()) {
            throw new BusinessException('Quản trị viên chỉ duyệt yêu cầu nhập. Yêu cầu nhập do nhân viên lập.');
        }

        return DB::transaction(function () use ($by, $items, $meta) {
            $pr = $this->codes->create('YCN', 'purchase_requests', fn (string $code) => PurchaseRequest::create([
                'code' => $code, 'requested_by' => $by->id, 'status' => PurchaseRequestStatus::Draft,
                'reason' => $meta['reason'] ?? null, 'needed_by' => $meta['needed_by'] ?? null,
                'priority' => $meta['priority'] ?? 'normal', 'supplier_id' => $meta['supplier_id'] ?? null,
            ]));
            $this->replaceItems($pr, $items);

            return $pr;
        }, 3);
    }

    /**
     * Sửa yêu cầu khi còn nháp (gồm cả khi bị trả về từ "chờ duyệt").
     *
     * @param  array<int, array{quantity:int, estimated_unit_cost:int, note?:?string}>  $items
     * @param  array<string, mixed>  $meta
     */
    public function updateDraft(PurchaseRequest $pr, array $items, array $meta, User $by): PurchaseRequest
    {
        if ($by->isAdmin()) {
            throw new BusinessException('Quản trị viên chỉ duyệt yêu cầu nhập; việc sửa nháp do nhân viên thực hiện.');
        }

        return DB::transaction(function () use ($pr, $items, $meta) {
            $pr = PurchaseRequest::lockForUpdate()->findOrFail($pr->id);
            if ($pr->status !== PurchaseRequestStatus::Draft) {
                throw new BusinessException('Chỉ sửa được yêu cầu đang ở trạng thái nháp.');
            }
            $pr->update(array_intersect_key($meta, array_flip(['reason', 'needed_by', 'priority', 'supplier_id'])));
            $this->replaceItems($pr, $items);

            return $pr;
        }, 3);
    }

    /** @param array<int, array{quantity:int, estimated_unit_cost:int, note?:?string}> $items */
    private function replaceItems(PurchaseRequest $pr, array $items): void
    {
        $items = array_filter($items, fn ($i) => $i['quantity'] > 0);
        if ($items === []) {
            throw new BusinessException('Yêu cầu nhập phải có ít nhất 1 cây với số lượng lớn hơn 0.');
        }
        $plants = Plant::whereIn('id', array_keys($items))->get()->keyBy('id');
        if ($plants->count() !== count($items)) {
            throw new BusinessException('Có cây không tồn tại hoặc đã bị xóa.');
        }

        $pr->items()->delete();
        $total = 0;
        foreach ($items as $plantId => $i) {
            $qty = (int) $i['quantity'];
            $cost = max(0, $i['estimated_unit_cost']);
            $pr->items()->create([
                'plant_id' => $plantId, 'quantity_requested' => $qty, 'estimated_unit_cost' => $cost,
                'stock_at_request' => $plants[$plantId]->stock, 'note' => $i['note'] ?? null,
            ]);
            $total += $qty * $cost;
        }
        $pr->update(['estimated_total' => $total]);
    }

    /**
     * Cây đang bán có tồn <= ngưỡng đặt hàng lại (email nhắc mỗi sáng), ít tồn trước, kèm mã các yêu cầu nhập
     * đang mở còn phải nhận cây đó (để không lập trùng).
     *
     * @return list<array{name: string, sku: string, stock: int, reorder_point: int, requests: list<string>}>
     */
    public function lowStockReport(): array
    {
        $plants = Plant::active()->needsReorder()->orderBy('stock')->orderBy('name')->get(['id', 'name', 'sku', 'stock', 'reorder_point']);
        if ($plants->isEmpty()) {
            return [];
        }
        $open = DB::table('purchase_request_items as i')->join('purchase_requests as r', 'r.id', '=', 'i.purchase_request_id')
            ->whereIn('r.status', array_map(fn (PurchaseRequestStatus $s) => $s->value, self::OPEN_REQUEST_STATUSES))
            ->whereIn('i.plant_id', $plants->modelKeys())
            ->whereRaw('i.quantity_received < COALESCE(i.quantity_approved, i.quantity_requested)')
            ->orderBy('r.id')->get(['i.plant_id', 'r.code']);
        $adhoc = DB::table('goods_receipt_items as gi')->join('goods_receipts as g', 'g.id', '=', 'gi.goods_receipt_id')
            ->whereNull('g.purchase_request_id')->where('g.status', GoodsReceiptStatus::Draft->value)
            ->whereIn('gi.plant_id', $plants->modelKeys())->where('gi.quantity_received', '>', 0)
            ->orderBy('g.id')->get(['gi.plant_id', 'g.code']);

        return $plants->map(function (Plant $p) use ($open, $adhoc) {
            $codes = array_values(array_unique([
                ...$open->where('plant_id', $p->id)->pluck('code')->map(fn ($c) => (string) $c)->all(),
                ...$adhoc->where('plant_id', $p->id)->pluck('code')->map(fn ($c) => (string) $c)->all(),
            ]));

            return ['name' => $p->name, 'sku' => $p->sku, 'stock' => $p->stock, 'reorder_point' => $p->reorder_point, 'requests' => $codes];
        })->values()->all();
    }

    /**
     * Gợi ý tạo yêu cầu nhập từ các cây đang dưới ngưỡng reorder_point: nhắm tới ngưỡng × $targetMultiplier.
     * Rà soát 01/12 (sửa lỗi): trừ phần ĐANG ĐẶT DỞ của các yêu cầu nhập còn mở (nháp / chờ duyệt / đã duyệt / đã đặt NCC /
     * nhận một phần, phần chưa nhận); cây đã được đặt đủ thì bỏ qua. Trước đây bấm 2 lần (hoặc khi yêu cầu cũ còn chờ duyệt)
     * là lập thêm yêu cầu trùng cây, dễ nhập gấp đôi. Mọi cây đều đã có yêu cầu đủ -> BusinessException nêu mã yêu cầu.
     */
    public function draftFromLowStock(User $user, int $targetMultiplier = 3): ?PurchaseRequest
    {
        if ($user->isAdmin()) {
            throw new BusinessException('Quản trị viên chỉ duyệt yêu cầu nhập. Yêu cầu nhập do nhân viên lập.');
        }
        $lowIds = Plant::active()->needsReorder()->pluck('id')->all();
        if ($lowIds === []) {
            return null;
        }

        // Khóa các cây dưới ngưỡng (id tăng dần) rồi mới đọc hàng đang đặt dở: 2 người bấm cùng lúc thì người sau chờ, thấy yêu cầu
        // vừa lập và không lập trùng. Thứ tự plants -> (thêm) purchase_requests -> items; không luồng nào khóa ngược lại.
        return DB::transaction(fn () => $this->draftFromLowStockLocked($user, $lowIds, $targetMultiplier), 3);
    }

    /** @param list<int> $lowIds */
    private function draftFromLowStockLocked(User $user, array $lowIds, int $targetMultiplier): ?PurchaseRequest
    {
        $locked = $this->inventory->lockPlants($lowIds);
        $reserved = InventoryService::reservedQuantities($locked->keys()->all());
        $plants = $locked->filter(fn (Plant $p) => $p->is_active && ! $p->trashed() && max(0, $p->stock - ($reserved[$p->id] ?? 0)) <= $p->reorder_point);
        if ($plants->isEmpty()) {
            return null;
        }
        $open = DB::table('purchase_request_items as i')->join('purchase_requests as r', 'r.id', '=', 'i.purchase_request_id')
            ->whereIn('r.status', array_map(fn (PurchaseRequestStatus $s) => $s->value, self::OPEN_REQUEST_STATUSES))
            ->whereIn('i.plant_id', $plants->keys()->all())
            ->selectRaw('i.plant_id, SUM(GREATEST(0, CAST(COALESCE(i.quantity_approved, i.quantity_requested) AS SIGNED) - CAST(i.quantity_received AS SIGNED))) AS pending, GROUP_CONCAT(DISTINCT r.code) AS codes')
            ->groupBy('i.plant_id')->get()->keyBy('plant_id');
        $items = [];
        foreach ($plants as $p) {
            $available = max(0, $p->stock - ($reserved[$p->id] ?? 0));
            $incoming = (int) ($open->get($p->id)->pending ?? 0);
            $need = $p->reorder_point * $targetMultiplier - $available - $incoming;
            if ($need > 0) {
                $items[$p->id] = ['quantity' => $need, 'estimated_unit_cost' => $p->cost_price];
            }
        }
        if ($items === []) {
            $codes = $open->pluck('codes')
                ->flatMap(fn ($c) => array_filter(explode(',', (string) $c)))->unique()->implode(', ');
            throw new BusinessException("Các cây dưới ngưỡng đều đã có yêu cầu nhập đang mở đủ số lượng ({$codes}): theo dõi các phiếu đó thay vì lập thêm.");
        }

        return $this->createRequest($user, $items, ['reason' => 'Tự động đề xuất từ cây dưới ngưỡng tồn kho (đã trừ hàng đang đặt dở)']);
    }

    /**
     * Duyệt (4 mắt): người duyệt khác người tạo, được giảm số lượng từng dòng (0 = bỏ dòng) và chốt đơn giá nhập duyệt.
     *
     * @param  array<int, int>  $approvedQuantities  purchase_request_item_id => số duyệt
     * @param  array<int, int>  $approvedCosts  purchase_request_item_id => đơn giá nhập chốt
     */
    public function approve(PurchaseRequest $pr, User $by, array $approvedQuantities = [], array $approvedCosts = []): void
    {
        DB::transaction(function () use ($pr, $by, $approvedQuantities, $approvedCosts) {
            $pr = PurchaseRequest::lockForUpdate()->findOrFail($pr->id);
            $this->assertCanTransition($pr, PurchaseRequestStatus::Approved, $by);

            $total = 0;
            $kept = 0;
            foreach ($pr->items()->with('plant')->lockForUpdate()->get() as $item) {
                $qty = array_key_exists($item->id, $approvedQuantities) ? (int) $approvedQuantities[$item->id] : $item->quantity_requested;
                if ($qty < 0 || $qty > $item->quantity_requested) {
                    throw new BusinessException("Số duyệt của dòng #{$item->id} phải từ 0 đến {$item->quantity_requested}.");
                }
                $cost = array_key_exists($item->id, $approvedCosts) ? (int) $approvedCosts[$item->id] : (int) $item->estimated_unit_cost;
                if ($qty > 0 && $cost < 1) {
                    $cost = max(1, (int) ($item->plant?->cost_price ?? 0));
                }
                if ($cost < 0) {
                    throw new BusinessException("Đơn giá duyệt của dòng #{$item->id} không được âm.");
                }
                $item->update(['quantity_approved' => $qty, 'estimated_unit_cost' => $cost]);
                $total += $qty * $cost;
                $kept += $qty > 0 ? 1 : 0;
            }
            if ($kept === 0) {
                throw new BusinessException('Không duyệt dòng nào: hãy dùng "Từ chối" thay vì duyệt 0.');
            }
            $pr->update(['status' => PurchaseRequestStatus::Approved, 'approved_by' => $by->id, 'approved_at' => now(), 'estimated_total' => $total]);
            $this->notices->notify($pr->requested_by, 'purchase', "Yêu cầu nhập {$pr->code} đã được duyệt",   // báo người lập (sau commit)
                'Bước tiếp: gửi đơn cho nhà cung cấp rồi bấm "Đã đặt hàng với NCC".', route('admin.purchase-requests.show', $pr, false));
        }, 3);
    }

    /** Đặt hàng với nhà cung cấp (khâu tác nghiệp của NV kho; quản trị viên chỉ duyệt / từ chối / hủy). */
    public function markOrdered(PurchaseRequest $pr, Supplier $supplier, User $by): void
    {
        if ($by->isAdmin()) {
            throw new BusinessException('Quản trị viên chỉ duyệt yêu cầu nhập; việc đặt hàng nhà cung cấp do NV kho thực hiện.');
        }
        if (! $supplier->is_active) {
            throw new BusinessException('Nhà cung cấp đang ngừng hợp tác.');
        }
        $this->transition($pr, PurchaseRequestStatus::Ordered, $by, null, ['supplier_id' => $supplier->id]);
    }

    /**
     * Chuyển trạng thái thủ công: gửi duyệt, trả về nháp, từ chối, hủy, đóng (chấp nhận nhận thiếu).
     *
     * @param  array<string, mixed>  $extra
     */
    public function transition(PurchaseRequest $pr, PurchaseRequestStatus $to, User $by, ?string $reason = null, array $extra = []): void
    {
        if ($to === PurchaseRequestStatus::Approved) {
            $this->approve($pr, $by);

            return;
        }
        DB::transaction(function () use ($pr, $to, $by, $reason, $extra) {
            $pr = PurchaseRequest::lockForUpdate()->findOrFail($pr->id);
            $this->assertCanTransition($pr, $to, $by);

            $data = ['status' => $to] + $extra;
            if ($to === PurchaseRequestStatus::Submitted) {
                if (! $pr->items()->exists()) {
                    throw new BusinessException('Yêu cầu chưa có dòng hàng nào.');
                }
                $data['submitted_at'] = now();
            }
            if (in_array($to, [PurchaseRequestStatus::Rejected, PurchaseRequestStatus::Cancelled], true) || $pr->status === PurchaseRequestStatus::PartiallyReceived) {
                if (trim((string) $reason) === '') {
                    throw new BusinessException('Phải ghi lý do.');
                }
                $data['rejected_reason'] = mb_substr((string) $reason, 0, 255);
            }
            if ($to === PurchaseRequestStatus::Cancelled && GoodsReceipt::where('purchase_request_id', $pr->id)->where('status', GoodsReceiptStatus::Draft->value)->exists()) {
                throw new BusinessException('Còn phiếu nhập nháp của yêu cầu này: hãy hủy phiếu trước.');
            }
            $pr->update($data);
            if ($to === PurchaseRequestStatus::Rejected) {                  // báo người lập (sau commit)
                $this->notices->notify($pr->requested_by, 'purchase', "Yêu cầu nhập {$pr->code} bị từ chối",
                    'Lý do: '.$data['rejected_reason'], route('admin.purchase-requests.show', $pr, false));
            }
        }, 3);
    }

    private function assertCanTransition(PurchaseRequest $pr, PurchaseRequestStatus $to, User $by): void
    {
        if ($by->isAdmin() && in_array($to, [PurchaseRequestStatus::Submitted, PurchaseRequestStatus::Draft, PurchaseRequestStatus::Received], true)) {
            throw new BusinessException('Quản trị viên chỉ duyệt / từ chối hoặc hủy yêu cầu nhập; các bước lập, gửi duyệt và nhận hàng do NV kho thực hiện.');
        }
        if (! $pr->status->canTransitionTo($to)) {
            throw new BusinessException("Không thể chuyển yêu cầu {$pr->code} từ \"{$pr->status->label()}\" sang \"{$to->label()}\".");
        }
        if (in_array($to, [PurchaseRequestStatus::Approved, PurchaseRequestStatus::Rejected], true) && $pr->requested_by === $by->id) {
            throw new BusinessException('Người tạo yêu cầu không được tự duyệt / từ chối (nguyên tắc 4 mắt).');
        }
    }

    // ================================================================ PHIẾU NHẬP

    /**
     * Lập phiếu nhập (nháp). Chưa đổi kho.
     *
     * @param  array<int, array{quantity_received:int, quantity_rejected?:int, unit_cost:int, note?:?string}>  $lines  plant_id => ...
     */
    public function createReceipt(User $by, Supplier $supplier, ?PurchaseRequest $pr, array $lines, ?string $invoiceNo = null, ?string $note = null): GoodsReceipt
    {
        if (! $supplier->is_active) {
            throw new BusinessException('Nhà cung cấp đang ngừng hợp tác.');
        }
        if ($by->isAdmin()) {                                               // quản trị viên chỉ duyệt YCN hoặc bấm Nhập kho phiếu lẻ; không lập phiếu nhập
            throw new BusinessException('Phiếu nhập kho do NV kho lập khi hàng về; quản trị viên không lập phiếu nhập.');
        }
        $lines = array_filter($lines, fn ($l) => $l['quantity_received'] + ($l['quantity_rejected'] ?? 0) > 0);
        if ($lines === []) {
            throw new BusinessException('Phiếu nhập phải có ít nhất 1 dòng có số lượng.');
        }

        return DB::transaction(function () use ($by, $supplier, $pr, $lines, $invoiceNo, $note) {
            $pr = $pr !== null ? $this->lockReceivableRequest($pr, $supplier) : null;
            $prItems = $pr !== null ? $pr->items()->get()->keyBy('plant_id') : collect();
            if ($pr !== null) {
                foreach ($lines as $plantId => &$line) {
                    if (! isset($line['unit_cost']) || $line['unit_cost'] === null) {
                        $line['unit_cost'] = (int) ($prItems->get($plantId)?->estimated_unit_cost ?? 0);
                    }
                }
                unset($line);
            }
            $this->assertReceiptLines($lines, $pr, $prItems);

            $receipt = $this->codes->create('PN', 'goods_receipts', fn (string $code) => GoodsReceipt::create([
                'code' => $code, 'purchase_request_id' => $pr?->id, 'supplier_id' => $supplier->id,
                'status' => GoodsReceiptStatus::Draft, 'supplier_invoice_no' => $invoiceNo, 'received_by' => $by->id, 'note' => $note,
            ]));
            $total = 0;
            foreach ($lines as $plantId => $l) {
                $receipt->items()->create([
                    'plant_id' => $plantId, 'purchase_request_item_id' => $pr ? $prItems[$plantId]->id : null,
                    'quantity_received' => (int) $l['quantity_received'], 'quantity_rejected' => (int) ($l['quantity_rejected'] ?? 0),
                    'unit_cost' => (int) $l['unit_cost'], 'note' => $l['note'] ?? null,
                ]);
                $total += (int) $l['quantity_received'] * (int) $l['unit_cost'];
            }
            $receipt->update(['total_cost' => $total]);

            return $receipt;
        }, 3);
    }

    /** Khóa yêu cầu nhập của phiếu: phải đang nhận được hàng và phiếu phải đúng nhà cung cấp đã đặt hàng (chọn 1 lần, 30/11). */
    private function lockReceivableRequest(PurchaseRequest $pr, Supplier $supplier): PurchaseRequest
    {
        $pr = PurchaseRequest::lockForUpdate()->findOrFail($pr->id);
        if (! $pr->status->isReceivable()) {
            throw new BusinessException("Yêu cầu {$pr->code} đang \"{$pr->status->label()}\", không lập phiếu nhập được"
                .($pr->status === PurchaseRequestStatus::Approved ? ': chọn nhà cung cấp và bấm "Đã đặt hàng với NCC" trên trang yêu cầu trước.' : '.'));
        }
        if ($pr->supplier_id !== $supplier->id) {
            throw new BusinessException("Phiếu nhập theo yêu cầu {$pr->code} phải đúng nhà cung cấp đã đặt hàng.");
        }

        return $pr;
    }

    /**
     * Kiểm từng dòng phiếu nhập: cây có thật, số không âm, giá nhập > 0 (giá 0 kéo giá vốn bình quân xuống, lãi gộp ảo),
     * phiếu theo yêu cầu thì chỉ cây trong yêu cầu và không vượt số còn phải nhận.
     *
     * @param  array<int, array{quantity_received:int, quantity_rejected?:int, unit_cost:int, note?:?string}>  $lines  plant_id => ...
     * @param  Collection<int, PurchaseRequestItem>  $prItems  theo plant_id
     */
    private function assertReceiptLines(array $lines, ?PurchaseRequest $pr, Collection $prItems): void
    {
        $plants = Plant::whereIn('id', array_keys($lines))->get()->keyBy('id');
        foreach ($lines as $plantId => $l) {
            if (! $plants->has($plantId)) {
                throw new BusinessException('Có cây không tồn tại hoặc đã bị xóa.');
            }
            if ((int) $l['quantity_received'] < 0 || (int) ($l['quantity_rejected'] ?? 0) < 0 || (int) $l['unit_cost'] < 0) {
                throw new BusinessException('Số lượng và đơn giá không được âm.');
            }
            if ((int) $l['quantity_received'] > 0 && (int) $l['unit_cost'] < 1) {
                throw new BusinessException("Cây \"{$plants[$plantId]->name}\": nhập giá nhập mỗi cây (lớn hơn 0đ).");
            }
            if ($pr) {
                $item = $prItems->get($plantId) ?? throw new BusinessException("Cây \"{$plants[$plantId]->name}\" không có trong yêu cầu {$pr->code}.");
                if ((int) $l['quantity_received'] > $item->remaining) {
                    throw new BusinessException("Cây \"{$plants[$plantId]->name}\": nhận {$l['quantity_received']} vượt số còn phải nhận ({$item->remaining}).");
                }
            }
        }
    }

    /** Hoàn tất phiếu nhập: cộng kho, ghi sổ kho, cập nhật giá vốn, số đã nhận và trạng thái yêu cầu. */
    public function completeReceipt(GoodsReceipt $receipt, ?User $by = null): void
    {
        DB::transaction(function () use ($receipt, $by) {
            $receipt = GoodsReceipt::lockForUpdate()->findOrFail($receipt->id);
            if ($receipt->status !== GoodsReceiptStatus::Draft) {
                throw new BusinessException('Phiếu nhập đã được xử lý.');
            }
            $this->assertCanComplete($receipt, $by);

            // Khóa yêu cầu TRƯỚC cây / dòng yêu cầu (cùng thứ tự với duyệt / hủy yêu cầu)
            $pr = $receipt->purchase_request_id ? PurchaseRequest::lockForUpdate()->findOrFail($receipt->purchase_request_id) : null;
            if ($pr && ! $pr->status->isReceivable()) {
                throw new BusinessException("Yêu cầu {$pr->code} đang \"{$pr->status->label()}\", không nhập kho được.");
            }

            $items = $receipt->items()->orderBy('plant_id')->get();
            $plants = $this->inventory->lockPlants($items->pluck('plant_id')->all());

            $total = 0;
            foreach ($items as $item) {
                if ($item->purchase_request_item_id) {
                    $pri = PurchaseRequestItem::lockForUpdate()->findOrFail($item->purchase_request_item_id);
                    if ($item->quantity_received > $pri->remaining) {   // phiếu khác đã nhập trước
                        throw new BusinessException("Số nhập của \"{$plants[$item->plant_id]->name}\" vượt số còn phải nhận ({$pri->remaining}).");
                    }
                    $pri->increment('quantity_received', $item->quantity_received);
                }
                if ($item->quantity_received > 0) {
                    $this->inventory->move($plants[$item->plant_id], StockMovementType::PurchaseReceipt, $item->quantity_received,
                        receiptItem: $item, unitCost: $item->unit_cost, note: "Nhập kho {$receipt->code}", by: $by?->id);
                }
                $total += $item->quantity_received * $item->unit_cost;
            }

            $receipt->update(['status' => GoodsReceiptStatus::Completed, 'received_at' => now(), 'total_cost' => $total]);

            if ($pr) {
                $done = $pr->items()->get()->every(fn ($i) => $i->remaining === 0);
                $pr->update(['status' => $done ? PurchaseRequestStatus::Received : PurchaseRequestStatus::PartiallyReceived]);
            }
            $this->margins->alertIfUnprofitable($plants, $receipt->code);      // giá vốn mới >= giá bán / giá sale -> báo quản trị viên
            if ($by !== null && $by->id !== $receipt->received_by) {            // người khác (quản trị viên) nhập kho hộ phiếu lẻ: báo người lập
                $this->notices->notify($receipt->received_by, 'receipt', "Phiếu nhập {$receipt->code} đã được nhập kho",
                    'Hàng đã vào kho, chậu đã được phát mã: in tem rồi dán lên chậu.', route('admin.goods-receipts.show', $receipt, false));
            }
        }, 3);
    }

    /**
     * Phiếu nhập KHÔNG kèm yêu cầu nhập chưa qua ai duyệt: phải do một quản trị viên KHÁC người lập bấm nhập kho
     * (nguyên tắc 4 mắt, góp ý 30/11). Phiếu theo yêu cầu đã duyệt thì người lập nhập kho được như cũ.
     * Dòng nhập có giá 0 (phiếu nháp lập trước khi có luật giá > 0) cũng bị chặn ở đây.
     */
    private function assertCanComplete(GoodsReceipt $receipt, ?User $user): void
    {
        if ($receipt->items()->where('quantity_received', '>', 0)->where('unit_cost', '<', 1)->exists()) {
            throw new BusinessException("Phiếu {$receipt->code} có dòng giá nhập 0đ: hủy phiếu và lập lại với giá nhập đúng.");
        }
        if ($receipt->purchase_request_id !== null) {
            if ($user !== null && $user->isAdmin()) {
                throw new BusinessException('Phiếu nhập theo yêu cầu đã duyệt do NV kho kiểm hàng và bấm nhập kho.');
            }

            return;
        }
        if ($user === null || ! $user->isAdmin()) {
            throw new BusinessException("Phiếu {$receipt->code} không theo yêu cầu nhập nào: cần quản trị viên kiểm rồi bấm nhập kho.");
        }
        if ($user->id === $receipt->received_by) {
            throw new BusinessException('Người lập phiếu nhập không theo yêu cầu không được tự nhập kho (nguyên tắc 4 mắt): nhờ quản trị viên khác.');
        }
    }

    /** Ai được bấm "Nhập kho" cho phiếu nháp này (để trang phiếu ẩn / hiện nút). */
    public function canComplete(GoodsReceipt $receipt, User $user): bool
    {
        return $receipt->purchase_request_id !== null ? ! $user->isAdmin() : ($user->isAdmin() && $user->id !== $receipt->received_by);
    }

    public function cancelReceipt(GoodsReceipt $receipt): void
    {
        DB::transaction(function () use ($receipt) {
            $receipt = GoodsReceipt::lockForUpdate()->findOrFail($receipt->id);
            if ($receipt->status !== GoodsReceiptStatus::Draft) {
                throw new BusinessException('Chỉ hủy được phiếu nhập nháp. Phiếu đã nhập kho thì lập "Điều chỉnh nhập / trả NCC" từ trang phiếu.');
            }
            $receipt->update(['status' => GoodsReceiptStatus::Cancelled]);
        }, 3);
    }
}
