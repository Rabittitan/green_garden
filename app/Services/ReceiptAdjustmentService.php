<?php

namespace App\Services;

use App\Enums\GoodsReceiptStatus;
use App\Enums\PlantUnitStatus;
use App\Enums\PurchaseRequestStatus;
use App\Enums\ReceiptAdjustmentKind;
use App\Enums\ReceiptAdjustmentStatus;
use App\Enums\StockMovementType;
use App\Exceptions\BusinessException;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\Plant;
use App\Models\PlantUnit;
use App\Models\PurchaseRequest;
use App\Models\PurchaseRequestItem;
use App\Models\ReceiptAdjustment;
use App\Models\ReceiptAdjustmentItem;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Pricing\MarginGuardService;
use App\Support\UnitCode;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Phiếu điều chỉnh nhập / trả hàng nhà cung cấp (góp ý 30/11: phiếu nhập đã nhập kho trước đây không sửa đúng cách được,
 * kiểm kê lại ghi chậu nhập thừa thành "thất lạc"; chưa có luồng trả NCC). Gắn đúng 1 phiếu nhập đã nhập kho:
 *
 *  - Trả NCC (return): quét từng chậu của phiếu nhập đang trong kho -> bút toán supplier_return −1 theo giá nhập của lô,
 *    chậu thành "đã trả NCC". Phiếu nhập giữ nguyên (hàng đã về rồi mới trả).
 *  - Nhập thừa (excess): chậu ghi nhập nhưng không có thật -> bút toán receipt_correction −1, chậu "hủy mã";
 *    phiếu nhập ghi số đã bớt (quantity_corrected), yêu cầu nhập trừ lại số đã nhận (còn phải nhận thì nhận nốt / đóng yêu cầu).
 *  - Sửa giá nhập (price): giá đúng cho 1 dòng phiếu nhập; giá vốn bình quân tính lại cho số chậu của dòng còn trong kho.
 *  - Sửa nhà cung cấp: chỉ phiếu nhập KHÔNG theo yêu cầu (phiếu theo yêu cầu dùng NCC của bước "Đặt hàng nhà cung cấp").
 *
 * Nhân viên nhóm Nhập hàng (hoặc quản trị viên) lập; quản trị viên KHÁC người lập duyệt mới đổi kho / giá / phiếu nhập
 * (DB CHECK chk_ra_four_eyes). Chậu trong phiếu chờ duyệt bị giữ như phiếu báo lỗi (PlantUnitService::heldBy).
 * Mỗi phiếu nhập tối đa 1 phiếu điều chỉnh chờ duyệt (UNIQUE uq_ra_pending).
 *
 * THỨ TỰ KHÓA: goods_receipts -> receipt_adjustments -> purchase_requests -> plants (id tăng) -> purchase_request_items -> plant_units (id tăng)
 * (cùng chiều với nhập kho: phiếu nhập -> yêu cầu -> cây -> dòng yêu cầu; chậu luôn khóa sau cây).
 */
class ReceiptAdjustmentService
{
    public function __construct(
        private InventoryService $inventory,
        private DocumentCodeService $codes,
        private StaffNoticeService $notices,
        private MarginGuardService $margins,
    ) {}

