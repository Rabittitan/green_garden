<?php

namespace App\Services;

use App\Enums\DefectReportStatus;
use App\Enums\PlantUnitEventType;
use App\Enums\PlantUnitStatus;
use App\Enums\ReceiptAdjustmentStatus;
use App\Exceptions\BusinessException;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PlantUnit;
use App\Models\StockMovement;
use App\Support\UnitCode;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Từng chậu cây có mã riêng (plant_units). Mọi thay đổi chạy BÊN TRONG transaction của nghiệp vụ gọi tới,
 * cùng lúc với sổ kho, nên luôn giữ bất biến: chậu "trong kho" = plants.stock + số đã đặt mà chưa giao.
 *
 *  - Tạo chậu: InventoryService::move (tồn đầu kỳ, nhập kho, hàng hoàn chưa có tem).
 *  - Giao hàng: shipOrder() gán đúng chậu đã quét cho từng dòng đơn (không đổi sổ kho: tồn đã trừ lúc đặt).
 *    Chậu đang bị GIỮ (nằm trong phiếu báo lỗi / phiếu điều chỉnh nhập CHỜ DUYỆT) thì không giao được
 *    (góp ý 30/11: cây báo chết vẫn bị giao cho khách).
 *  - Hoàn hàng / xuất hủy / kiểm kê / trả NCC: InventoryService::move gọi returnItem() / change().
 *
 * Thứ tự khóa: plant_units luôn khóa SAU orders và plants (docs/adr/003), theo id tăng dần.
 */
class PlantUnitService
{
    /**
     * Tạo $count chậu mới "trong kho", mỗi chậu 1 sự kiện "created". Dùng cả cho seeder (không cần model).
     *
     * @return list<int> id các chậu vừa tạo
     */
    public static function insert(int $plantId, int $count, ?int $movementId, ?int $receiptItemId, ?int $by, string $note, ?Carbon $now = null): array
    {
        $now ??= now();
        $ids = [];
        for ($done = 0; $done < $count; $done += 500) {
            $batch = min(500, $count - $done);
            for ($attempt = 1; ; $attempt++) {
                $codes = [];
                while (count($codes) < $batch) {
                    $codes[UnitCode::generate()] = true;
                }
                $codes = array_keys($codes);
                try {
                    DB::table('plant_units')->insert(array_map(fn ($c) => ['plant_id' => $plantId, 'code' => $c, 'status' => PlantUnitStatus::InStock->value,
                        'goods_receipt_item_id' => $receiptItemId, 'status_changed_at' => $now, 'created_at' => $now, 'updated_at' => $now], $codes));
                    break;
                } catch (UniqueConstraintViolationException $e) {          // trùng mã (gần như không xảy ra): sinh lại cả lô
                    if ($attempt >= 3) {
                        throw $e;
                    }
                }
            }
            $batchIds = DB::table('plant_units')->whereIn('code', $codes)->orderBy('id')->pluck('id')->all();
            DB::table('plant_unit_events')->insert(array_map(fn ($id) => ['plant_unit_id' => $id, 'type' => PlantUnitEventType::Created->value,
                'stock_movement_id' => $movementId, 'note' => $note, 'created_by' => $by, 'created_at' => $now], $batchIds));
            array_push($ids, ...$batchIds);
        }

        return $ids;
    }

    /**
     * Chậu đang bị GIỮ: nằm trong phiếu báo lỗi (BL-…) hoặc phiếu điều chỉnh nhập / trả NCC (DC-…) CHỜ DUYỆT.
     * Chưa xử lý xong thì không giao cho khách, không đưa vào phiếu khác, không tính thất lạc khi kiểm kê.
     *
     * @param  list<int>  $unitIds
     * @return array<int, string> plant_unit_id => mã phiếu đang giữ
     */
    public static function heldBy(array $unitIds): array
    {
        if ($unitIds === []) {
            return [];
        }
        $adjustments = DB::table('receipt_adjustment_items as i')->join('receipt_adjustments as r', 'r.id', '=', 'i.receipt_adjustment_id')
            ->where('r.status', ReceiptAdjustmentStatus::Submitted->value)->whereIn('i.plant_unit_id', $unitIds)->select(['i.plant_unit_id', 'r.code']);
        $out = [];
        foreach (DB::table('defect_report_items as i')->join('defect_reports as r', 'r.id', '=', 'i.defect_report_id')
            ->where('r.status', DefectReportStatus::Submitted->value)->whereIn('i.plant_unit_id', $unitIds)->select(['i.plant_unit_id', 'r.code'])
            ->unionAll($adjustments)->get() as $row) {
            $out[(int) $row->plant_unit_id] ??= (string) $row->code;
        }

        return $out;
    }

