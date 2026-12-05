<?php

namespace App\Http\Controllers\Admin;

use App\Enums\StaffPermission;
use App\Http\Controllers\Controller;
use App\Services\Reports\DashboardReport;
use App\Services\WorkQueueService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Trang Thống kê: chọn KỲ (7 ngày, 1 tháng, cả năm, tự chọn ngày) rồi lấy số liệu từ DashboardReport, so với kỳ dài bằng nhau
 * liền trước. Controller chỉ đọc tham số kỳ và trả view; mọi truy vấn số liệu nằm ở App\Services\Reports\DashboardReport.
 */
class DashboardController extends Controller
{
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

    /** Màu biểu đồ tròn (định nghĩa ở DashboardReport; giữ tên cũ cho view / partial donut). */
    public const PALETTE = DashboardReport::PALETTE;

    public const OTHER_COLOR = DashboardReport::OTHER_COLOR;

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
        $report = new DashboardReport($from->copy()->utc(), $prevFrom->copy()->utc(), $to->copy()->addDay()->utc());
        $stats = $report->stats();
        $margins = $report->margins($stats);
        $trend = $report->trend($from, $to, $days > self::DAILY_MAX_DAYS);
        $trend['previous'] = $stats['prev']['revenue'];                     // kỳ trước: cùng công thức với thẻ doanh thu
        $trend['previousOrders'] = $stats['prev']['orders'];

        return view('admin.dashboard', [
            // Quản trị viên: việc chờ duyệt ngay đầu trang (dùng lại số đếm của menu, không thêm câu SQL)
            'approvals' => $user->isAdmin() ? array_values(array_filter($queue->items($user, ['admin'], rows: false), fn ($i) => $i->count > 0)) : [],
            'period' => $key, 'periodLabel' => $label, 'days' => $days,
            'from' => $from, 'to' => $to, 'prevLabel' => $prevFrom->format('d/m/Y').' – '.$from->copy()->subDay()->format('d/m/Y'),
            'stats' => $stats,
            'margins' => $margins,
            'trend' => $trend,
            'rates' => $report->rates(),
            'byCategory' => $report->byCategory(),
            'byPayment' => $report->byPayment(),
            'topPlants' => $report->topPlants(),
            'topCustomers' => $report->topCustomers(),
        ]);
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
}
