<?php

namespace App\Services;

use App\Enums\DefectReportStatus;
use App\Enums\GoodsReceiptStatus;
use App\Enums\PlantUnitStatus;
use App\Enums\PurchaseRequestStatus;
use App\Enums\ReceiptAdjustmentStatus;
use App\Enums\StockCountStatus;
use App\Models\Order;
use App\Models\Plant;
use App\Models\User;
use App\Support\Format;
use App\Support\Search;
use App\Support\UnitCode;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Ô tìm nhanh trên đầu mọi trang quản trị (01/12): một từ khóa tìm cùng lúc đơn hàng (mã đơn, SĐT, tên người nhận), cây (tên, SKU),
 * chậu (mã trên tem) và chứng từ (yêu cầu nhập, phiếu nhập, điều chỉnh nhập, phiếu kiểm kê, phiếu báo lỗi).
 *
 * Mỗi người chỉ thấy nhóm kết quả mà nhóm quyền của mình mở được: đúng quyền của trang đích (đơn: orders / fulfillment; cây:
 * catalog / inventory; chậu, kiểm kê, phiếu lỗi: inventory; yêu cầu nhập, phiếu nhập, điều chỉnh nhập: purchasing; quản trị viên: tất cả).
 * Chỉ đọc. Tối đa 4 câu SQL cho mọi nhóm (chậu, đơn, cây, chứng từ gộp UNION ALL), không tăng theo dữ liệu.
 *
 * @phpstan-type Hit array{name: string, meta: string, badge: string|null, price: string|null, image: string|null, url: string, exact: bool}
 * @phpstan-type Group array{key: string, title: string, icon: string, items: list<Hit>, more_url: string|null}
 */
final class AdminSearchService
{
    /** Số kết quả mỗi nhóm trong danh sách gợi ý khi gõ. */
    public const SUGGEST_LIMIT = 4;

    /** Số kết quả mỗi nhóm trên trang kết quả (Enter); nhiều hơn thì có link mở danh sách đầy đủ của nhóm. */
    public const PAGE_LIMIT = 20;

    /** [nhóm quyền (có một trong các nhóm), chữ ngắn trong ô tìm, mô tả trên trang kết quả] */
    private const SCOPES = [
        [['orders', 'fulfillment'], 'đơn, SĐT', 'đơn hàng: mã đơn, số điện thoại, tên người nhận'],
        [['catalog', 'inventory'], 'cây', 'cây: tên hoặc mã SKU'],
        [['inventory'], 'mã chậu', 'chậu: mã trên tem (quét tem hoặc gõ 8 ký tự)'],
        [['purchasing'], 'mã phiếu', 'yêu cầu nhập (YCN-…), phiếu nhập (PN-…), điều chỉnh nhập (DC-…)'],
        [['inventory'], 'mã phiếu', 'phiếu kiểm kê (KK-…), phiếu báo lỗi (BL-…)'],
    ];

    /** Loại chứng từ => [bảng, tên loại, nhóm quyền, route chi tiết, route danh sách, icon] (quyền = quyền của trang chứng từ đó) */
    public const DOCUMENTS = [
        'purchase_request' => ['purchase_requests', 'Yêu cầu nhập', 'purchasing', 'admin.purchase-requests.show', 'admin.purchase-requests.index', 'fa-clipboard-list'],
        'goods_receipt' => ['goods_receipts', 'Phiếu nhập kho', 'purchasing', 'admin.goods-receipts.show', 'admin.goods-receipts.index', 'fa-truck-ramp-box'],
        'receipt_adjustment' => ['receipt_adjustments', 'Điều chỉnh nhập / trả NCC', 'purchasing', 'admin.receipt-adjustments.show', 'admin.receipt-adjustments.index', 'fa-right-left'],
        'stock_count' => ['stock_counts', 'Phiếu kiểm kê', 'inventory', 'admin.stock-counts.show', 'admin.stock-counts.index', 'fa-clipboard-check'],
        'defect_report' => ['defect_reports', 'Phiếu báo lỗi', 'inventory', 'admin.defect-reports.show', 'admin.defect-reports.index', 'fa-triangle-exclamation'],
    ];

    /**
     * Người xem tìm được gì: [chữ ngắn, mô tả]. Rỗng = không có nhóm quyền nào tìm được (ô tìm không hiện). Không chạy SQL.
     *
     * @return list<array{string, string}>
     */
    public function scopes(User $user): array
    {
        $out = [];
        foreach (self::SCOPES as [$perms, $short, $long]) {
            if ($user->hasAnyPermission(...$perms)) {
                $out[] = [$short, $long];
            }
        }

        return $out;
    }

