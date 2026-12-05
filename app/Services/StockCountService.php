<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\PlantUnitStatus;
use App\Enums\StockCountStatus;
use App\Enums\StockMovementType;
use App\Exceptions\BusinessException;
use App\Models\OrderItem;
use App\Models\Plant;
use App\Models\PlantUnit;
use App\Models\StockCount;
use App\Models\StockCountItem;
use App\Models\User;
use App\Support\Format;
use App\Support\UnitCode;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Phiếu kiểm kê, đếm bằng QUÉT MÃ TỪNG CHẬU. NV kho (quyền Kho) lập phiếu, quét, ghi chú, hủy; CHỈ quản trị viên chốt
 * (shop chỉ có 1 quản trị viên, 01/12: quản trị viên không tự lập phiếu nên người chốt luôn khác người lập, không bao giờ kẹt).
 *  1. Lập phiếu: chụp lại TỒN TRÊN SỔ (chốt phiếu thì ghi lại số lúc chốt) + giá vốn của các cây đang bán, và cả cây ngừng bán / đã xóa nhưng còn chậu
 *     trong kho (tất cả hoặc 1 danh mục); mốc giờ mở phiếu.
 *  2. Quét tem từng chậu trên kệ (mỗi chậu tính 1 lần). Xem trước: chậu còn thiếu (chưa quét) và chậu tìm thấy lại.
 *  3. Chốt phiếu, mỗi cây:
 *     - chậu "trong kho" NẰM YÊN từ lúc mở phiếu mà không được quét -> thất lạc: bút toán "adjustment" −n;
 *     - chậu đang "thất lạc" mà được quét -> về kho: bút toán "adjustment" +n.
 *     Chậu vừa nhập / hoàn về / giao trong lúc đang đếm, và chậu đang chờ duyệt phiếu báo lỗi, không bị tính oan. Áp CHÊNH LỆCH nên hàng bán trong lúc đếm vẫn đúng.
 *     Cây thiếu nhiều chậu hơn số còn bán được (các chậu còn lại đều đã có đơn giữ) thì KHÔNG chốt: báo rõ cây nào và
 *     đơn nào đang giữ chậu, để shop hủy / giảm đơn đó trước (góp ý 30/11, cách 1).
 *     Thất lạc vượt mức config('shop.stock_count') thì người tạo phiếu không tự chốt được: cần quản trị viên khác (30/11).
 *  Khóa: stock_counts -> plants (id tăng dần) -> plant_units (id tăng dần), như các luồng chứng từ khác (ADR-003).
 */
class StockCountService
{
    public function __construct(
        private InventoryService $inventory,
        private DocumentCodeService $codes,
        private StaffNoticeService $notices,
    ) {}

    public function create(User $by, ?int $categoryId, ?string $note): StockCount
    {
        $this->assertCounter($by);
        if ($by->isAdmin()) {
            throw new BusinessException('Quản trị viên chỉ chốt phiếu kiểm kê. NV kho lập phiếu và quét chậu, quản trị viên kiểm rồi chốt.');
        }
        if (StockCount::where('status', StockCountStatus::Draft->value)->exists()) {
            throw new BusinessException('Đang có phiếu kiểm kê chưa chốt. Hãy chốt hoặc hủy phiếu đó trước.');
        }

        return DB::transaction(function () use ($by, $categoryId, $note) {
            $mark = (int) DB::table('plant_unit_events')->max('id');           // chậu có sự kiện sau mốc này = không nằm yên
            $count = $this->codes->create('KK', 'stock_counts', fn (string $code) => tap(new StockCount(['code' => $code, 'category_id' => $categoryId, 'note' => $note]),
                fn (StockCount $c) => $c->forceFill(['created_by' => $by->id, 'status' => StockCountStatus::Draft, 'unit_event_mark' => $mark])->save()));
            // Cây đang bán + cây ngừng bán / đã xóa mà còn chậu trong kho (góp ý 30/11): chậu nào trên kệ cũng phải được đếm
            $plants = Plant::withTrashed()
                ->where(fn ($q) => $q->where(fn ($a) => $a->where('is_active', true)->whereNull('deleted_at'))
                    ->orWhereHas('units', fn ($u) => $u->where('status', PlantUnitStatus::InStock->value)))
                ->when($categoryId, fn ($q) => $q->where('category_id', $categoryId))->orderBy('name')->get();
            if ($plants->isEmpty()) {
                throw new BusinessException('Không có cây nào để kiểm kê.');
            }
            foreach ($plants as $p) {
                $count->items()->create(['plant_id' => $p->id, 'system_qty' => $p->stock, 'unit_cost' => $p->cost_price]);
            }

            return $count;
        }, 3);
    }

