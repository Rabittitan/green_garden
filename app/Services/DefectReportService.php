<?php

namespace App\Services;

use App\Enums\DefectReportStatus;
use App\Enums\GoodsReceiptStatus;
use App\Enums\PlantUnitEventType;
use App\Enums\PlantUnitStatus;
use App\Enums\StockMovementType;
use App\Exceptions\BusinessException;
use App\Models\DefectReport;
use App\Models\DefectReportItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PlantUnit;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\UnitCode;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Phiếu báo hàng lỗi (thay cho "ghi hư hỏng" bấm là trừ kho ngay).
 *
 *  - Nhân viên (nhóm Kho) lập phiếu: quét từng chậu lỗi đang trong kho, chọn loại lỗi, ghi chú, tối đa 3 ảnh.
 *    Chậu trong phiếu chờ duyệt bị giữ lại: không giao cho khách, không tính thất lạc khi kiểm kê (PlantUnitService::notHeld).
 *  - Nhận hàng hoàn có chậu hỏng: hệ thống tự lập phiếu (holdFromReturn), loại "Hỏng khi vận chuyển". Chậu hỏng có mã vẫn
 *    "đã giao" (CHƯA cộng lại kho) nên không bán được tới khi phiếu được xử lý. Một cửa duy nhất để xóa chậu khỏi kho (30/11).
 *  - Quản trị viên KHÁC người lập duyệt -> mỗi chậu 1 bút toán "damage" −1 gắn dòng phiếu, chậu thành "đã hủy (lỗi)"
 *    (chậu hàng hoàn: ghi "hoàn hàng" +1 trước rồi mới xuất hủy, sổ kho thấy đủ 2 bút toán).
 *    Từ chối -> chậu trong kho giữ nguyên; chậu hàng hoàn được cộng lại kho (bán tiếp).
 *
 * THỨ TỰ KHÓA khi lập / duyệt / từ chối: defect_reports -> plants (id tăng dần) -> plant_units (id tăng dần).
 */
class DefectReportService
{
    public const PHOTO_DIR = 'defects';

    public const MAX_PHOTOS = 3;

    public function __construct(
        private InventoryService $inventory,
        private DocumentCodeService $codes,
        private ImageStorage $images,
        private StaffNoticeService $notices,
    ) {}

    /**
     * @param  array<string, array{type?: string, note?: string|null}>  $lines  mã chậu (quét / gõ) => loại lỗi + ghi chú
     * @param  list<UploadedFile>  $photos
     */
    public function create(User $by, array $lines, ?string $note, array $photos = []): DefectReport
    {
        if ($by->isAdmin()) {                                               // 1 quản trị viên (01/12): người duyệt phải khác người lập
            throw new BusinessException('Quản trị viên chỉ duyệt phiếu báo lỗi. NV kho quét chậu lỗi và lập phiếu.');
        }
        if ($lines === []) {
            throw new BusinessException('Phiếu báo lỗi cần ít nhất 1 chậu: quét tem của chậu lỗi.');
        }
        if (count($photos) > self::MAX_PHOTOS) {
            throw new BusinessException('Tối đa '.self::MAX_PHOTOS.' ảnh mỗi phiếu.');
        }
        $byCode = $this->parseLines($lines);
        $this->lockReportable(array_keys($byCode), false);                  // kiểm sớm (chưa khóa) để không lưu ảnh vô ích

        return $this->withStoredPhotos($photos, fn (array $stored): DefectReport => DB::transaction(function () use ($by, $note, $stored, $byCode): DefectReport {
            // Khóa cây -> chậu rồi kiểm LẠI: quét giao / phiếu khác chạy song song không lọt
            $units = $this->lockReportable(array_keys($byCode), true);

            return $this->codes->create('BL', 'defect_reports', function (string $code) use ($by, $note, $stored, $units, $byCode): DefectReport {
                $report = new DefectReport(['code' => $code, 'note' => $note, 'photos' => $stored ?: null]);
                $report->created_by = $by->id;
                $report->status = DefectReportStatus::Submitted;
                $report->save();
                foreach ($byCode as $unitCode => $line) {
                    $u = $units[$unitCode];
                    $report->items()->create(['plant_unit_id' => $u->id, 'plant_id' => $u->plant_id,
                        'defect_type' => $line['type'], 'note' => $line['note'] ?? null]);
                }

                return $report;
            });
        }, 3));
    }

