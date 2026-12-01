<?php

namespace App\Http\Controllers\Admin;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\StaffPermission;
use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\WorkQueueService;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Thống kê kinh doanh theo KỲ (7 / 30 / 90 ngày, tháng này), so với kỳ dài bằng nhau liền trước.
 * Mọi số tiền "doanh thu" dùng chung NET_GOODS và mốc ngày hoàn thành đơn (completed_at) theo giờ hiển thị của shop.
 * Chỉ đọc; ~8 câu SQL không tăng theo số đơn.
 */
class DashboardController extends Controller
{
    /**
     * Doanh thu hàng hóa thuần của 1 đơn: tiền hàng sau mọi giảm giá (không gồm phí ship),
     * trừ phần đã hoàn của chính đơn đó (khiếu nại cây chết...), không âm. Dùng chung cho thẻ, biểu đồ, top khách.
     */
    private const NET_GOODS = 'GREATEST(0, CAST(subtotal AS SIGNED) - CAST(member_discount AS SIGNED)'
        .' - CAST(coupon_discount AS SIGNED) - CAST(refunded_amount AS SIGNED))';

    /** Giá trị dòng hàng sau giảm giá phân bổ (dùng cho doanh thu theo danh mục / theo cây). */
    private const LINE_NET = '(CAST(order_items.line_subtotal AS SIGNED) - CAST(order_items.member_discount AS SIGNED) - CAST(order_items.coupon_discount AS SIGNED))';

    /**
     * Kỳ có sẵn (chủ shop 01/12: "chỉ cần 7 ngày, 1 tháng, tự chọn ngày hoặc năm"): khóa ?ky= => [nhãn, số ngày].
     * Ngoài ra: ?ky=nam&nam=YYYY (cả năm; năm nay thì tới hôm nay) và ?ky=tuy-chon&tu=YYYY-MM-DD&den=YYYY-MM-DD.
     */
    public const PERIODS = ['7' => ['7 ngày', 7], '30' => ['1 tháng', 30]];

    /** Khoảng tự chọn dài nhất (ngày). */
    public const MAX_CUSTOM_DAYS = 1096;

    /** Kỳ dài hơn số ngày này: biểu đồ gom theo tháng thay vì theo ngày. */
    public const DAILY_MAX_DAYS = 62;

    /** Kỳ mặc định (cũng là độ dài biểu đồ khi mở trang). */
    public const TREND_DAYS = 30;

    /**
     * Màu biểu đồ tròn, gán theo THỨ TỰ cố định (phần lớn nhất màu 1...). Bộ 6 màu đã kiểm tra: các cặp màu kề nhau
     * phân biệt được cả với người mù màu đỏ-lục; vài màu nhạt trên nền trắng nên chú thích luôn ghi tên + số + %.
     */
    public const PALETTE = ['#257de0', '#f47230', '#00b894', '#f2a600', '#ee7fac', '#008a17'];

    public const OTHER_COLOR = '#a3aca6';

    /** Màu tình trạng đơn: xanh lá = xong, xanh dương = đang xử lý, cam = trả hàng, đỏ = hủy. */
    public const STATUS_COLORS = ['completed' => '#0aac23', 'processing' => '#257de0', 'returned' => '#f18a59', 'cancelled' => '#dc3c3d'];

    public function index(Request $request, WorkQueueService $queue): View|RedirectResponse
    {
        $user = $request->user();
        if (! $user->hasPermission(StaffPermission::Reports)) {
            return redirect()->route('admin.tasks');                         // nhân viên không có "Thống kê": trang Việc cần làm
        }

        $tz = (string) config('shop.display_timezone');
        [$key, $label, $from, $to] = $this->period($request, $tz);           // ngày đầu / ngày cuối kỳ này (giờ VN, 00:00)
        $days = (int) round($from->diffInDays($to)) + 1;
        $prevFrom = $from->copy()->subDays($days);                          // kỳ trước dài bằng kỳ này, liền trước
        $range = ['from' => $from->copy()->utc(), 'prev' => $prevFrom->copy()->utc(), 'to' => $to->copy()->addDay()->utc()];
        $stats = $this->stats($range);
        $trend = $this->trend($from, $to, $range, $tz, $days > self::DAILY_MAX_DAYS);
        $trend['previous'] = $stats['prev']['revenue'];                     // kỳ trước: cùng công thức với thẻ doanh thu
        $trend['previousOrders'] = $stats['prev']['orders'];

        return view('admin.dashboard', [
            // Quản trị viên: việc chờ duyệt ngay đầu trang (dùng lại số đếm của menu, không thêm câu SQL)
            'approvals' => $user->isAdmin() ? array_values(array_filter($queue->items($user, ['admin'], rows: false), fn ($i) => $i->count > 0)) : [],
            'period' => $key, 'periodLabel' => $label, 'days' => $days,
            'from' => $from, 'to' => $to, 'prevLabel' => $prevFrom->format('d/m/Y').' – '.$from->copy()->subDay()->format('d/m/Y'),
            'stats' => $stats,
            'trend' => $trend,
            'rates' => $this->rates($range),
            'byCategory' => $this->byCategory($range),
            'byPayment' => $this->byPayment($range),
            'topPlants' => $this->topPlants($range),
            'topCustomers' => $this->topCustomers($range),
        ]);
    }