    /**
     * Ghi chú từng dòng (VD: "2 chậu để ở kho sau").
     *
     * @param  array<int, string|null>  $notes  item_id => ghi chú
     */
    public function saveNotes(StockCount $count, User $by, array $notes): StockCount
    {
        $this->assertCounter($by);

        return DB::transaction(function () use ($count, $notes) {
            $count = $this->lockDraft($count);
            foreach ($count->items()->whereIn('id', array_keys($notes))->get() as $item) {
                $item->update(['note' => $notes[$item->id] ?? null]);
            }

            return $count;
        }, 3);
    }

    /**
     * Quét 1 chậu vào phiếu. Trả về chậu + dòng phiếu của cây đó.
     *
     * @return array{unit: PlantUnit, item: StockCountItem}
     */
    public function scan(StockCount $count, User $by, string $raw): array
    {
        $this->assertCounter($by);
        $code = UnitCode::normalize($raw) ?? throw new BusinessException("\"{$raw}\" không phải mã chậu hợp lệ.");

        return DB::transaction(function () use ($count, $by, $code) {
            $count = $this->lockDraft($count);
            $unit = PlantUnit::with('plant')->firstWhere('code', $code) ?? throw new BusinessException('Không có chậu nào mang mã '.UnitCode::format($code).'.');
            $item = $count->items()->where('plant_id', $unit->plant_id)->first()
                ?? throw new BusinessException("Cây \"{$unit->plant->name}\" không thuộc phạm vi phiếu này.");
            $held = PlantUnitService::heldBy([$unit->id])[$unit->id] ?? null;
            if ($held !== null) {
                throw new BusinessException('Chậu '.$unit->displayCode()." đang chờ xử lý trong phiếu {$held}: để riêng, không tính vào kiểm kê.");
            }
            if (! in_array($unit->status, [PlantUnitStatus::InStock, PlantUnitStatus::Lost], true)) {
                throw new BusinessException('Chậu '.$unit->displayCode().' đang "'.$unit->status->label().'": không thể nằm trên kệ. Kiểm tra lại chậu này.');
            }
            if (DB::table('stock_count_scans')->where('stock_count_id', $count->id)->where('plant_unit_id', $unit->id)->exists()) {
                throw new BusinessException('Chậu '.$unit->displayCode().' đã quét rồi.');
            }
            DB::table('stock_count_scans')->insert(['stock_count_id' => $count->id, 'plant_unit_id' => $unit->id,
                'created_by' => $by->id, 'created_at' => now()]);

            return ['unit' => $unit, 'item' => $item];
        }, 3);
    }

    /** Bỏ 1 chậu đã quét nhầm. */
    public function unscan(StockCount $count, User $by, string $raw): void
    {
        $this->assertCounter($by);
        $code = UnitCode::normalize($raw) ?? throw new BusinessException("\"{$raw}\" không phải mã chậu hợp lệ.");
        DB::transaction(function () use ($count, $code) {
            $count = $this->lockDraft($count);
            DB::table('stock_count_scans')->where('stock_count_id', $count->id)
                ->whereIn('plant_unit_id', PlantUnit::where('code', $code)->select('id'))->delete();
        }, 3);
    }

    /**
     * Xem trước kết quả (cũng là căn cứ khi chốt): mỗi dòng phiếu -> số chậu cần thấy, đã quét, mã chậu thiếu, mã chậu tìm lại.
     *
     * @return array<int, array{expected: int, scanned: int, missing: list<string>, found: list<string>}> item_id => ...
     */
    public function preview(StockCount $count): array
    {
        $items = $count->items()->get(['id', 'plant_id']);
        $scanned = PlantUnit::whereIn('id', DB::table('stock_count_scans')->where('stock_count_id', $count->id)->select('plant_unit_id'))
            ->get(['id', 'plant_id', 'code', 'status'])->groupBy('plant_id');
        $expected = $this->steadyOnShelf($count, $items->pluck('plant_id')->all())->groupBy('plant_id');
        $out = [];
        foreach ($items as $item) {
            $seen = $scanned->get($item->plant_id, collect());
            $out[$item->id] = [
                'expected' => $expected->get($item->plant_id, collect())->count(),
                'scanned' => $seen->count(),
                'missing' => $expected->get($item->plant_id, collect())->pluck('code')->diff($seen->pluck('code'))->values()->all(),
                'found' => $seen->where('status', PlantUnitStatus::Lost)->pluck('code')->values()->all(),
            ];
        }

        return $out;
    }