    /**
     * Mã chậu quét / gõ (chuẩn hóa) -> loại lỗi + ghi chú. Mã sai hoặc chưa chọn loại lỗi thì báo ngay.
     *
     * @param  array<string, array{type?: string, note?: string|null}>  $lines
     * @return array<string, array{type?: string, note?: string|null}>
     */
    private function parseLines(array $lines): array
    {
        $byCode = [];
        foreach ($lines as $raw => $line) {
            $code = UnitCode::normalize((string) $raw) ?? throw new BusinessException("\"{$raw}\" không phải mã chậu hợp lệ.");
            if (! array_key_exists($line['type'] ?? '', DefectReportItem::TYPES)) {
                throw new BusinessException('Chọn loại lỗi cho chậu '.UnitCode::format($code).'.');
            }
            $byCode[$code] = $line;
        }

        return $byCode;
    }

    /**
     * Lưu ảnh rồi chạy $fn với các đường dẫn đã lưu; $fn lỗi thì xóa các ảnh vừa lưu (không để lại file mồ côi).
     *
     * @template T
     *
     * @param  list<UploadedFile>  $photos
     * @param  callable(list<string>): T  $fn
     * @return T
     */
    private function withStoredPhotos(array $photos, callable $fn): mixed
    {
        $stored = [];
        try {
            foreach ($photos as $photo) {
                $stored[] = $this->images->store($photo, self::PHOTO_DIR);
            }

            return $fn($stored);
        } catch (\Throwable $e) {
            foreach ($stored as $path) {
                $this->images->delete($path, self::PHOTO_DIR);
            }

            throw $e;
        }
    }

    /**
     * Các chậu báo lỗi được: có thật, đang "trong kho", chưa nằm trong phiếu nào chờ duyệt.
     * $lock = true: gọi trong transaction, khóa cây (id tăng) rồi chậu (id tăng) trước khi kiểm.
     *
     * @param  list<string>  $codes
     * @return Collection<string, PlantUnit> keyBy code
     */
    private function lockReportable(array $codes, bool $lock): Collection
    {
        $found = PlantUnit::whereIn('code', $codes)->get(['id', 'plant_id', 'code']);
        if ($lock) {
            $this->inventory->lockPlants($found->pluck('plant_id')->all());
        }
        $query = PlantUnit::with('plant')->whereIn('id', $found->modelKeys())->orderBy('id');
        $units = ($lock ? $query->lockForUpdate() : $query)->get()->keyBy('code');
        foreach ($codes as $code) {
            $u = $units->get($code) ?? throw new BusinessException('Không có chậu nào mang mã '.UnitCode::format($code).'.');
            if ($u->status !== PlantUnitStatus::InStock) {
                throw new BusinessException('Chậu '.$u->displayCode().' đang "'.$u->status->label().'", chỉ báo lỗi chậu đang trong kho.');
            }
        }
        $held = PlantUnitService::heldBy(array_map('intval', $units->modelKeys()));
        foreach ($units as $u) {
            if (isset($held[$u->id])) {
                throw new BusinessException('Chậu '.$u->displayCode()." đã nằm trong phiếu {$held[$u->id]} đang chờ duyệt.");
            }
        }

        return $units;
    }

    /**
     * Nhận hàng hoàn có chậu hỏng: lập phiếu báo lỗi chờ duyệt cho các chậu đó. Gọi BÊN TRONG transaction nhận hàng hoàn
     * (đơn -> cây -> chậu đã khóa). Người nhận hàng là người lập: một quản trị viên khác phải duyệt / từ chối.
     *
     * @param  Collection<int, PlantUnit>  $units
     */
    public function holdFromReturn(Order $order, Collection $units, User $by): DefectReport
    {
        return $this->codes->create('BL', 'defect_reports', function (string $code) use ($order, $units, $by) {
            $report = new DefectReport(['code' => $code, 'note' => "Tự lập khi nhận hàng hoàn đơn {$order->code}: chậu khách trả về bị hỏng / chết."]);
            $report->created_by = $by->id;
            $report->status = DefectReportStatus::Submitted;
            $report->save();
            foreach ($units->sortBy('id') as $u) {
                $report->items()->create(['plant_unit_id' => $u->id, 'plant_id' => $u->plant_id,
                    'defect_type' => 'shipping', 'note' => "Hàng hoàn đơn {$order->code}"]);
            }

            return $report;
        });
    }