    /** Chữ gợi ý trong ô tìm, theo quyền: vd "Tìm đơn, SĐT, cây, mã chậu, mã phiếu…". */
    public function placeholder(User $user): string
    {
        return 'Tìm '.implode(', ', array_unique(array_column($this->scopes($user), 0))).'…';
    }

    /**
     * Kết quả theo nhóm; nhóm có kết quả khớp đúng mã (mã đơn, SKU, mã phiếu, mã chậu) đứng đầu.
     *
     * @return list<Group>
     */
    public function search(User $user, string $q, int $limit): array
    {
        $q = Search::clean($q);
        if ($q === '') {
            return [];
        }

        $groups = [];
        if ($user->hasPermission('inventory') && ($code = UnitCode::normalize($q)) !== null) {
            $groups[] = $this->units($code);
        }
        if ($user->hasAnyPermission('orders', 'fulfillment')) {
            $groups[] = $this->orders($q, $limit);
        }
        if ($user->hasAnyPermission('catalog', 'inventory')) {
            $groups[] = $this->plants($q, $limit, $user->hasPermission('inventory'));
        }
        array_push($groups, ...$this->documents($user, $q, $limit));

        $groups = array_values(array_filter($groups, fn (array $g) => $g['items'] !== []));
        $exact = fn (array $g) => in_array(true, array_column($g['items'], 'exact'), true);
        usort($groups, fn (array $a, array $b) => $exact($b) <=> $exact($a));     // usort giữ thứ tự cũ khi bằng nhau (PHP 8)

        return $groups;
    }

    /**
     * Chậu: chỉ khớp đúng mã (tem in đủ 8 ký tự, máy quét gõ đủ), kèm tên cây và đơn đã giao chậu đó.
     *
     * @return Group
     */
    private function units(string $code): array
    {
        $unit = DB::table('plant_units as u')->join('plants as p', 'p.id', '=', 'u.plant_id')
            ->leftJoin('order_items as oi', 'oi.id', '=', 'u.order_item_id')->leftJoin('orders as o', 'o.id', '=', 'oi.order_id')
            ->where('u.code', $code)->first(['u.code', 'u.status', 'p.name', 'o.code as order_code']);

        $items = $unit === null ? [] : [$this->hit(
            name: 'Chậu '.UnitCode::format($unit->code),
            meta: $unit->name.($unit->order_code ? ' · đơn '.$unit->order_code : ''),
            url: route('admin.units.index', ['ma' => $unit->code]),
            badge: PlantUnitStatus::tryFrom($unit->status)?->label(),
            exact: true,
        )];

        return ['key' => 'units', 'title' => 'Mã chậu', 'icon' => 'fa-qrcode', 'items' => $items, 'more_url' => null];
    }

    /**
     * Đơn: mã đơn, tên người nhận, SĐT (gõ "090 123 4567" hay "+84 90..." vẫn khớp số đã lưu "0901234567" / "+84901234567").
     *
     * @return Group
     */
    private function orders(string $q, int $limit): array
    {
        $phones = $this->phoneVariants($q);
        $orders = Order::query()->select(['id', 'code', 'recipient_name', 'phone', 'status', 'total', 'created_at'])
            ->where(function ($w) use ($q, $phones) {
                $w->where('code', 'like', Search::contains($q))->orWhere('recipient_name', 'like', Search::contains($q))
                    ->orWhere('phone', 'like', Search::contains($q));
                foreach ($phones as $phone) {
                    $w->orWhere('phone', 'like', Search::contains($phone));
                }
            })
            ->orderByRaw('code = ? DESC', [$q])->orderByDesc('id')->limit($limit + 1)->get();

        return ['key' => 'orders', 'title' => 'Đơn hàng', 'icon' => 'fa-receipt',
            'items' => $orders->take($limit)->map(fn (Order $o) => $this->hit(
                name: $o->code.' · '.$o->recipient_name,
                meta: $o->phone.' · '.Format::datetime($o->created_at),
                url: route('admin.orders.show', $o),
                badge: $o->status->label(),
                price: Format::money($o->total),
                exact: strcasecmp($o->code, $q) === 0,
            ))->values()->all(),
            'more_url' => $orders->count() > $limit ? route('admin.orders.index', ['q' => $q]) : null];
    }