    /**
     * Thẻ số liệu kỳ này + kỳ trước (đơn HOÀN THÀNH theo ngày hoàn thành): doanh thu, giá vốn, lợi nhuận gộp,
     * số đơn, giá trị TB/đơn, phí ship thu được.
     *
     * @param  array{from: Carbon, prev: Carbon, to: Carbon}  $r
     * @return array{cur: array<string, int>, prev: array<string, int>}
     */
    private function stats(array $r): array
    {
        $row = Order::status(OrderStatus::Completed)->where('completed_at', '>=', $r['prev'])->where('completed_at', '<', $r['to'])
            ->selectRaw('SUM(CASE WHEN completed_at >= ? THEN '.self::NET_GOODS.' ELSE 0 END) AS cur_rev, '
                .'SUM(CASE WHEN completed_at < ? THEN '.self::NET_GOODS.' ELSE 0 END) AS prev_rev, '
                .'SUM(completed_at >= ?) AS cur_n, SUM(completed_at < ?) AS prev_n, '
                .'SUM(CASE WHEN completed_at >= ? THEN shipping_fee - shipping_discount ELSE 0 END) AS cur_ship, '
                .'SUM(CASE WHEN completed_at < ? THEN shipping_fee - shipping_discount ELSE 0 END) AS prev_ship',
                array_fill(0, 6, $r['from']))->toBase()->first();
        $cogs = OrderItem::join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.status', OrderStatus::Completed->value)->where('orders.completed_at', '>=', $r['prev'])->where('orders.completed_at', '<', $r['to'])
            ->selectRaw('SUM(CASE WHEN orders.completed_at >= ? THEN order_items.unit_cost * order_items.quantity ELSE 0 END) AS cur, '
                .'SUM(CASE WHEN orders.completed_at < ? THEN order_items.unit_cost * order_items.quantity ELSE 0 END) AS prev', [$r['from'], $r['from']])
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
     * Kỳ đang xem: [khóa, nhãn, ngày đầu, ngày cuối] theo giờ Việt Nam (00:00). Giá trị lạ -> kỳ mặc định (có cảnh báo
     * khi khoảng tự chọn sai). Ngày cuối không vượt quá hôm nay.
     *
     * @return array{0: string, 1: string, 2: Carbon, 3: Carbon}
     */
    private function period(Request $request, string $tz): array
    {
        $today = now($tz)->startOfDay();
        $key = (string) $request->query('ky', (string) self::TREND_DAYS);
        if ($key === 'nam') {
            $year = max($today->year - 20, min($today->year, (int) $request->query('nam', (string) $today->year)));
            $from = Carbon::create($year, 1, 1, 0, 0, 0, $tz);
            $to = $year === $today->year ? $today->copy() : Carbon::create($year, 12, 31, 0, 0, 0, $tz);

            return ['nam', "Năm {$year}", $from, $to];
        }
        if ($key === 'tuy-chon') {
            $day = fn (string $param) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->query($param)) === 1
                ? Carbon::createFromFormat('!Y-m-d', (string) $request->query($param), $tz) : null;
            $from = $day('tu');
            $to = $day('den');
            if ($from !== null && $to !== null && $from->lte($today)) {
                $to = $to->gt($today) ? $today->copy() : $to;
                if ($from->lte($to) && $from->diffInDays($to) < self::MAX_CUSTOM_DAYS) {
                    return ['tuy-chon', $from->format('d/m/Y').' – '.$to->format('d/m/Y'), $from, $to];
                }
            }
            session()->now('warning', 'Khoảng ngày không hợp lệ (từ ngày phải trước đến ngày, không quá 3 năm, không ở tương lai). Đang xem 1 tháng gần nhất.');
        }
        $key = array_key_exists($key, self::PERIODS) ? $key : (string) self::TREND_DAYS;
        $days = self::PERIODS[$key][1];

        return [$key, self::PERIODS[$key][0], $today->copy()->subDays($days - 1), $today->copy()];
    }