    public function approve(DefectReport $report, User $admin): DefectReport
    {
        if (! $admin->isAdmin()) {
            throw new BusinessException('Chỉ quản trị viên duyệt phiếu báo lỗi.');
        }

        return DB::transaction(function () use ($report, $admin) {
            $r = $this->lockSubmitted($report);
            if ($r->created_by === $admin->id) {
                throw new BusinessException('Người lập phiếu không được tự duyệt.');
            }
            $items = $r->items()->get();
            $plants = $this->inventory->lockPlants($items->pluck('plant_id')->all());
            $reserved = InventoryService::reservedQuantities($plants->keys()->all());
            $units = PlantUnit::whereIn('id', $items->pluck('plant_unit_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            foreach ($items->sortBy('plant_id') as $item) {
                /** @var PlantUnit $unit */
                $unit = $units[$item->plant_unit_id];
                $returned = $this->returnedLine($unit);
                if ($returned !== null) {                                        // chậu hàng hoàn: về kho rồi xuất hủy (tồn & giá vốn kệ không đổi)
                    $plant = $plants[$item->plant_id];
                    $this->inventory->move($plant, StockMovementType::SaleReturn, 1, orderItem: $returned, unitCost: $returned->unit_cost,
                        note: "Phiếu báo lỗi {$r->code}: hàng hoàn về kho để xuất hủy", by: $admin->id, units: new Collection([$unit]), recalcCost: false);
                    $movement = $this->inventory->move($plant, StockMovementType::Damage, -1, orderItem: $returned, unitCost: $returned->unit_cost,
                        note: "Phiếu báo lỗi {$r->code}: ".$item->typeLabel(), by: $admin->id, units: new Collection([$unit]), defectItem: $item, recalcCost: false);
                    $item->forceFill(['unit_cost' => $movement->unit_cost])->save();

                    continue;
                }
                if ($unit->status !== PlantUnitStatus::InStock) {
                    throw new BusinessException('Chậu '.$unit->displayCode().' đã "'.$unit->status->label().'" sau khi lập phiếu. Từ chối phiếu này rồi lập lại.');
                }
                $plant = $plants[$item->plant_id];
                if ($plant->stock - ($reserved[$plant->id] ?? 0) < 1) {
                    throw new BusinessException("Mọi chậu \"{$plant->name}\" trên kệ đều đã có đơn đặt. Hủy / đổi đơn đó trước khi xuất hủy chậu lỗi.");
                }
                $movement = $this->inventory->move($plant, StockMovementType::Damage, -1,
                    note: "Phiếu báo lỗi {$r->code}: ".$item->typeLabel(), by: $admin->id, units: new Collection([$unit]), defectItem: $item);
                $item->forceFill(['unit_cost' => $movement->unit_cost])->save();
            }
            $r->forceFill(['status' => DefectReportStatus::Approved, 'decided_by' => $admin->id, 'decided_at' => now()])->save();
            $this->notices->notify($r->created_by, 'defect', "Phiếu báo lỗi {$r->code} đã được duyệt",   // báo người lập (sau commit)
                'Các chậu trong phiếu đã được xuất hủy khỏi kho.', route('admin.defect-reports.show', $r, false));

            return $r;
        }, 3);
    }

    public function reject(DefectReport $report, User $admin, string $reason): DefectReport
    {
        if (! $admin->isAdmin()) {
            throw new BusinessException('Chỉ quản trị viên từ chối phiếu báo lỗi.');
        }

        return DB::transaction(function () use ($report, $admin, $reason) {
            $r = $this->lockSubmitted($report);
            if ($r->created_by === $admin->id) {
                throw new BusinessException('Người lập phiếu không được tự xử lý phiếu của mình.');
            }
            // Chậu hàng hoàn bị báo hỏng nhưng kiểm lại thấy tốt: cộng lại kho để bán tiếp
            $items = $r->items()->get();
            $plants = $this->inventory->lockPlants($items->pluck('plant_id')->all());
            $units = PlantUnit::whereIn('id', $items->pluck('plant_unit_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            foreach ($items->sortBy('plant_id') as $item) {
                /** @var PlantUnit $unit */
                $unit = $units[$item->plant_unit_id];
                $returned = $this->returnedLine($unit);
                if ($returned !== null) {
                    $this->inventory->move($plants[$item->plant_id], StockMovementType::SaleReturn, 1, orderItem: $returned, unitCost: $returned->unit_cost,
                        note: "Phiếu báo lỗi {$r->code} bị từ chối: hàng hoàn còn tốt, về kho", by: $admin->id, units: new Collection([$unit]));
                }
            }
            $r->forceFill(['status' => DefectReportStatus::Rejected, 'decided_by' => $admin->id, 'decided_at' => now(), 'reject_reason' => $reason])->save();
            $this->notices->notify($r->created_by, 'defect', "Phiếu báo lỗi {$r->code} bị từ chối",
                'Lý do: '.$reason.'. Các chậu đã được thả về kệ.', route('admin.defect-reports.show', $r, false));

            return $r;
        }, 3);
    }

    /**
     * Số liệu "Báo cáo hàng lỗi" trong kỳ: mọi bút toán xuất hủy (phiếu báo lỗi, hàng hoàn bị hỏng, ghi hư hỏng cũ),
     * theo loại lỗi / cây / nhà cung cấp (theo phiếu nhập của từng chậu), kèm giá trị thiệt hại theo giá vốn.
     *
     * @return array{qty: int, loss: int, byType: array<string, array{label: string, qty: int, loss: int}>,
     *     byPlant: list<array{name: string, qty: int, loss: int}>, bySupplier: list<array{name: string, qty: int, loss: int}>,
     *     supplierQuality: list<array{name: string, rejected: int, returned: int, return_amount: int, written_off: int, total: int}>}
     */
    public function summary(Carbon $fromUtc, Carbon $toUtc): array
    {
        $movements = StockMovement::where('type', StockMovementType::Damage->value)
            ->where('created_at', '>=', $fromUtc)->where('created_at', '<', $toUtc)
            ->with(['plant', 'defectItem'])->get();
        $suppliers = DB::table('plant_unit_events as e')
            ->join('plant_units as u', 'u.id', '=', 'e.plant_unit_id')
            ->leftJoin('goods_receipt_items as gi', 'gi.id', '=', 'u.goods_receipt_item_id')
            ->leftJoin('goods_receipts as g', 'g.id', '=', 'gi.goods_receipt_id')
            ->leftJoin('suppliers as s', 's.id', '=', 'g.supplier_id')
            ->where('e.type', PlantUnitEventType::Damaged->value)->whereIn('e.stock_movement_id', $movements->modelKeys())
            ->get(['e.stock_movement_id', 's.name']);

        $out = ['qty' => 0, 'loss' => 0, 'byType' => [], 'byPlant' => [], 'bySupplier' => [], 'supplierQuality' => []];
        $add = function (array &$bucket, string $key, string $label, int $qty, int $loss) {
            $bucket[$key] ??= ['name' => $label, 'label' => $label, 'qty' => 0, 'loss' => 0];
            $bucket[$key]['qty'] += $qty;
            $bucket[$key]['loss'] += $loss;
        };
        $byPlant = [];
        $bySupplier = [];
        $quality = [];
        $ensureQuality = function (string $name) use (&$quality): void {
            $quality[$name] ??= ['name' => $name, 'rejected' => 0, 'returned' => 0, 'return_amount' => 0, 'written_off' => 0, 'total' => 0];
        };
        foreach ($movements as $m) {
            $qty = -$m->quantity;
            $loss = $qty * (int) $m->unit_cost;
            [$type, $label] = match (true) {
                $m->defectItem !== null => [$m->defectItem->defect_type, $m->defectItem->typeLabel()],
                $m->order_item_id !== null => ['return', 'Hàng hoàn bị hỏng'],
                default => ['legacy', 'Ghi hư hỏng (trước khi có phiếu)'],
            };
            $out['qty'] += $qty;
            $out['loss'] += $loss;
            $add($out['byType'], $type, $label, $qty, $loss);
            $add($byPlant, (string) $m->plant_id, $m->plant->name, $qty, $loss);
            $names = $suppliers->where('stock_movement_id', $m->id)->pluck('name')->all();
            foreach ($names === [] ? array_fill(0, $qty, null) : $names as $name) {                   // mỗi chậu tính 1 lần
                $add($bySupplier, (string) ($name ?? ''), $name ?? 'Không rõ (tồn cũ / tồn đầu kỳ)', 1, (int) $m->unit_cost);
                if ($type === 'supplier' && $name !== null) {
                    $ensureQuality($name);
                    $quality[$name]['written_off']++;
                }
            }
        }
        $byLoss = fn (array $a, array $b) => $b['loss'] <=> $a['loss'];      // thiệt hại lớn trước
        uasort($out['byType'], $byLoss);
        $out['byType'] = array_map(fn ($r) => ['label' => $r['label'], 'qty' => $r['qty'], 'loss' => $r['loss']], $out['byType']);
        foreach (['byPlant' => $byPlant, 'bySupplier' => $bySupplier] as $key => $rows) {
            usort($rows, $byLoss);
            $out[$key] = array_map(fn ($r) => ['name' => $r['name'], 'qty' => $r['qty'], 'loss' => $r['loss']], $rows);
        }

        // Tổng hợp chất lượng nguồn hàng theo NCC qua cả 3 cửa: loại ngay lúc nhập + trả NCC + xuất hủy lỗi từ NCC
        $rejectedRows = DB::table('goods_receipt_items as gi')
            ->join('goods_receipts as g', 'g.id', '=', 'gi.goods_receipt_id')
            ->join('suppliers as s', 's.id', '=', 'g.supplier_id')
            ->where('g.status', GoodsReceiptStatus::Completed->value)
            ->where('g.received_at', '>=', $fromUtc)->where('g.received_at', '<', $toUtc)
            ->where('gi.quantity_rejected', '>', 0)
            ->groupBy('s.id', 's.name')->selectRaw('s.name, SUM(gi.quantity_rejected) AS qty')->get();
        foreach ($rejectedRows as $row) {
            $ensureQuality((string) $row->name);
            $quality[(string) $row->name]['rejected'] += (int) $row->qty;
        }

        $returnedRows = DB::table('stock_movements as sm')
            ->join('receipt_adjustment_items as ai', 'ai.id', '=', 'sm.receipt_adjustment_item_id')
            ->join('receipt_adjustments as a', 'a.id', '=', 'ai.receipt_adjustment_id')
            ->join('goods_receipts as g', 'g.id', '=', 'a.goods_receipt_id')
            ->join('suppliers as s', 's.id', '=', 'g.supplier_id')
            ->where('sm.type', StockMovementType::SupplierReturn->value)
            ->where('sm.created_at', '>=', $fromUtc)->where('sm.created_at', '<', $toUtc)
            ->groupBy('s.id', 's.name')->selectRaw('s.name, SUM(-sm.quantity) AS qty, SUM(-sm.quantity * COALESCE(sm.unit_cost, 0)) AS amount')->get();
        foreach ($returnedRows as $row) {
            $ensureQuality((string) $row->name);
            $quality[(string) $row->name]['returned'] += (int) $row->qty;
            $quality[(string) $row->name]['return_amount'] += (int) $row->amount;
        }

        foreach ($quality as &$qRow) {
            $qRow['total'] = $qRow['rejected'] + $qRow['returned'] + $qRow['written_off'];
        }
        unset($qRow);
        $qualityList = array_values($quality);
        usort($qualityList, fn (array $a, array $b) => [$b['total'], $b['written_off']] <=> [$a['total'], $a['written_off']]);
        $out['supplierQuality'] = $qualityList;

        return $out;
    }

    /** Chậu hàng hoàn đang chờ phiếu (vẫn "đã giao", chưa cộng lại kho): dòng đơn của nó; chậu trong kho -> null. */
    private function returnedLine(PlantUnit $unit): ?OrderItem
    {
        return $unit->status === PlantUnitStatus::Sold && $unit->order_item_id !== null ? OrderItem::findOrFail($unit->order_item_id) : null;
    }

    private function lockSubmitted(DefectReport $report): DefectReport
    {
        $r = DefectReport::whereKey($report->id)->lockForUpdate()->firstOrFail();
        if ($r->status !== DefectReportStatus::Submitted) {
            throw new BusinessException("Phiếu {$r->code} đã được xử lý ({$r->statusLabel()}).");
        }

        return $r;
    }
}
