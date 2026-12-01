<?php

namespace App\Services\Reports;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Số liệu trang Thống kê cho MỘT kỳ và kỳ dài bằng nhau liền trước (tách khỏi DashboardController ngày 01/12: controller chỉ
 * chọn kỳ và trả view). Mọi số tiền "doanh thu" dùng chung NET_GOODS và mốc ngày hoàn thành đơn (completed_at).
 * Chỉ đọc; khoảng 8 câu SQL, không tăng theo số đơn.
 */
final class DashboardReport
{
    /**
     * Doanh thu hàng hóa thuần của 1 đơn: tiền hàng sau mọi giảm giá (không gồm phí ship),
     * trừ phần đã hoàn của chính đơn đó (khiếu nại cây chết...), không âm. Dùng chung cho thẻ, biểu đồ, top khách.
     */
    public const NET_GOODS = 'GREATEST(0, CAST(subtotal AS SIGNED) - CAST(member_discount AS SIGNED)'
        .' - CAST(coupon_discount AS SIGNED) - CAST(refunded_amount AS SIGNED))';

    /** Giá trị dòng hàng sau giảm giá phân bổ (dùng cho doanh thu theo danh mục / theo cây). */
    private const LINE_NET = '(CAST(order_items.line_subtotal AS SIGNED) - CAST(order_items.member_discount AS SIGNED) - CAST(order_items.coupon_discount AS SIGNED))';

    /**
     * Màu biểu đồ tròn, gán theo THỨ TỰ cố định (phần lớn nhất màu 1...). Bộ 6 màu đã kiểm tra: các cặp màu kề nhau
     * phân biệt được cả với người mù màu đỏ-lục; vài màu nhạt trên nền trắng nên chú thích luôn ghi tên + số + %.
     */
    public const PALETTE = ['#257de0', '#f47230', '#00b894', '#f2a600', '#ee7fac', '#008a17'];

    public const OTHER_COLOR = '#a3aca6';

    /**
     * @param  Carbon  $from  đầu kỳ (UTC)
     * @param  Carbon  $prev  đầu kỳ trước (UTC), kỳ trước dài bằng kỳ này, liền trước
     * @param  Carbon  $to  hết kỳ (UTC, không tính)
     */
    public function __construct(private Carbon $from, private Carbon $prev, private Carbon $to) {}

    /**
     * Thẻ số liệu kỳ này + kỳ trước (đơn HOÀN THÀNH theo ngày hoàn thành): doanh thu, giá vốn, lợi nhuận gộp,
     * số đơn, giá trị TB/đơn, phí ship thu được.
     *
     * @return array{cur: array<string, int>, prev: array<string, int>}
     */
    public function stats(): array
    {
        $row = Order::status(OrderStatus::Completed)->where('completed_at', '>=', $this->prev)->where('completed_at', '<', $this->to)
            ->selectRaw('SUM(CASE WHEN completed_at >= ? THEN '.self::NET_GOODS.' ELSE 0 END) AS cur_rev, '
                .'SUM(CASE WHEN completed_at < ? THEN '.self::NET_GOODS.' ELSE 0 END) AS prev_rev, '
                .'SUM(completed_at >= ?) AS cur_n, SUM(completed_at < ?) AS prev_n, '
                .'SUM(CASE WHEN completed_at >= ? THEN shipping_fee - shipping_discount ELSE 0 END) AS cur_ship, '
                .'SUM(CASE WHEN completed_at < ? THEN shipping_fee - shipping_discount ELSE 0 END) AS prev_ship',
                array_fill(0, 6, $this->from))->toBase()->first();
        $cogs = OrderItem::join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.status', OrderStatus::Completed->value)->where('orders.completed_at', '>=', $this->prev)->where('orders.completed_at', '<', $this->to)
            ->selectRaw('SUM(CASE WHEN orders.completed_at >= ? THEN order_items.unit_cost * order_items.quantity ELSE 0 END) AS cur, '
                .'SUM(CASE WHEN orders.completed_at < ? THEN order_items.unit_cost * order_items.quantity ELSE 0 END) AS prev', [$this->from, $this->from])
            ->toBase()->first();

        $make = function (string $p) use ($row, $cogs) {
            $revenue = (int) ($row->{$p.'_rev'} ?? 0);
            $orders = (int) ($row->{$p.'_n'} ?? 0);
            $cost = (int) ($cogs->{$p} ?? 0);

            return ['revenue' => $revenue, 'cogs' => $cost, 'profit' => $revenue - $cost, 'orders' => $orders,
                'aov' => $orders ? intdiv($revenue, $orders) : 0, 'shipping' => (int) ($row->{$p.'_ship'} ?? 0)];
        };

        return ['cur' => $make('cur'), 'prev' => $make('prev')];
    }