    public function complete(StockCount $count, User $admin): StockCount
    {
        $this->assertAdmin($admin);

        return DB::transaction(function () use ($count, $admin) {
            $count = $this->lockDraft($count);
            $items = $count->items()->get()->keyBy('plant_id');
            [$plants, $changes] = $this->lockChanges($count, $items);
            $short = $this->shortfalls(collect($changes)->map(fn ($c, $plantId) => [
                'plant' => $plants->get($plantId), 'missing' => $c['missing']->count(), 'found' => $c['found']->count(),
            ])->filter(fn ($c) => $c['plant'] !== null)->all());
            if ($short !== []) {
                throw new BusinessException('Chưa chốt được phiếu '.$count->code.': '.implode(' ', $short));
            }
            [$lostPots, $lostValue] = $this->lostTotals($items, $changes);
            if ($count->created_by === $admin->id && ($warn = $this->secondAdminNeeded($lostPots, $lostValue)) !== null) {
                throw new BusinessException("Phiếu {$count->code}: {$warn}");
            }
            $this->applyChanges($count, $items, $changes, $plants, $admin);
            $count->forceFill(['status' => StockCountStatus::Completed, 'completed_by' => $admin->id, 'completed_at' => now()])->save();
            $this->notices->notify($count->created_by, 'stock_count', "Phiếu kiểm kê {$count->code} đã được chốt",   // báo người lập
                'Tồn kho đã được điều chỉnh theo số chậu quét được.', route('admin.stock-counts.show', $count, false));

            return $count;
        }, 3);
    }

    /**
     * Khóa cây có chậu thiếu / tìm thấy (id tăng) rồi chính các chậu đó, rồi đọc lại: chậu đổi trạng thái giữa chừng
     * (vừa giao, vừa vào phiếu lỗi...) thì bỏ qua, không tính oan.
     *
     * @param  Collection<int, StockCountItem>  $items  theo plant_id
     * @return array{0: Collection<int, Plant>, 1: array<int, array{missing: Collection<int, PlantUnit>, found: Collection<int, PlantUnit>}>}
     */
    private function lockChanges(StockCount $count, Collection $items): array
    {
        $preview = $this->preview($count);
        $codes = collect($preview)->flatMap(fn ($p) => [...$p['missing'], ...$p['found']])->all();
        $changing = PlantUnit::whereIn('code', $codes)->pluck('plant_id')->unique()->all();
        $plants = $this->inventory->lockPlants($changing);
        $units = PlantUnit::whereIn('code', $codes)->orderBy('id')->lockForUpdate()->get();
        $steady = $this->steadyOnShelf($count, $changing)->modelKeys();     // đọc lại sau khi khóa
        $changes = [];
        foreach ($items as $plantId => $item) {
            $p = $preview[$item->id];
            $changes[$plantId] = [
                'missing' => $units->filter(fn (PlantUnit $u) => in_array($u->code, $p['missing'], true) && $u->status === PlantUnitStatus::InStock
                    && in_array($u->id, $steady, true)),
                'found' => $units->filter(fn (PlantUnit $u) => in_array($u->code, $p['found'], true) && $u->status === PlantUnitStatus::Lost),
            ];
        }

        return [$plants, $changes];
    }

    /**
     * Số chậu thất lạc và giá trị theo giá vốn chụp lúc lập phiếu (mức một người tự chốt: secondAdminNeeded).
     *
     * @param  Collection<int, StockCountItem>  $items  theo plant_id
     * @param  array<int, array{missing: Collection<int, PlantUnit>, found: Collection<int, PlantUnit>}>  $changes
     * @return array{0: int, 1: int}
     */
    private function lostTotals(Collection $items, array $changes): array
    {
        $pots = 0;
        $value = 0;
        foreach ($items as $plantId => $item) {
            $pots += $changes[$plantId]['missing']->count();
            $value += $changes[$plantId]['missing']->count() * $item->unit_cost;
        }

        return [$pots, $value];
    }