    /** Điều kiện cho where(): chậu (bảng plant_units) KHÔNG bị phiếu chờ duyệt nào giữ (xem heldBy). */
    public static function notHeld(): Closure
    {
        return fn ($q) => $q
            ->whereNotExists(fn (QueryBuilder $s) => $s->from('defect_report_items as hi')->join('defect_reports as hr', 'hr.id', '=', 'hi.defect_report_id')
                ->whereColumn('hi.plant_unit_id', 'plant_units.id')->where('hr.status', DefectReportStatus::Submitted->value))
            ->whereNotExists(fn (QueryBuilder $s) => $s->from('receipt_adjustment_items as ai')->join('receipt_adjustments as ar', 'ar.id', '=', 'ai.receipt_adjustment_id')
                ->whereColumn('ai.plant_unit_id', 'plant_units.id')->where('ar.status', ReceiptAdjustmentStatus::Submitted->value));
    }

    /**
     * Đánh dấu chậu đã in tem (nút "Đã in xong" trên trang in tem). Chỉ ghi lần in đầu tiên; in lại không đổi mốc.
     *
     * @param  list<int>  $unitIds
     * @return int số chậu vừa được đánh dấu
     */
    public function markLabelsPrinted(array $unitIds): int
    {
        if ($unitIds === []) {
            return 0;
        }
        sort($unitIds);

        return DB::transaction(fn () => PlantUnit::whereIn('id', array_slice(array_values(array_unique($unitIds)), 0, 2000))
            ->whereNull('label_printed_at')->update(['label_printed_at' => now()]), 3);
    }

    /**
     * Khóa các chậu theo mã quét / gõ (id tăng dần). Mã sai định dạng, trùng hoặc không tồn tại -> báo lỗi rõ mã nào.
     *
     * @param  list<string>  $inputs
     * @return Collection<int, PlantUnit> keyBy code
     */
    public function lockByCodes(array $inputs): Collection
    {
        $codes = [];
        foreach ($inputs as $raw) {
            $code = UnitCode::normalize((string) $raw) ?? throw new BusinessException("\"{$raw}\" không phải mã chậu hợp lệ.");
            if (isset($codes[$code])) {
                throw new BusinessException('Mã '.UnitCode::format($code).' bị quét 2 lần.');
            }
            $codes[$code] = true;
        }
        $units = PlantUnit::whereIn('code', array_keys($codes))->orderBy('id')->lockForUpdate()->get()->keyBy('code');
        $missing = array_diff(array_keys($codes), $units->keys()->all());
        if ($missing !== []) {
            throw new BusinessException('Không có chậu nào mang mã '.implode(', ', array_map([UnitCode::class, 'format'], $missing)).'.');
        }

        return $units;
    }

    /**
     * Khóa và phân bổ chậu cho từng dòng đơn trước khi xuất kho giao ĐVVC (gọi sau khi đã khóa orders & plants).
     *
     * @param  Collection<int, OrderItem>  $items
     * @param  list<string>|null  $codes
     * @return array<int, Collection<int, PlantUnit>> order_item_id => các chậu đã khóa của dòng đó
     */
    public function prepareShipUnits(Collection $items, ?array $codes): array
    {
        $assigned = [];
        if ($codes === null) {
            $usedIds = [];
            foreach ($items->sortBy('plant_id') as $item) {
                $found = PlantUnit::where('plant_id', $item->plant_id)->where('status', PlantUnitStatus::InStock->value)
                    ->when($usedIds !== [], fn ($q) => $q->whereNotIn('id', $usedIds))
                    ->where(self::notHeld())->orderBy('id')->limit($item->quantity)->lockForUpdate()->get();
                if ($found->count() < $item->quantity) {
                    throw new BusinessException("Không đủ chậu \"{$item->plant_name}\" trong kho để giao.");
                }
                array_push($usedIds, ...$found->modelKeys());
                $assigned[$item->id] = $found;
            }

            return $assigned;
        }

        $units = $this->lockByCodes($codes);
        foreach ($units as $u) {
            if ($u->status !== PlantUnitStatus::InStock) {
                throw new BusinessException('Chậu '.$u->displayCode().' đang ở trạng thái "'.$u->status->label().'", không giao được.');
            }
        }
        $held = self::heldBy(array_map('intval', $units->modelKeys()));     // đọc SAU khi khóa chậu: phiếu lập song song phải chờ
        foreach ($units as $u) {
            if (isset($held[$u->id])) {
                throw new BusinessException('Chậu '.$u->displayCode()." đang chờ xử lý trong phiếu {$held[$u->id]}: để riêng, quét chậu khác.");
            }
        }
        $pool = $units->groupBy('plant_id');
        foreach ($items as $item) {
            /** @var \Illuminate\Support\Collection<int, PlantUnit> $mine */
            $mine = $pool->get($item->plant_id, collect());
            if ($mine->count() < $item->quantity) {
                throw new BusinessException("Dòng \"{$item->plant_name}\" cần {$item->quantity} chậu, mới quét {$mine->count()}.");
            }
            $assigned[$item->id] = new Collection($mine->take($item->quantity)->all());
            $pool->put($item->plant_id, $mine->slice($item->quantity));
        }
        $extra = $pool->flatten(1);
        if ($extra->isNotEmpty()) {
            throw new BusinessException('Quét thừa / sai cây: '.$extra->map(fn (PlantUnit $u) => $u->displayCode())->implode(', ').'.');
        }

        return $assigned;
    }