    /**
     * Doanh thu + số đơn hoàn thành của kỳ, theo NGÀY giờ hiển thị (kỳ dài: theo THÁNG); ngày / tháng không có đơn vẫn có mặt,
     * giá trị 0. Một câu SQL. Kỳ trước (để so sánh) lấy từ stats() nên cùng một công thức.
     *
     * @param  Carbon  $firstDay  ngày đầu kỳ (giờ hiển thị, 00:00)
     * @param  Carbon  $lastDay  ngày cuối kỳ (giờ hiển thị, 00:00)
     * @return array{days: list<array{date: string, label: string, revenue: int, orders: int}>, total: int, orders: int, unit: string}
     */
    public function trend(Carbon $firstDay, Carbon $lastDay, bool $byMonth = false): array
    {
        $offset = $lastDay->format('P');                                    // vd +07:00 (Việt Nam không đổi giờ theo mùa)
        $bucket = $byMonth ? "DATE_FORMAT(CONVERT_TZ(completed_at, '+00:00', ?), '%Y-%m')" : "DATE(CONVERT_TZ(completed_at, '+00:00', ?))";
        $rows = Order::status(OrderStatus::Completed)
            ->where('completed_at', '>=', $this->from)->where('completed_at', '<', $this->to)
            ->selectRaw("{$bucket} as d, SUM(".self::NET_GOODS.') as revenue, COUNT(*) as n', [$offset])
            ->groupBy('d')->toBase()->get()->keyBy('d');

        $days = [];
        if ($byMonth) {
            for ($m = $firstDay->copy()->startOfMonth(); $m->lte($lastDay); $m->addMonth()) {
                $row = $rows->get($m->format('Y-m'));
                $days[] = ['date' => $m->format('Y-m'), 'label' => $m->format('m/Y'), 'revenue' => (int) ($row->revenue ?? 0), 'orders' => (int) ($row->n ?? 0)];
            }
        } else {
            for ($day = $firstDay->copy(); $day->lte($lastDay); $day->addDay()) {
                $row = $rows->get($day->toDateString());
                $days[] = ['date' => $day->toDateString(), 'label' => $day->format('d/m'), 'revenue' => (int) ($row->revenue ?? 0), 'orders' => (int) ($row->n ?? 0)];
            }
        }

        return [
            'days' => $days,
            'total' => array_sum(array_column($days, 'revenue')),
            'orders' => array_sum(array_column($days, 'orders')),
            'unit' => $byMonth ? 'tháng' : 'ngày',
        ];
    }

    /**
     * Đơn ĐẶT trong kỳ theo tình trạng hiện tại (biểu đồ tròn "Tình trạng đơn") + tỉ lệ hủy / trả hàng.
     * completed + processing + returned + cancelled = placed.
     *
     * @return array{placed: int, completed: int, processing: int, returned: int, cancelled: int}
     */
    public function rates(): array
    {
        $row = Order::where('placed_at', '>=', $this->from)->where('placed_at', '<', $this->to)
            ->selectRaw('COUNT(*) AS placed, SUM(status = ?) AS completed, SUM(status = ?) AS cancelled, SUM(status IN (?, ?)) AS returned', [
                OrderStatus::Completed->value, OrderStatus::Cancelled->value, OrderStatus::Returning->value, OrderStatus::Returned->value,
            ])
            ->toBase()->first();
        $placed = (int) ($row->placed ?? 0);
        $completed = (int) ($row->completed ?? 0);
        $cancelled = (int) ($row->cancelled ?? 0);
        $returned = (int) ($row->returned ?? 0);

        return ['placed' => $placed, 'completed' => $completed, 'processing' => $placed - $completed - $cancelled - $returned,
            'returned' => $returned, 'cancelled' => $cancelled];
    }