    /**
     * Ghi chênh lệch vào sổ kho (trả chậu tìm thấy về trước, rồi mới trừ chậu thiếu) và chốt số trên từng dòng phiếu.
     * Tồn trên sổ lấy lúc CHỐT (không phải lúc mở phiếu): đơn đặt / hủy trong lúc đếm làm số lúc mở phiếu cũ đi,
     * tính "sau kiểm kê" từ số cũ có thể ra âm (vd shop vừa hủy đơn đang giữ chậu thiếu rồi chốt lại).
     *
     * @param  Collection<int, StockCountItem>  $items  theo plant_id
     * @param  array<int, array{missing: Collection<int, PlantUnit>, found: Collection<int, PlantUnit>}>  $changes
     * @param  Collection<int, Plant>  $plants  đã khóa
     */
    private function applyChanges(StockCount $count, Collection $items, array $changes, Collection $plants, User $admin): void
    {
        $stockNow = Plant::withTrashed()->whereIn('id', $items->keys())->pluck('stock', 'id');
        foreach ($items as $plantId => $item) {
            ['missing' => $missing, 'found' => $found] = $changes[$plantId];
            $system = (int) ($plants->get($plantId)->stock ?? $stockNow[$plantId] ?? $item->system_qty);
            if ($found->isNotEmpty()) {
                $this->inventory->move($plants[$plantId], StockMovementType::Adjustment, $found->count(), unitCost: $item->unit_cost,
                    note: "Kiểm kê {$count->code}: tìm thấy lại", by: $admin->id, countItem: $item, units: new Collection($found->values()->all()));
            }
            if ($missing->isNotEmpty()) {
                $this->inventory->move($plants[$plantId], StockMovementType::Adjustment, -$missing->count(), unitCost: $item->unit_cost,
                    note: "Kiểm kê {$count->code}: không thấy trên kệ", by: $admin->id, countItem: $item, units: new Collection($missing->values()->all()));
            }
            $item->update(['system_qty' => $system, 'counted_qty' => $system + $found->count() - $missing->count()]);
        }
    }

    /**
     * Chậu "trong kho" nằm yên từ lúc mở phiếu (không có sự kiện nào sau mốc unit_event_mark): những chậu phải thấy khi quét.
     *
     * @param  list<int>  $plantIds
     * @return Collection<int, PlantUnit>
     */
    private function steadyOnShelf(StockCount $count, array $plantIds): Collection
    {
        return PlantUnit::whereIn('plant_id', $plantIds)->where('status', PlantUnitStatus::InStock->value)
            ->where(PlantUnitService::notHeld())                              // chậu đang bị phiếu chờ duyệt giữ: để riêng, không tính mất
            ->when($count->unit_event_mark !== null,
                fn ($q) => $q->whereNotExists(fn ($e) => $e->from('plant_unit_events')->whereColumn('plant_unit_events.plant_unit_id', 'plant_units.id')
                    ->where('plant_unit_events.id', '>', $count->unit_event_mark)),
                fn ($q) => $q->where('status_changed_at', '<', $count->created_at))      // phiếu mở trước khi có cột mốc
            ->get(['id', 'plant_id', 'code']);
    }

    /**
     * Cảnh báo trên trang phiếu: nếu chốt như hiện tại thì có cần quản trị viên khác người tạo phiếu chốt không.
     *
     * @param  array<int, array{expected:int, scanned:int, missing:list<string>, found:list<string>}>  $preview  theo id dòng phiếu
     */
    public function previewSecondAdmin(StockCount $count, array $preview): ?string
    {
        $pots = 0;
        $value = 0;
        foreach ($count->items as $item) {
            $n = count($preview[$item->id]['missing'] ?? []);
            $pots += $n;
            $value += $n * $item->unit_cost;
        }

        return $this->secondAdminNeeded($pots, $value);
    }

    /** Thất lạc vượt mức một người tự chốt: câu báo; trong mức: null. */
    private function secondAdminNeeded(int $lostPots, int $lostValue): ?string
    {
        $maxPots = (int) config('shop.stock_count.self_complete_max_lost_pots', 2);
        $maxValue = (int) config('shop.stock_count.self_complete_max_lost_value', 500000);
        if ($lostPots <= $maxPots && $lostValue <= $maxValue) {
            return null;
        }

        return "ghi thất lạc {$lostPots} chậu (".Format::money($lostValue)."), vượt mức một người tự chốt ({$maxPots} chậu / "
            .Format::money($maxValue).'): cần một quản trị viên khác người tạo phiếu chốt.';
    }

