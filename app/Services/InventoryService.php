<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\PlantUnitEventType;
use App\Enums\PlantUnitStatus;
use App\Enums\StockMovementType;
use App\Exceptions\BusinessException;
use App\Models\DefectReportItem;
use App\Models\GoodsReceiptItem;
use App\Models\OrderItem;
use App\Models\Plant;
use App\Models\PlantUnit;
use App\Models\ReceiptAdjustmentItem;
use App\Models\StockCountItem;
use App\Models\StockMovement;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * CỬA DUY NHẤT thay đổi tồn kho.
 *
 * Quy tắc:
 *  - Mỗi thay đổi plants.stock = đúng 1 dòng stock_movements, trong CÙNG transaction.
 *  - Cây phải được KHÓA DÒNG trước khi đổi (lockPlants), theo thứ tự id tăng dần
 *    để các giao dịch song song không deadlock.
 *  - Nhập hàng cập nhật giá vốn bình quân gia quyền; trả NCC / bớt nhập thừa rút ra đúng giá nhập của lô đó (đảo lại phần đã cộng);
 *    sửa giá nhập tính lại giá vốn cho số chậu của dòng nhập còn trong kho (revalue).
 */
class InventoryService
{
    public function __construct(private PlantUnitService $units) {}

    /**
     * Khóa các cây theo id tăng dần. Gọi BÊN TRONG transaction.
     *
     * @param  list<int>  $plantIds
     * @return Collection<int, Plant> keyBy id
     */
    public function lockPlants(array $plantIds): Collection
    {
        $ids = array_values(array_unique(array_map('intval', $plantIds)));
        sort($ids);

        return Plant::withTrashed()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
    }

    /**
     * Số lượng đang được giữ bởi các đơn chờ xác nhận / chờ đóng gói (pending, confirmed) nhưng chưa xuất kho giao ĐVVC.
     *
     * @param  list<int>  $plantIds
     * @return array<int, int> plant_id => số lượng đang giữ
     */
    public static function reservedQuantities(array $plantIds, ?int $excludeOrderId = null): array
    {
        $ids = array_values(array_unique(array_map('intval', $plantIds)));
        if ($ids === []) {
            return [];
        }

        return OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereIn('order_items.plant_id', $ids)
            ->whereIn('orders.status', array_map(fn (OrderStatus $s) => $s->value, OrderStatus::reservingStock()))
            ->when($excludeOrderId !== null, fn ($q) => $q->where('orders.id', '<>', $excludeOrderId))
            ->groupBy('order_items.plant_id')
            ->selectRaw('order_items.plant_id AS pid, COALESCE(SUM(order_items.quantity), 0) AS qty')
            ->pluck('qty', 'pid')
            ->map(fn ($v) => (int) $v)
            ->all();
    }

    /**
     * Ghi 1 bút toán cho cây ĐÃ KHÓA. Gọi bên trong transaction.
     *
     * Đi kèm từng chậu (plant_units), để chậu "trong kho" luôn = tồn + số đã đặt chưa giao:
     *  - Tồn đầu kỳ / nhập kho (+n): phát n chậu mới, mỗi chậu một mã.
     *  - Hoàn hàng (+n): n chậu đã giao của dòng đơn quay về kho ($units = đúng các chậu đó nếu cần chọn; thiếu thì phát mã mới).
     *  - Xuất hủy (−n): $units = đúng n chậu trong kho bị hủy.  Kiểm kê: −n = n chậu thất lạc, +n = n chậu thất lạc tìm thấy lại.
     *  - Trả NCC / bớt nhập thừa (−n, phiếu điều chỉnh nhập): $units = đúng n chậu, thành "đã trả NCC" / "hủy mã".
     *  - Bán / hủy đơn trước khi giao: không đụng chậu (chậu vẫn trên kệ; chỉ quét lúc giao).
     *
     * @param  Collection<int, PlantUnit>|null  $units  chậu ĐÃ KHÓA (xuất hủy / kiểm kê: bắt buộc đúng n chậu; hoàn hàng: tùy chọn, tối đa n chậu)
     */
    public function move(
        Plant $plant,
        StockMovementType $type,
        int $quantity,
        ?OrderItem $orderItem = null,
        ?GoodsReceiptItem $receiptItem = null,
        ?int $unitCost = null,
        ?string $note = null,
        ?int $by = null,
        ?StockCountItem $countItem = null,
        ?Collection $units = null,
        ?DefectReportItem $defectItem = null,
        ?ReceiptAdjustmentItem $adjustmentItem = null,
        bool $recalcCost = true,
    ): StockMovement {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('InventoryService::move phải chạy trong transaction có khóa dòng.');
        }
        if (! $type->acceptsQuantity($quantity)) {
            throw new LogicException("Số lượng {$quantity} sai dấu cho bút toán {$type->value}.");
        }
        $this->assertSourceDocuments($type, $orderItem, $receiptItem, $countItem, $defectItem, $adjustmentItem);