    /**
     * Giá trị hàng bán theo danh mục (dòng hàng sau giảm giá, đơn hoàn thành trong kỳ).
     * Màu đi theo DANH MỤC (thứ tự id), không theo hạng: đổi kỳ thống kê không đổi màu. Danh mục thứ 7 trở đi màu "Khác".
     *
     * @return list<array{name: string, revenue: int, qty: int, color: string}>
     */
    public function byCategory(): array
    {
        $palette = Category::orderBy('id')->limit(count(self::PALETTE))->pluck('id')->flip()->all();

        return $this->completedLines()
            ->join('plants', 'plants.id', '=', 'order_items.plant_id')
            ->join('categories', 'categories.id', '=', 'plants.category_id')
            ->groupBy('categories.id', 'categories.name')
            ->selectRaw('categories.id AS id, categories.name AS name, SUM('.self::LINE_NET.') AS revenue, SUM(order_items.quantity) AS qty')
            ->orderByDesc('revenue')->toBase()->get()
            // Xếp theo thứ tự màu (= thứ tự danh mục): hai phần cạnh nhau trên vòng luôn là cặp màu đã kiểm tra dễ phân biệt
            ->sortBy(fn ($x) => $palette[(int) $x->id] ?? count(self::PALETTE))
            ->map(fn ($x) => ['name' => (string) $x->name, 'revenue' => (int) $x->revenue, 'qty' => (int) $x->qty,
                'color' => self::PALETTE[$palette[(int) $x->id] ?? -1] ?? self::OTHER_COLOR])->values()->all();
    }

    /**
     * Đơn hoàn thành trong kỳ theo cách thanh toán: doanh thu hàng hóa (cùng công thức thẻ doanh thu) + số đơn.
     *
     * @return list<array{label: string, value: int, orders: int, color: string}>
     */
    public function byPayment(): array
    {
        $rows = Order::status(OrderStatus::Completed)->where('completed_at', '>=', $this->from)->where('completed_at', '<', $this->to)
            ->groupBy('payment_method')->selectRaw('payment_method, SUM('.self::NET_GOODS.') AS revenue, COUNT(*) AS n')
            ->toBase()->get()->keyBy('payment_method');
        $out = [];
        foreach (PaymentMethod::cases() as $i => $m) {                       // màu cố định theo cách thanh toán
            $row = $rows->get($m->value);
            $label = match ($m) {                                             // nhãn ngắn cho chú thích biểu đồ
                PaymentMethod::Cod => 'COD (tiền mặt)',
                PaymentMethod::Vnpay => 'VNPay',
                PaymentMethod::BankTransfer => 'Chuyển khoản',
            };
            $out[] = ['label' => $label, 'value' => (int) ($row->revenue ?? 0), 'orders' => (int) ($row->n ?? 0), 'color' => self::PALETTE[$i]];
        }

        return $out;
    }

    /**
     * Top 5 cây theo doanh thu, kèm lợi nhuận gộp (doanh thu dòng − giá vốn lúc bán).
     *
     * @return list<array{name: string, revenue: int, profit: int, qty: int}>
     */
    public function topPlants(): array
    {
        return $this->completedLines()
            ->groupBy('order_items.plant_id', 'order_items.plant_name')
            ->selectRaw('order_items.plant_name AS name, SUM('.self::LINE_NET.') AS revenue, '
                .'SUM('.self::LINE_NET.' - CAST(order_items.unit_cost * order_items.quantity AS SIGNED)) AS profit, SUM(order_items.quantity) AS qty')
            ->orderByDesc('revenue')->limit(5)->toBase()->get()
            ->map(fn ($x) => ['name' => (string) $x->name, 'revenue' => (int) $x->revenue, 'profit' => (int) $x->profit, 'qty' => (int) $x->qty])->values()->all();
    }

    /**
     * Top 5 khách theo doanh thu hàng hóa trong kỳ.
     *
     * @return list<array{id: int, name: string, email: string, revenue: int, orders: int}>
     */
    public function topCustomers(): array
    {
        return Order::status(OrderStatus::Completed)->where('completed_at', '>=', $this->from)->where('completed_at', '<', $this->to)
            ->join('users', 'users.id', '=', 'orders.user_id')
            ->groupBy('users.id', 'users.name', 'users.email')
            ->selectRaw('users.id AS id, users.name AS name, users.email AS email, SUM('.str_replace(['subtotal', 'member_discount', 'coupon_discount', 'refunded_amount'],
                ['orders.subtotal', 'orders.member_discount', 'orders.coupon_discount', 'orders.refunded_amount'], self::NET_GOODS).') AS revenue, COUNT(*) AS n')
            ->orderByDesc('revenue')->limit(5)->toBase()->get()
            ->map(fn ($x) => ['id' => (int) $x->id, 'name' => (string) $x->name, 'email' => (string) $x->email, 'revenue' => (int) $x->revenue, 'orders' => (int) $x->n])
            ->values()->all();
    }

    /**
     * Dòng hàng của đơn hoàn thành trong kỳ này.
     *
     * @return Builder<OrderItem>
     */
    private function completedLines(): Builder
    {
        return OrderItem::join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.status', OrderStatus::Completed->value)
            ->where('orders.completed_at', '>=', $this->from)->where('orders.completed_at', '<', $this->to);
    }
}