    /**
     * Chốt các chậu đã khóa thành "Đã giao" kèm bút toán xuất bán kho.
     *
     * @param  Collection<int, PlantUnit>  $units
     */
    public function commitShippedUnits(Collection $units, OrderItem $item, ?int $movementId, ?int $by): void
    {
        $this->setStatus($units, PlantUnitStatus::Sold, PlantUnitEventType::Shipped, $movementId, $by, orderItemId: $item->id);
    }

    /**
     * Giao hàng: gán chậu cho từng dòng đơn (đơn đã khóa).
     *
     * @param  list<string>|null  $codes
     */
    public function shipOrder(Order $order, ?array $codes, ?int $by): void
    {
        $items = $order->items()->orderBy('id')->get();
        $assigned = $this->prepareShipUnits($items, $codes);
        foreach ($items as $item) {
            $this->commitShippedUnits($assigned[$item->id], $item, null, $by);
        }
    }

    /**
     * Hoàn hàng: $quantity chậu đã giao cho dòng đơn quay về kho. Đơn giao trước khi có mã từng chậu thì thiếu chậu:
     * phát mã mới cho phần thiếu (cần in tem dán lại).
     * $exact = đúng các chậu (đã khóa) quay về, vd chỉ chậu TỐT khi nhận hàng hoàn (chậu hỏng giữ chờ duyệt phiếu lỗi).
     *
     * @param  Collection<int, PlantUnit>|null  $exact
     * @return Collection<int, PlantUnit> các chậu vừa về kho (đã khóa)
     */
    public function returnItem(OrderItem $item, int $quantity, StockMovement $movement, ?int $by, ?Collection $exact = null): Collection
    {
        if ($exact !== null) {
            foreach ($exact as $u) {
                if ($u->status !== PlantUnitStatus::Sold || $u->order_item_id !== $item->id) {
                    throw new LogicException("Chậu {$u->code} không phải chậu đã giao của dòng đơn #{$item->id}.");
                }
            }
            $units = $exact;
        } else {
            $units = PlantUnit::where('order_item_id', $item->id)->where('status', PlantUnitStatus::Sold->value)
                ->orderBy('id')->limit($quantity)->lockForUpdate()->get();
        }
        $this->setStatus($units, PlantUnitStatus::InStock, PlantUnitEventType::Returned, $movement->id, $by, orderItemId: $item->id);
        $missing = $quantity - $units->count();
        if ($missing > 0) {
            $ids = self::insert($item->plant_id, $missing, $movement->id, null, $by, 'Hàng hoàn của đơn giao trước khi có mã từng chậu: in tem dán lại');
            $units = $units->merge(PlantUnit::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get());
        }

        return $units->values();
    }

    /**
     * Đổi trạng thái các chậu ĐÃ KHÓA (xuất hủy, thất lạc, tìm thấy lại) kèm bút toán kho tương ứng.
     *
     * @param  Collection<int, PlantUnit>  $units
     */
    public function change(Collection $units, PlantUnitStatus $from, PlantUnitStatus $to, PlantUnitEventType $event, StockMovement $movement, ?int $by, ?string $note = null): void
    {
        foreach ($units as $u) {
            if ($u->plant_id !== $movement->plant_id) {
                throw new LogicException("Chậu {$u->code} không thuộc cây của bút toán.");
            }
            if ($u->status !== $from) {
                throw new BusinessException('Chậu '.$u->displayCode().' đang ở trạng thái "'.$u->status->label().'".');
            }
        }
        $this->setStatus($units, $to, $event, $movement->id, $by, $note);
    }

    /**
     * Đổi trạng thái chậu ĐÃ KHÓA + ghi 1 sự kiện mỗi chậu. $orderItemId: dòng đơn của sự kiện (giao / hoàn hàng);
     * khi chậu thành "đã giao" thì chậu cũng được gắn vào dòng đơn đó.
     *
     * @param  Collection<int, PlantUnit>  $units
     */
    private function setStatus(Collection $units, PlantUnitStatus $to, PlantUnitEventType $event, ?int $movementId, ?int $by, ?string $note = null, ?int $orderItemId = null): void
    {
        if ($units->isEmpty()) {
            return;
        }
        $now = now();
        $update = ['status' => $to->value, 'status_changed_at' => $now, 'updated_at' => $now];
        if ($to === PlantUnitStatus::Sold) {
            $update['order_item_id'] = $orderItemId;
        }
        PlantUnit::whereIn('id', $units->modelKeys())->update($update);
        DB::table('plant_unit_events')->insert($units->map(fn (PlantUnit $u) => ['plant_unit_id' => $u->id, 'type' => $event->value,
            'stock_movement_id' => $movementId, 'order_item_id' => $orderItemId, 'note' => $note, 'created_by' => $by, 'created_at' => $now])->all());
        foreach ($units as $u) {
            $u->status = $to;
            if ($to === PlantUnitStatus::Sold) {
                $u->order_item_id = $orderItemId;
            }
        }
    }
}