        $newStock = $plant->stock + $quantity;
        if ($newStock < 0) {
            throw new BusinessException("Cây \"{$plant->name}\" không đủ hàng (còn {$plant->stock}).");
        }
        if ($recalcCost) {
            $this->applyCost($plant, $type, $quantity, $unitCost, $newStock, $units);
        }
        $this->assertUnits($type, $quantity, $units);

        $plant->stock = $newStock;
        Plant::writingLedger(fn () => $plant->save());

        $movement = StockMovement::create([
            'plant_id' => $plant->id,
            'type' => $type,
            'quantity' => $quantity,
            'stock_after' => $newStock,
            'unit_cost' => $unitCost ?? $plant->cost_price,
            'order_item_id' => $orderItem?->id,
            'goods_receipt_item_id' => $receiptItem?->id,
            'stock_count_item_id' => $countItem?->id,
            'defect_report_item_id' => $defectItem?->id,
            'receipt_adjustment_item_id' => $adjustmentItem?->id,
            'created_by' => $by,
            'note' => $note,
        ]);
        $this->syncUnits($movement, $type, $quantity, $orderItem, $receiptItem, $units, $by, $note);

        return $movement;
    }

    /** Mỗi loại bút toán gắn đúng loại chứng từ gốc của nó (dòng đơn, dòng phiếu nhập, kiểm kê, phiếu lỗi, điều chỉnh nhập). */
    private function assertSourceDocuments(StockMovementType $type, ?OrderItem $orderItem, ?GoodsReceiptItem $receiptItem,
        ?StockCountItem $countItem, ?DefectReportItem $defectItem, ?ReceiptAdjustmentItem $adjustmentItem): void
    {
        if ($type->requiresOrderItem() !== ($orderItem !== null) && $type !== StockMovementType::Damage) {
            throw new LogicException("Bút toán {$type->value} ".($type->requiresOrderItem() ? 'bắt buộc' : 'không được').' gắn dòng đơn hàng.');
        }
        if ($countItem !== null && $type !== StockMovementType::Adjustment) {
            throw new LogicException('Chỉ bút toán kiểm kê mới gắn dòng phiếu kiểm kê.');
        }
        if ($defectItem !== null && $type !== StockMovementType::Damage) {
            throw new LogicException('Chỉ bút toán xuất hủy mới gắn dòng phiếu báo lỗi.');
        }
        if ($type->requiresReceiptItem() !== ($receiptItem !== null)) {
            throw new LogicException("Bút toán {$type->value} ".($type->requiresReceiptItem() ? 'bắt buộc' : 'không được').' gắn dòng phiếu nhập.');
        }
        if ($type->requiresAdjustmentItem() !== ($adjustmentItem !== null)) {
            throw new LogicException("Bút toán {$type->value} ".($type->requiresAdjustmentItem() ? 'bắt buộc' : 'không được').' gắn dòng phiếu điều chỉnh nhập.');
        }
    }

    /**
     * Giá vốn bình quân gia quyền:
     *  - Nhập hàng / tồn đầu kỳ / hủy đơn / trả hàng tốt cộng lô vào theo giá gốc (hủy/trả hàng không làm trôi giá vốn khi đã có lô mới).
     *  - Trả NCC / bớt nhập thừa rút ra theo giá nhập của lô; nếu các lô bán xen kẽ làm tử số <= 0 khi kho vẫn còn hàng thì
     *    lấy bình quân giá nhập thực tế của các chậu còn trên kệ (không bao giờ kéo giá vốn về 0đ).
     *
     * @param  Collection<int, PlantUnit>|null  $units
     */
    private function applyCost(Plant $plant, StockMovementType $type, int $quantity, ?int $unitCost, int $newStock, ?Collection $units = null): void
    {
        $inboundPurchase = in_array($type, [StockMovementType::PurchaseReceipt, StockMovementType::Opening], true) && $unitCost !== null;
        $inboundReturn = in_array($type, [StockMovementType::SaleCancel, StockMovementType::SaleReturn], true) && $unitCost !== null && $unitCost > 0;
        if ($inboundPurchase || $inboundReturn) {
            $plant->cost_price = $newStock > 0
                ? intdiv($plant->stock * $plant->cost_price + $quantity * $unitCost, $newStock)
                : $unitCost;
        }
        if ($type->requiresAdjustmentItem()) {
            if ($unitCost === null) {
                throw new LogicException("Bút toán {$type->value} phải kèm giá nhập của lô.");
            }
            if ($newStock > 0) {
                $book = $plant->stock * $plant->cost_price + $quantity * $unitCost;
                $plant->cost_price = $book > 0
                    ? intdiv($book, $newStock)
                    : ($plant->cost_price > 0 ? $this->fallbackShelfCost($plant, $units) : 0);
            }
        }
    }

    /**
     * Giá vốn bình quân thực tế của các chậu đang trên kệ (trừ các chậu sắp rút ra ở bút toán hiện tại), dùng khi công thức
     * rút vốn bình quân liên hoàn cạn tử số do đã bán xen kẽ nhiều lô giá chênh nhau. Luôn >= 1đ.
     *
     * @param  Collection<int, PlantUnit>|null  $excluding
     */
    private function fallbackShelfCost(Plant $plant, ?Collection $excluding = null): int
    {
        $avg = PlantUnit::query()
            ->join('goods_receipt_items', 'goods_receipt_items.id', '=', 'plant_units.goods_receipt_item_id')
            ->where('plant_units.plant_id', $plant->id)
            ->where('plant_units.status', PlantUnitStatus::InStock->value)
            ->when($excluding !== null && $excluding->isNotEmpty(), fn ($q) => $q->whereNotIn('plant_units.id', $excluding->modelKeys()))
            ->where('goods_receipt_items.unit_cost', '>', 0)
            ->avg('goods_receipt_items.unit_cost');

        return max(1, (int) round((float) ($avg ?? $plant->cost_price)));
    }

    /**
     * Xuất hủy / kiểm kê / trả NCC / bớt nhập thừa: bắt buộc kèm ĐÚNG số chậu; hoàn hàng: được chỉ định tối đa n chậu;
     * các bút toán khác không kèm chậu.
     *
     * @param  Collection<int, PlantUnit>|null  $units
     */
    private function assertUnits(StockMovementType $type, int $quantity, ?Collection $units): void
    {
        $needsUnits = in_array($type, [StockMovementType::Damage, StockMovementType::Adjustment], true) || $type->requiresAdjustmentItem();
        $mayPickUnits = $type === StockMovementType::SaleReturn;                       // hoàn hàng: chỉ định đúng chậu nào về kho
        $badUnits = $needsUnits ? ($units === null || $units->count() !== abs($quantity))
            : ($units !== null && (! $mayPickUnits || $units->count() > $quantity));
        if ($badUnits) {
            throw new LogicException("Bút toán {$type->value} ".($needsUnits ? 'phải kèm đúng '.abs($quantity).' chậu' : 'kèm chậu không hợp lệ').'.');
        }
    }

    /**
     * Cho từng chậu đi theo bút toán (chậu "trong kho" luôn = tồn + số đã đặt chưa giao).
     *
     * @param  Collection<int, PlantUnit>|null  $units
     */
    private function syncUnits(StockMovement $movement, StockMovementType $type, int $quantity, ?OrderItem $orderItem,
        ?GoodsReceiptItem $receiptItem, ?Collection $units, ?int $by, ?string $note): void
    {
        $locked = $units ?? new Collection;                                   // xuất hủy / kiểm kê / trả NCC: assertUnits đã bắt kèm đủ chậu
        switch ($type) {
            case StockMovementType::Opening:
            case StockMovementType::PurchaseReceipt:
                PlantUnitService::insert($movement->plant_id, $quantity, $movement->id, $receiptItem?->id, $by, $note ?? $type->value);
                break;
            case StockMovementType::SaleReturn:                               // $units = null: lấy các chậu đã giao đầu tiên của dòng đơn
                $this->units->returnItem($orderItem ?? throw new LogicException('Thiếu dòng đơn.'), $quantity, $movement, $by, $units);
                break;
            case StockMovementType::Damage:
                $this->units->change($locked, PlantUnitStatus::InStock, PlantUnitStatus::Damaged, PlantUnitEventType::Damaged, $movement, $by, $note);
                break;
            case StockMovementType::Adjustment:
                [$from, $to, $event] = $quantity < 0 ? [PlantUnitStatus::InStock, PlantUnitStatus::Lost, PlantUnitEventType::Lost]
                    : [PlantUnitStatus::Lost, PlantUnitStatus::InStock, PlantUnitEventType::Found];
                $this->units->change($locked, $from, $to, $event, $movement, $by, $note);
                break;
            case StockMovementType::SupplierReturn:
                $this->units->change($locked, PlantUnitStatus::InStock, PlantUnitStatus::ToSupplier, PlantUnitEventType::ToSupplier, $movement, $by, $note);
                break;
            case StockMovementType::ReceiptCorrection:
                $this->units->change($locked, PlantUnitStatus::InStock, PlantUnitStatus::Void, PlantUnitEventType::Voided, $movement, $by, $note);
                break;
            default:                                                          // bán / hủy trước khi giao: chậu vẫn trên kệ
        }
    }

    /**
     * Sửa giá nhập của một lô (phiếu điều chỉnh nhập): tính lại giá vốn bình quân cho $quantity chậu của lô còn trong kho,
     * mỗi chậu chênh $unitDelta. Không đổi tồn (không ghi sổ kho); phiếu điều chỉnh lưu giá vốn trước / sau làm bằng chứng.
     * Cây ĐÃ KHÓA, gọi trong transaction. Đơn đã bán giữ giá vốn lúc bán (không tính lại quá khứ).
     *
     * @return array{0: int, 1: int} giá vốn trước, sau
     */
    public function revalue(Plant $plant, int $quantity, int $unitDelta): array
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('InventoryService::revalue phải chạy trong transaction có khóa dòng.');
        }
        $before = $plant->cost_price;
        $quantity = min($quantity, $plant->stock);                          // chậu đã có đơn giữ: giá vốn đã chốt trên dòng đơn
        if ($quantity > 0 && $unitDelta !== 0) {
            $book = $plant->stock * $plant->cost_price + $quantity * $unitDelta;
            $plant->cost_price = $book > 0
                ? intdiv($book, $plant->stock)
                : ($plant->cost_price > 0 ? $this->fallbackShelfCost($plant) : 0);
            Plant::writingLedger(fn () => $plant->save());
        }

        return [$before, $plant->cost_price];
    }

    /** Tồn đầu kỳ cho cây vừa tạo (admin nhập ở form thêm cây). */
    public function opening(Plant $plant, int $quantity, int $unitCost, ?int $by = null): ?StockMovement
    {
        if ($quantity <= 0) {
            return null;
        }

        return DB::transaction(function () use ($plant, $quantity, $unitCost, $by) {
            $locked = $this->lockPlants([$plant->id])->get($plant->id);
            if ($locked->stockMovements()->exists()) {
                throw new BusinessException('Cây đã có sổ kho, không thể ghi tồn đầu kỳ.');
            }

            return $this->move($locked, StockMovementType::Opening, $quantity, unitCost: $unitCost, note: 'Tồn đầu kỳ', by: $by);
        }, 3);
    }
}