    /**
     * @param  array<string, array{kind?: string, note?: string|null}>  $pots  mã chậu (quét / gõ) => return | excess + ghi chú
     * @param  array<int|string, int|string|null>  $prices  id dòng phiếu nhập => giá nhập đúng (trống = không đổi)
     */
    public function create(User $by, GoodsReceipt $receipt, array $pots, array $prices, ?int $newSupplierId, string $reason): ReceiptAdjustment
    {
        if ($by->isAdmin()) {                                               // 1 quản trị viên (01/12): người duyệt phải khác người lập
            throw new BusinessException('Quản trị viên chỉ duyệt phiếu điều chỉnh nhập. NV kho lập phiếu từ trang phiếu nhập.');
        }
        $reason = trim($reason);
        if ($reason === '') {
            throw new BusinessException('Ghi lý do điều chỉnh (vd: NCC giao thiếu 2 chậu, hóa đơn ghi giá khác).');
        }
        $byCode = $this->parsePots($pots);

        return DB::transaction(function () use ($by, $receipt, $byCode, $prices, $newSupplierId, $reason) {
            $gr = $this->lockAdjustableReceipt($receipt);
            /** @var Collection<int, GoodsReceiptItem> $lines */
            $lines = $gr->items()->with('plant')->get()->keyBy('id');
            $priceLines = $this->priceChanges($gr, $lines, $prices);
            $newSupplier = $this->supplierChange($gr, $newSupplierId);
            if ($byCode === [] && $priceLines === [] && $newSupplier === null) {
                throw new BusinessException('Phiếu chưa có thay đổi nào: quét chậu trả NCC / nhập thừa, sửa giá nhập hoặc chọn nhà cung cấp đúng.');
            }
            $units = $this->lockReceiptPots($gr, $lines, array_keys($byCode), array_map(fn (int $id) => $lines[$id]->plant_id, array_keys($priceLines)));

            return $this->codes->create('DC', 'receipt_adjustments',
                function (string $code) use ($by, $gr, $reason, $newSupplier, $priceLines, $byCode, $lines, $units) {
                    $adj = new ReceiptAdjustment(['code' => $code, 'goods_receipt_id' => $gr->id, 'reason' => $reason,
                        'old_supplier_id' => $newSupplier !== null ? $gr->supplier_id : null, 'new_supplier_id' => $newSupplier?->id]);
                    $adj->created_by = $by->id;
                    $adj->status = ReceiptAdjustmentStatus::Submitted;
                    $adj->save();
                    foreach ($priceLines as $itemId => $cost) {
                        $line = $lines[$itemId];
                        $adj->items()->create(['goods_receipt_item_id' => $line->id, 'plant_id' => $line->plant_id, 'kind' => ReceiptAdjustmentKind::Price,
                            'old_unit_cost' => $line->unit_cost, 'new_unit_cost' => $cost]);
                    }
                    foreach ($byCode as $unitCode => $l) {
                        $u = $units[$unitCode];
                        $line = $lines[(int) $u->goods_receipt_item_id];
                        $adj->items()->create(['goods_receipt_item_id' => $line->id, 'plant_id' => $u->plant_id, 'kind' => $l['kind'],
                            'plant_unit_id' => $u->id, 'old_unit_cost' => $line->unit_cost, 'note' => $l['note']]);
                    }

                    return $adj;
                });
        }, 3);
    }

    /**
     * Mã chậu quét / gõ -> loại (trả NCC / nhập thừa) + ghi chú. Mã sai hoặc chưa chọn loại thì báo ngay, trước khi mở transaction.
     *
     * @param  array<string, array{kind?: string, note?: string|null}>  $pots
     * @return array<string, array{kind: ReceiptAdjustmentKind, note: string|null}>
     */
    private function parsePots(array $pots): array
    {
        $byCode = [];
        foreach ($pots as $raw => $line) {
            $code = UnitCode::normalize((string) $raw) ?? throw new BusinessException("\"{$raw}\" không phải mã chậu hợp lệ.");
            $kind = ReceiptAdjustmentKind::tryFrom((string) ($line['kind'] ?? ''));
            if ($kind === null || ! in_array($kind, ReceiptAdjustmentKind::perPot(), true)) {
                throw new BusinessException('Chọn "Trả nhà cung cấp" hoặc "Nhập thừa" cho chậu '.UnitCode::format($code).'.');
            }
            $byCode[$code] = ['kind' => $kind, 'note' => isset($line['note']) && trim((string) $line['note']) !== '' ? trim((string) $line['note']) : null];
        }

        return $byCode;
    }

    /** Khóa phiếu nhập: phải đã nhập kho và chưa có phiếu điều chỉnh nào chờ duyệt (UNIQUE uq_ra_pending là lưới cuối). */
    private function lockAdjustableReceipt(GoodsReceipt $receipt): GoodsReceipt
    {
        $gr = GoodsReceipt::whereKey($receipt->id)->lockForUpdate()->firstOrFail();
        if ($gr->status !== GoodsReceiptStatus::Completed) {
            throw new BusinessException("Phiếu {$gr->code} chưa nhập kho: phiếu nháp thì hủy và lập lại, không cần điều chỉnh.");
        }
        $pending = ReceiptAdjustment::where('goods_receipt_id', $gr->id)->where('status', ReceiptAdjustmentStatus::Submitted->value)->value('code');
        if ($pending !== null) {
            throw new BusinessException("Phiếu nhập {$gr->code} đang có phiếu điều chỉnh {$pending} chờ duyệt: xử lý phiếu đó trước.");
        }

        return $gr;
    }