    /**
     * Cảnh báo trên trang phiếu (đọc, không khóa): cây nào đang thiếu nhiều chậu hơn số còn bán được.
     *
     * @param  array<int, array{expected:int, scanned:int, missing:list<string>, found:list<string>}>  $preview  theo id dòng phiếu
     * @return list<string>
     */
    public function previewShortfalls(StockCount $count, array $preview): array
    {
        $rows = [];
        foreach ($count->items as $item) {
            $p = $preview[$item->id] ?? null;
            if ($p !== null && $item->plant !== null && count($p['missing']) > 0) {
                $rows[$item->plant_id] = ['plant' => $item->plant, 'missing' => count($p['missing']), 'found' => count($p['found'])];
            }
        }

        return $this->shortfalls($rows);
    }

    /**
     * Cây có số chậu thiếu vượt (tồn bán được + chậu tìm thấy lại): các chậu còn lại trên kệ đều đã có đơn giữ,
     * nên không thể trừ tồn. Trả về câu báo cho từng cây, kèm mã các đơn đang giữ chậu của cây đó.
     *
     * @param  array<int, array{plant: Plant, missing: int, found: int}>  $rows  theo plant_id
     * @return list<string>
     */
    private function shortfalls(array $rows): array
    {
        $reserved = InventoryService::reservedQuantities(array_keys($rows));
        $freeMap = [];
        foreach ($rows as $plantId => $r) {
            $freeMap[$plantId] = max(0, $r['plant']->stock - ($reserved[$plantId] ?? 0));
        }
        $short = array_filter($rows, fn ($r, $pid) => $freeMap[$pid] < $r['missing'] - $r['found'], ARRAY_FILTER_USE_BOTH);
        if ($short === []) {
            return [];
        }
        $orders = OrderItem::query()->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereIn('order_items.plant_id', array_keys($short))
            ->whereIn('orders.status', array_map(fn (OrderStatus $s) => $s->value, OrderStatus::reservingStock()))
            ->orderBy('orders.id')->get(['order_items.plant_id', 'orders.code'])
            ->groupBy('plant_id')->map(fn ($g) => $g->pluck('code')->unique()->values()->all());

        $out = [];
        foreach ($short as $plantId => $r) {
            $free = $freeMap[$plantId];
            $need = $r['missing'] - $r['found'] - $free;
            $codes = $orders->get($plantId, []);
            $out[] = "\"{$r['plant']->name}\" thiếu {$r['missing']} chậu trên kệ nhưng chỉ còn {$free} chậu chưa có đơn"
                .($r['found'] > 0 ? " (và {$r['found']} chậu tìm thấy lại)" : '')
                .": cần hủy hoặc giảm {$need} cây ở các đơn đang giữ chậu (".($codes === [] ? 'không tìm thấy đơn' : implode(', ', $codes)).') rồi chốt lại.';
        }

        return $out;
    }

    public function cancel(StockCount $count, User $by): StockCount
    {
        $this->assertCounter($by);

        return DB::transaction(function () use ($count) {
            $count = $this->lockDraft($count);
            $count->forceFill(['status' => StockCountStatus::Cancelled])->save();

            return $count;
        }, 3);
    }

    private function lockDraft(StockCount $count): StockCount
    {
        $locked = StockCount::whereKey($count->id)->lockForUpdate()->firstOrFail();
        if ($locked->status !== StockCountStatus::Draft) {
            throw new BusinessException("Phiếu {$locked->code} đã {$locked->statusLabel()}, không sửa được nữa.");
        }

        return $locked;
    }

    private function assertAdmin(User $user): void
    {
        if (! $user->isAdmin()) {
            throw new BusinessException('Chỉ quản trị viên chốt phiếu kiểm kê.');
        }
    }

    /** Lập / quét / ghi chú / hủy phiếu: NV kho (quyền Kho) hoặc quản trị viên. */
    private function assertCounter(User $user): void
    {
        if (! $user->hasPermission('inventory')) {
            throw new BusinessException('Kiểm kê do NV kho (quyền Kho) làm.');
        }
    }
}