    /**
     * Doanh thu + số đơn hoàn thành của kỳ, theo NGÀY giờ Việt Nam (kỳ dài: theo THÁNG); ngày / tháng không có đơn vẫn có mặt,
     * giá trị 0. Một câu SQL. Kỳ trước (để so sánh) lấy từ stats() nên cùng một công thức.
     *
     * @param  array{from: Carbon, prev: Carbon, to: Carbon}  $r
     * @return array{days: list<array{date: string, label: string, revenue: int, orders: int}>, total: int, orders: int, unit: string}
     */
    private function trend(Carbon $from, Carbon $to, array $r, string $tz, bool $byMonth = false): array
    {
        $offset = $to->format('P');                                         // vd +07:00 (Việt Nam không đổi giờ theo mùa)
        $bucket = $byMonth ? "DATE_FORMAT(CONVERT_TZ(completed_at, '+00:00', ?), '%Y-%m')" : "DATE(CONVERT_TZ(completed_at, '+00:00', ?))";
        $rows = Order::status(OrderStatus::Completed)
            ->where('completed_at', '>=', $r['from'])->where('completed_at', '<', $r['to'])
            ->selectRaw("{$bucket} as d, SUM(".self::NET_GOODS.') as revenue, COUNT(*) as n', [$offset])
            ->groupBy('d')->toBase()->get()->keyBy('d');

        $days = [];
        if ($byMonth) {
            for ($m = $from->copy()->startOfMonth(); $m->lte($to); $m->addMonth()) {
                $row = $rows->get($m->format('Y-m'));
                $days[] = ['date' => $m->format('Y-m'), 'label' => $m->format('m/Y'), 'revenue' => (int) ($row->revenue ?? 0), 'orders' => (int) ($row->n ?? 0)];
            }
        } else {
            for ($day = $from->copy(); $day->lte($to); $day->addDay()) {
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
     * @param  array{from: Carbon, prev: Carbon, to: Carbon}  $r
     * @return array{placed: int, completed: int, processing: int, returned: int, cancelled: int}
     */
    private function rates(array $r): array
    {
        $row = Order::where('placed_at', '>=', $r['from'])->where('placed_at', '<', $r['to'])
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
     * @param  array{from: Carbon, prev: Carbon, to: Carbon}  $r
     * @return list<array{name: string, revenue: int, qty: int, color: string}>
     */
    private function byCategory(array $r): array
    {
        $palette = Category::orderBy('id')->limit(count(self::PALETTE))->pluck('id')->flip()->all();

        return $this->completedLines($r)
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
     * @param  array{from: Carbon, prev: Carbon, to: Carbon}  $r
     * @return list<array{label: string, value: int, orders: int, color: string}>
     */
    private function byPayment(array $r): array
    {
        $rows = Order::status(OrderStatus::Completed)->where('completed_at', '>=', $r['from'])->where('completed_at', '<', $r['to'])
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
     * @param  array{from: Carbon, prev: Carbon, to: Carbon}  $r
     * @return list<array{name: string, revenue: int, profit: int, qty: int}>
     */
    private function topPlants(array $r): array
    {
        return $this->completedLines($r)
            ->groupBy('order_items.plant_id', 'order_items.plant_name')
            ->selectRaw('order_items.plant_name AS name, SUM('.self::LINE_NET.') AS revenue, '
                .'SUM('.self::LINE_NET.' - CAST(order_items.unit_cost * order_items.quantity AS SIGNED)) AS profit, SUM(order_items.quantity) AS qty')
            ->orderByDesc('revenue')->limit(5)->toBase()->get()
            ->map(fn ($x) => ['name' => (string) $x->name, 'revenue' => (int) $x->revenue, 'profit' => (int) $x->profit, 'qty' => (int) $x->qty])->values()->all();
    }

    /**
     * Top 5 khách theo doanh thu hàng hóa trong kỳ.
     *
     * @param  array{from: Carbon, prev: Carbon, to: Carbon}  $r
     * @return list<array{id: int, name: string, email: string, revenue: int, orders: int}>
     */
    private function topCustomers(array $r): array
    {
        return Order::status(OrderStatus::Completed)->where('completed_at', '>=', $r['from'])->where('completed_at', '<', $r['to'])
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
     * @param  array{from: Carbon, prev: Carbon, to: Carbon}  $r
     * @return Builder<OrderItem>
     */
    private function completedLines(array $r)
    {
        return OrderItem::join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.status', OrderStatus::Completed->value)
            ->where('orders.completed_at', '>=', $r['from'])->where('orders.completed_at', '<', $r['to']);
    }
}