    /**
     * Dòng sửa giá: id dòng phiếu nhập => giá nhập đúng (bỏ ô trống và giá không đổi).
     *
     * @param  Collection<int, GoodsReceiptItem>  $lines
     * @param  array<int|string, int|string|null>  $prices
     * @return array<int, int>
     */
    private function priceChanges(GoodsReceipt $gr, Collection $lines, array $prices): array
    {
        $priceLines = [];
        foreach ($prices as $itemId => $cost) {
            if ($cost === null || $cost === '') {
                continue;
            }
            $line = $lines->get((int) $itemId) ?? throw new BusinessException("Dòng giá không thuộc phiếu nhập {$gr->code}.");
            if ((int) $cost < 1) {
                throw new BusinessException("Cây \"{$line->plant->name}\": giá nhập đúng phải lớn hơn 0đ.");
            }
            if ((int) $cost !== $line->unit_cost) {
                $priceLines[$line->id] = (int) $cost;
            }
        }

        return $priceLines;
    }

    /** Nhà cung cấp đúng (chỉ phiếu nhập KHÔNG theo yêu cầu nhập); null = không đổi. */
    private function supplierChange(GoodsReceipt $gr, ?int $newSupplierId): ?Supplier
    {
        if ($newSupplierId === null || $newSupplierId === $gr->supplier_id) {
            return null;
        }
        if ($gr->purchase_request_id !== null) {
            throw new BusinessException("Phiếu {$gr->code} theo yêu cầu nhập: nhà cung cấp lấy theo bước đặt hàng của yêu cầu (\"Đã đặt hàng với NCC\"), không sửa ở đây.");
        }

        return Supplier::find($newSupplierId) ?? throw new BusinessException('Nhà cung cấp không tồn tại.');
    }

    /**
     * Khóa cây (của chậu quét + của dòng sửa giá, id tăng) rồi chậu (id tăng), sau đó mới kiểm: quét giao / phiếu khác chạy song song
     * không lọt. Chậu phải thuộc phiếu nhập này, đang trong kho và không bị phiếu chờ duyệt nào giữ.
     *
     * @param  Collection<int, GoodsReceiptItem>  $lines
     * @param  list<string>  $codes
     * @param  list<int>  $pricePlantIds
     * @return Collection<string, PlantUnit> keyBy code
     */
    private function lockReceiptPots(GoodsReceipt $gr, Collection $lines, array $codes, array $pricePlantIds): Collection
    {
        $found = PlantUnit::whereIn('code', $codes)->get(['id', 'plant_id', 'code']);
        $this->inventory->lockPlants([...$found->pluck('plant_id')->all(), ...$pricePlantIds]);
        $units = PlantUnit::whereIn('id', $found->modelKeys())->orderBy('id')->lockForUpdate()->get()->keyBy('code');
        foreach ($codes as $code) {
            $u = $units->get($code) ?? throw new BusinessException('Không có chậu nào mang mã '.UnitCode::format((string) $code).'.');
            if ($u->goods_receipt_item_id === null || ! $lines->has($u->goods_receipt_item_id)) {
                throw new BusinessException('Chậu '.$u->displayCode()." không thuộc phiếu nhập {$gr->code}.");
            }
            if ($u->status !== PlantUnitStatus::InStock) {
                throw new BusinessException('Chậu '.$u->displayCode().' đang "'.$u->status->label().'": chỉ trả / bớt chậu đang trong kho.');
            }
        }
        $held = PlantUnitService::heldBy(array_map('intval', $units->modelKeys()));
        foreach ($units as $u) {
            if (isset($held[$u->id])) {
                throw new BusinessException('Chậu '.$u->displayCode()." đang chờ xử lý trong phiếu {$held[$u->id]}.");
            }
        }

        return $units;
    }