    /**
     * Cây: tên hoặc SKU. Người có quyền Kho mở sổ kho của cây (thấy tồn); người chỉ có quyền Cây cảnh mở trang sửa cây (thấy giá).
     *
     * @return Group
     */
    private function plants(string $q, int $limit, bool $stockView): array
    {
        $plants = Plant::query()->select(['id', 'name', 'sku', 'price', 'stock', 'reorder_point', 'is_active', 'image'])
            ->where(fn ($x) => $x->where('name', 'like', Search::contains($q))->orWhere('sku', 'like', Search::contains($q)))
            ->orderByRaw('sku = ? DESC', [$q])->orderByRaw('name LIKE ? DESC', [Search::startsWith($q)])->orderBy('name')
            ->limit($limit + 1)->get();

        return ['key' => 'plants', 'title' => 'Cây cảnh', 'icon' => 'fa-leaf',
            'items' => $plants->take($limit)->map(fn (Plant $p) => $this->hit(
                name: $p->name,
                meta: 'SKU '.$p->sku.($p->is_active ? '' : ' · ngừng bán'),
                url: $stockView ? route('admin.inventory.show', $p) : route('admin.plants.edit', $p),
                badge: $stockView && $p->stock <= $p->reorder_point ? ($p->stock === 0 ? 'Hết hàng' : 'Sắp hết') : null,
                price: $stockView ? 'Tồn '.$p->stock : Format::money($p->price),
                image: $p->image,
                exact: strcasecmp($p->sku, $q) === 0,
            ))->values()->all(),
            'more_url' => $plants->count() > $limit
                ? route($stockView ? 'admin.inventory.index' : 'admin.plants.index', ['q' => $q]) : null];
    }

    /**
     * Chứng từ theo mã, mỗi loại một nhóm; mọi loại người xem được phép mở gộp trong MỘT câu UNION ALL (mỗi phần tự giới hạn số dòng).
     *
     * @return list<Group>
     */
    private function documents(User $user, string $q, int $limit): array
    {
        $kinds = array_filter(self::DOCUMENTS, fn (array $d) => $user->hasPermission($d[2]));
        $query = null;
        foreach ($kinds as $kind => [$table]) {
            $part = DB::table($table)->selectRaw('? AS kind, id, code, status, created_at', [$kind])
                ->where('code', 'like', Search::contains($q))->orderByRaw('code = ? DESC', [$q])->orderByDesc('id')->limit($limit + 1);
            $query = $query instanceof Builder ? $query->unionAll($part) : $part;
        }
        if ($query === null) {
            return [];
        }
        $rows = $query->get()->groupBy('kind');

        $groups = [];
        foreach ($kinds as $kind => [, $label, , $show, $index, $icon]) {
            $found = $rows->get($kind, collect())->sort(fn ($a, $b) => [strcasecmp($b->code, $q) === 0, $b->id] <=> [strcasecmp($a->code, $q) === 0, $a->id])->values();
            $groups[] = ['key' => $kind, 'title' => $label, 'icon' => $icon,
                'items' => $found->take($limit)->map(fn ($row) => $this->hit(
                    name: $row->code,
                    meta: $label.' · lập '.Format::datetime(Carbon::parse($row->created_at, 'UTC')),
                    url: route($show, $row->id),
                    badge: $this->documentStatus($kind, $row->status),
                    exact: strcasecmp($row->code, $q) === 0,
                ))->values()->all(),
                'more_url' => $found->count() > $limit ? route($index, ['q' => $q]) : null];
        }

        return $groups;
    }

    private function documentStatus(string $kind, string $status): string
    {
        return match ($kind) {
            'purchase_request' => PurchaseRequestStatus::tryFrom($status)?->label(),
            'goods_receipt' => GoodsReceiptStatus::tryFrom($status)?->label(),
            'stock_count' => StockCountStatus::tryFrom($status)?->label(),
            'defect_report' => DefectReportStatus::tryFrom($status)?->label(),
            'receipt_adjustment' => ReceiptAdjustmentStatus::tryFrom($status)?->label(),
            default => null,
        } ?? $status;
    }

    /**
     * Từ khóa trông như số điện thoại (chỉ chữ số, khoảng trắng, . - + ( )): thêm dạng chỉ chữ số, đổi qua lại đầu 0 <-> 84.
     *
     * @return list<string>
     */
    private function phoneVariants(string $q): array
    {
        $digits = preg_replace('/\D+/', '', $q) ?? '';
        if (strlen($digits) < 3 || preg_match('/^[\d\s.\-+()]+$/', $q) !== 1) {
            return [];
        }

        return array_values(array_unique(array_filter([
            $digits,
            str_starts_with($digits, '0') ? '84'.substr($digits, 1) : null,
            str_starts_with($digits, '84') ? '0'.substr($digits, 2) : null,
        ])));
    }

    /** @return Hit */
    private function hit(string $name, string $meta, string $url, ?string $badge = null, ?string $price = null, ?string $image = null, bool $exact = false): array
    {
        return ['name' => $name, 'meta' => $meta, 'badge' => $badge, 'price' => $price, 'image' => $image, 'url' => $url, 'exact' => $exact];
    }
}