    public function approve(ReceiptAdjustment $adjustment, User $admin): ReceiptAdjustment
    {
        if (! $admin->isAdmin()) {
            throw new BusinessException('Chỉ quản trị viên duyệt phiếu điều chỉnh nhập.');
        }

        return DB::transaction(function () use ($adjustment, $admin) {
            [$gr, $adj] = $this->lockSubmitted($adjustment);
            if ($adj->created_by === $admin->id) {
                throw new BusinessException('Người lập phiếu không được tự duyệt.');
            }
            $items = $adj->items()->get();
            /** @var Collection<int, GoodsReceiptItem> $lines */
            $lines = $gr->items()->get()->keyBy('id');
            $excess = $items->where('kind', ReceiptAdjustmentKind::Excess);
            $pr = $gr->purchase_request_id !== null && $excess->isNotEmpty()
                ? PurchaseRequest::whereKey($gr->purchase_request_id)->lockForUpdate()->firstOrFail() : null;
            $plants = $this->inventory->lockPlants($items->pluck('plant_id')->all());
            $prItemIds = $excess->map(fn (ReceiptAdjustmentItem $i) => $lines[$i->goods_receipt_item_id]->purchase_request_item_id)->filter()->unique()->all();
            $prItems = $pr !== null
                ? PurchaseRequestItem::whereIn('id', $prItemIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id') : new Collection;
            $units = PlantUnit::whereIn('id', $items->pluck('plant_unit_id')->filter()->all())->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            $this->applyPriceFixes($items, $lines, $plants);      // 1) sửa giá trước: chậu trả / bớt trong cùng phiếu được rút ra theo giá đúng
            $reserved = InventoryService::reservedQuantities($plants->keys()->all());

            // 2) Chậu trả NCC / nhập thừa (cây id tăng, chậu id tăng)
            foreach ($items->whereIn('kind', ReceiptAdjustmentKind::perPot())->sortBy([['plant_id', 'asc'], ['plant_unit_id', 'asc']]) as $item) {
                /** @var PlantUnit $unit */
                $unit = $units[$item->plant_unit_id];
                if ($unit->status !== PlantUnitStatus::InStock) {
                    throw new BusinessException('Chậu '.$unit->displayCode().' đã "'.$unit->status->label().'" sau khi lập phiếu. Từ chối phiếu này rồi lập lại.');
                }
                $plant = $plants[$item->plant_id];
                if ($plant->stock - ($reserved[$plant->id] ?? 0) < 1) {
                    throw new BusinessException("Mọi chậu \"{$plant->name}\" trên kệ đều đã có đơn đặt. Hủy / đổi đơn đó trước khi trả / bớt chậu.");
                }
                $line = $lines[$item->goods_receipt_item_id];
                $before = $plant->cost_price;
                [$type, $what] = $item->kind === ReceiptAdjustmentKind::Return
                    ? [StockMovementType::SupplierReturn, "trả NCC hàng của phiếu nhập {$gr->code}"]
                    : [StockMovementType::ReceiptCorrection, "bớt chậu ghi thừa ở phiếu nhập {$gr->code}"];
                $this->inventory->move($plant, $type, -1, unitCost: $line->unit_cost, note: "Phiếu điều chỉnh {$adj->code}: {$what}",
                    by: $admin->id, units: new Collection([$unit]), adjustmentItem: $item);
                $item->forceFill(['applied_qty' => 1, 'avg_cost_before' => $before, 'avg_cost_after' => $plant->cost_price])->save();
                if ($item->kind === ReceiptAdjustmentKind::Excess) {
                    $line->quantity_corrected++;
                    if ($line->purchase_request_item_id !== null && $prItems->has($line->purchase_request_item_id)) {
                        $prItems[$line->purchase_request_item_id]->decrement('quantity_received');
                    }
                }
            }

            $this->saveReceipt($gr, $lines, $adj);
            $this->reopenRequestIfShort($pr);
            $adj->forceFill(['status' => ReceiptAdjustmentStatus::Approved, 'decided_by' => $admin->id, 'decided_at' => now()])->save();
            $this->margins->alertIfUnprofitable($plants, $adj->code);           // sửa giá nhập làm giá vốn >= giá bán / sale -> báo quản trị viên
            $this->notices->notify($adj->created_by, 'adjustment', "Phiếu điều chỉnh {$adj->code} đã được duyệt",   // báo người lập
                'Kho, giá vốn và phiếu nhập đã được điều chỉnh.', route('admin.receipt-adjustments.show', $adj, false));

            return $adj;
        }, 3);
    }

    /**
     * Sửa giá nhập: tính lại giá vốn cho số chậu của dòng còn trong kho (đơn đã bán giữ giá vốn lúc bán), ghi lại giá vốn trước / sau.
     *
     * @param  Collection<int, ReceiptAdjustmentItem>  $items
     * @param  Collection<int, GoodsReceiptItem>  $lines
     * @param  Collection<int, Plant>  $plants  đã khóa
     */
    private function applyPriceFixes(Collection $items, Collection $lines, Collection $plants): void
    {
        foreach ($items->where('kind', ReceiptAdjustmentKind::Price)->sortBy('plant_id') as $item) {
            $line = $lines[$item->goods_receipt_item_id];
            $line->unit_cost = (int) $item->new_unit_cost;
            $line->save();
            $onShelf = PlantUnit::where('goods_receipt_item_id', $line->id)->where('status', PlantUnitStatus::InStock->value)->count();
            $plant = $plants[$item->plant_id];
            [$before, $after] = $this->inventory->revalue($plant, $onShelf, (int) $item->new_unit_cost - $item->old_unit_cost);
            $item->forceFill(['applied_qty' => min($onShelf, $plant->stock), 'avg_cost_before' => $before, 'avg_cost_after' => $after])->save();
        }
    }

    /**
     * Phiếu nhập sau điều chỉnh: lưu các dòng đã đổi (giá, số bớt), tính lại tổng tiền, đổi nhà cung cấp nếu phiếu có sửa.
     *
     * @param  Collection<int, GoodsReceiptItem>  $lines
     */
    private function saveReceipt(GoodsReceipt $gr, Collection $lines, ReceiptAdjustment $adj): void
    {
        foreach ($lines as $line) {
            if ($line->isDirty()) {
                $line->save();
            }
        }
        $gr->total_cost = (int) $lines->sum(fn (GoodsReceiptItem $l) => $l->netReceived() * $l->unit_cost);
        if ($adj->new_supplier_id !== null) {
            $gr->supplier_id = $adj->new_supplier_id;
        }
        $gr->save();
    }

    /** Yêu cầu nhập bị bớt số đã nhận: còn phải nhận thì về "Đã nhận một phần" (nhận nốt hoặc đóng yêu cầu). */
    private function reopenRequestIfShort(?PurchaseRequest $pr): void
    {
        if ($pr !== null && in_array($pr->status, [PurchaseRequestStatus::Received, PurchaseRequestStatus::PartiallyReceived], true)) {
            $done = $pr->items()->get()->every(fn (PurchaseRequestItem $i) => $i->remaining === 0);
            $pr->update(['status' => $done ? PurchaseRequestStatus::Received : PurchaseRequestStatus::PartiallyReceived]);
        }
    }

    public function reject(ReceiptAdjustment $adjustment, User $admin, string $reason): ReceiptAdjustment
    {
        if (! $admin->isAdmin()) {
            throw new BusinessException('Chỉ quản trị viên từ chối phiếu điều chỉnh nhập.');
        }

        return DB::transaction(function () use ($adjustment, $admin, $reason) {
            [, $adj] = $this->lockSubmitted($adjustment);
            if ($adj->created_by === $admin->id) {
                throw new BusinessException('Người lập phiếu không được tự xử lý phiếu của mình.');
            }
            $adj->forceFill(['status' => ReceiptAdjustmentStatus::Rejected, 'decided_by' => $admin->id, 'decided_at' => now(), 'reject_reason' => $reason])->save();
            $this->notices->notify($adj->created_by, 'adjustment', "Phiếu điều chỉnh {$adj->code} bị từ chối",
                'Lý do: '.$reason.'. Các chậu đã được thả ra.', route('admin.receipt-adjustments.show', $adj, false));

            return $adj;
        }, 3);
    }

    /**
     * Khóa phiếu nhập rồi phiếu điều chỉnh (cùng thứ tự với lúc lập phiếu), phiếu phải còn chờ duyệt.
     *
     * @return array{0: GoodsReceipt, 1: ReceiptAdjustment}
     */
    private function lockSubmitted(ReceiptAdjustment $adjustment): array
    {
        $receiptId = ReceiptAdjustment::whereKey($adjustment->id)->value('goods_receipt_id') ?? throw new BusinessException('Phiếu điều chỉnh không tồn tại.');
        $gr = GoodsReceipt::whereKey($receiptId)->lockForUpdate()->firstOrFail();
        $adj = ReceiptAdjustment::whereKey($adjustment->id)->lockForUpdate()->firstOrFail();
        if ($adj->status !== ReceiptAdjustmentStatus::Submitted) {
            throw new BusinessException("Phiếu {$adj->code} đã được xử lý ({$adj->statusLabel()}).");
        }

        return [$gr, $adj];
    }
}
