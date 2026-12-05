<?php

namespace App\Services;

use App\Enums\CommentStatus;
use App\Enums\DefectReportStatus;
use App\Enums\FlashSaleStatus;
use App\Enums\GoodsReceiptStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentState;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Enums\PlantUnitStatus;
use App\Enums\PurchaseRequestStatus;
use App\Enums\ReceiptAdjustmentStatus;
use App\Enums\ReviewStatus;
use App\Enums\StaffPermission;
use App\Enums\StockCountStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\StaffNoticeRecipient;
use App\Models\User;
use App\Services\WorkQueue\WorkItem;
use App\Support\Format;
use BackedEnum;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Trang "Việc cần làm" (01/12): mỗi người thấy những việc đang chờ trong các nhóm quyền của mình, kèm số lượng,
 * cách xử lý và link mở đúng danh sách. Quản trị viên có thêm khu "Chờ quản trị viên duyệt" (tiền, duyệt chứng từ);
 * số trên menu của quản trị viên chỉ đếm khu đó, của nhân viên đếm mọi việc cần làm (bỏ việc chỉ để theo dõi; việc làm một lần
 * cho cả lô như "in tem" hay "lập yêu cầu nhập" tính là 1 dù có nhiều chậu / nhiều cây).
 *
 * Chỉ đọc. Số câu SQL cố định: 1 câu đếm mọi việc (mỗi việc một truy vấn con), cộng tối đa 5 câu lấy vài dòng đầu
 * cho các việc về đơn / tiền. Số đếm được nhớ trong request hiện tại: menu và trang dùng chung, không đếm 2 lần.
 */
class WorkQueueService
{
    /** Số dòng xem trước mỗi việc. */
    public const PREVIEW = 5;

    /** Thứ tự + tên + icon các khu; 'admin' = chỉ quản trị viên, còn lại là nhóm quyền (StaffPermission). */
    public const SECTIONS = [
        'admin' => ['Chờ quản trị viên duyệt', 'fa-stamp'],
        'mine' => ['Việc quản trị viên giao cho bạn', 'fa-bell'],        // chỉ nhân viên (01/12)
        'orders' => ['Đơn hàng: bán hàng', 'fa-receipt'],
        'fulfillment' => ['Đơn hàng: kho', 'fa-box'],
        'inventory' => ['Kho', 'fa-warehouse'],
        'purchasing' => ['Nhập hàng', 'fa-truck-ramp-box'],
        'reviews' => ['Đánh giá & hỏi đáp', 'fa-comments'],
        'flash_sales' => ['Flash sale', 'fa-bolt'],
    ];

    /** @var array<string, array<string, mixed>>|null */
    private ?array $definitions = null;

    /**
     * Việc của người xem, theo thứ tự khu. $rows = false: chỉ số đếm (khung "Chờ bạn duyệt" trên trang Thống kê).
     *
     * @param  list<string>|null  $sections  chỉ lấy các khu này
     * @return list<WorkItem>
     */
    public function items(User $user, ?array $sections = null, bool $rows = true): array
    {
        $counts = $this->counts($user, full: true);
        $items = [];
        foreach ($this->visible($user) as $key => $d) {
            if ($sections !== null && ! in_array($d['section'], $sections, true)) {
                continue;
            }
            $count = $counts[$key] ?? 0;
            $items[] = new WorkItem($key, $d['section'], $d['icon'], $d['title'], $d['hint'], $d['url'], $count,
                $d['actionable'] ?? true, $counts["{$key}__urgent"] ?? 0,
                $rows && $count > 0 && isset($d['rows']) ? ($d['rows'])($user) : []);
        }

        return $items;
    }

    /** Số trên menu: quản trị viên = việc chờ duyệt; nhân viên = mọi việc cần làm trong nhóm quyền của mình. */
    public function badge(User $user): int
    {
        $counts = $this->counts($user, full: false);
        $total = 0;
        foreach ($this->visible($user) as $key => $d) {
            if (($d['actionable'] ?? true) && (! $user->isAdmin() || $d['section'] === 'admin')) {
                $count = $counts[$key] ?? 0;
                $total += ($d['once'] ?? false) ? min(1, $count) : $count;      // vd 468 chậu chưa in tem = 1 việc "in tem"
            }
        }

        return $total;
    }

    /** Số thông báo chưa xem của người xem (chuông trên đầu trang quản trị); nằm chung câu đếm của trang Việc cần làm. */
    public function unreadNotices(User $user): int
    {
        return $this->counts($user, full: false)['__unread'] ?? 0;
    }

    /** Nhân viên chưa được cấp nhóm quyền nào (trang "chưa được cấp quyền"). */
    public function hasNoGroups(User $user): bool
    {
        return ! $user->isAdmin() && ! collect(StaffPermission::cases())->contains(fn (StaffPermission $p) => $user->hasPermission($p));
    }

    /**
     * Đếm các việc của $user trong 1 câu SQL duy nhất (nhớ theo request).
     *  - $full = true (trang Việc cần làm / Thống kê): đếm chính xác mọi mục hiển thị + mục gấp (urgent).
     *  - $full = false (menu các trang khác + poll 30 giây): bỏ qua mục chỉ theo dõi (actionable = false), bỏ urgent,
     *    và chuyển mục once = true sang EXISTS(...) để MySQL dừng ngay ở dòng đầu tiên thay vì quét hết chậu chưa in tem.
     *
     * @return array<string, int> key => số đếm (+ key__urgent)
     */
    private function counts(User $user, bool $full = true): array
    {
        $memo = request()->attributes;                                       // menu + trang dùng chung 1 lần đếm trong mỗi request
        $memoKey = "work_queue.counts.{$user->id}";
        /** @var array{full?: array<string, int>, slim?: array<string, int>} $cached */
        $cached = (array) $memo->get($memoKey, []);
        if (isset($cached['full'])) {                                        // đã đếm đủ cho trang rồi thì menu / chuông dùng lại luôn
            return $cached['full'];
        }
        if (! $full && isset($cached['slim'])) {
            return $cached['slim'];
        }
        $parts = [];
        $bindings = [];
        foreach ($this->visible($user) as $key => $d) {
            if (! $full && (! ($d['actionable'] ?? true) || ($user->isAdmin() && $d['section'] !== 'admin'))) {
                continue;
            }
            $sql = $d['sql'];
            if (! $full && ($d['once'] ?? false)) {
                $sql = 'SELECT EXISTS ('.preg_replace('/^SELECT COUNT\(\*\)\s+/i', 'SELECT 1 ', $sql).')';
            }
            $parts[] = "({$sql}) AS `{$key}`";
            if ($d['perUser'] ?? false) {
                $bindings[] = $user->id;                                     // truy vấn con có 1 dấu ? = người xem
            }
            if ($full && isset($d['urgent'])) {
                [$uSql, $values] = $d['urgent'];
                $parts[] = "({$uSql}) AS `{$key}__urgent`";
                array_push($bindings, ...$values);
            }
        }
        $parts[] = '(SELECT COUNT(*) FROM staff_notice_recipients WHERE user_id = ? AND read_at IS NULL) AS `__unread`';   // chuông thông báo
        $bindings[] = $user->id;
        $row = (array) DB::selectOne('SELECT '.implode(', ', $parts), $bindings);
        $counts = array_map('intval', $row);
        $cached[$full ? 'full' : 'slim'] = $counts;
        $memo->set($memoKey, $cached);

        return $counts;
    }

    /**
     * Định nghĩa các việc người xem được thấy.
     *
     * @return array<string, array{section: string, icon: string, title: string, hint: string, url: string, sql: string,
     *     actionable?: bool, notForAdmin?: bool, once?: bool, perUser?: bool, urgent?: array{0: string, 1: list<mixed>}, rows?: Closure(User): list<array{code: string, title: string, meta: string, url: string, urgent: bool}>}>
     */
    private function visible(User $user): array
    {
        return array_filter($this->definitions(), fn (array $d) => match ($d['section']) {
            'admin' => $user->isAdmin(),
            'mine' => ! $user->isAdmin(),
            default => $user->hasPermission($d['section']) && ! ($user->isAdmin() && ($d['notForAdmin'] ?? false)),
        });
    }

    /**
     * @return array<string, array{section: string, icon: string, title: string, hint: string, url: string, sql: string,
     *     actionable?: bool, notForAdmin?: bool, once?: bool, perUser?: bool, urgent?: array{0: string, 1: list<mixed>}, rows?: Closure(User): list<array{code: string, title: string, meta: string, url: string, urgent: bool}>}>
     */
    private function definitions(): array
    {
        if ($this->definitions !== null) {
            return $this->definitions;
        }
        $soon = now()->addMinutes((int) config('shop.payment.bank_transfer_remind_before_minutes'));
        // Câu đếm theo trạng thái: giá trị lấy từ enum (không gõ tay chuỗi trạng thái); $where thêm điều kiện
        $countIn = fn (string $table, array $statuses, string $where = '') => "SELECT COUNT(*) FROM {$table} WHERE status IN ("
            .implode(',', array_map(fn (BackedEnum $s) => "'{$s->value}'", $statuses)).')'.($where !== '' ? " AND {$where}" : '');
        $order = fn (OrderStatus $status, string $where = '') => $countIn('orders', [$status], $where);
        $transfers = $order(OrderStatus::PendingPayment, "payment_method = '".PaymentMethod::BankTransfer->value."'");
        // Yêu cầu nhập "đang mở": dùng đúng danh sách của PurchaseService (lập từ cây dưới ngưỡng), không chép tay để khỏi lệch
        $openRequest = implode(',', array_map(fn (PurchaseRequestStatus $s) => "'{$s->value}'", PurchaseService::OPEN_REQUEST_STATUSES));
        $lowStock = 'SELECT COUNT(*) FROM plants WHERE is_active = 1 AND deleted_at IS NULL AND stock <= reorder_point';

        return $this->definitions = [
            // ===== Quản trị viên: tiền + duyệt chứng từ do nhân viên lập (shop có 1 quản trị viên: nhân viên lập, quản trị viên duyệt)
            'transfers' => ['section' => 'admin', 'icon' => 'fa-building-columns', 'title' => 'Chuyển khoản chờ xác nhận',
                'hint' => 'Đối chiếu sao kê ngân hàng (đúng số tiền, nội dung là mã đơn) rồi bấm "Xác nhận chuyển khoản". Quá hạn giữ hàng thì đơn tự hủy.',
                'url' => route('admin.orders.index', ['status' => OrderStatus::PendingPayment->value, 'payment_method' => PaymentMethod::BankTransfer->value]),
                'sql' => $transfers,
                'urgent' => ["{$transfers} AND payment_expires_at <= ?", [$soon]],
                'rows' => fn () => $this->orderRows(fn ($q) => $q->where('orders.status', OrderStatus::PendingPayment->value)
                    ->where('orders.payment_method', PaymentMethod::BankTransfer->value), 'orders.payment_expires_at',
                    fn (Order $o) => [Format::money($o->total).' · tự hủy lúc '.Format::datetime($o->payment_expires_at), $o->payment_expires_at !== null && $o->payment_expires_at->lte($soon)])],
            'refunds' => ['section' => 'admin', 'icon' => 'fa-rotate-left', 'title' => 'Hoàn tiền chờ chuyển cho khách',
                'hint' => 'Chuyển tiền cho khách rồi bấm "Đã hoàn" trên trang đơn. Số đang ghi là đề xuất: trừ phí thì sửa số tiền trước khi bấm.',
                'url' => route('admin.orders.index', ['payment_status' => PaymentStatus::RefundPending->value]),
                'sql' => $countIn('payments', [PaymentState::Pending], "type = '".PaymentType::Refund->value."'"),
                'rows' => fn () => $this->refundRows()],
            'pr_approve' => ['section' => 'admin', 'icon' => 'fa-clipboard-list', 'title' => 'Yêu cầu nhập chờ duyệt',
                'hint' => 'Xem số lượng, giá dự kiến rồi duyệt (có thể sửa số lượng duyệt) hoặc từ chối kèm lý do.',
                'url' => route('admin.purchase-requests.index', ['status' => PurchaseRequestStatus::Submitted->value]),
                'sql' => $countIn('purchase_requests', [PurchaseRequestStatus::Submitted])],
            'adhoc_receipts' => ['section' => 'admin', 'icon' => 'fa-truck-ramp-box', 'title' => 'Phiếu nhập lẻ chờ bạn nhập kho',
                'hint' => 'Phiếu nhập không theo yêu cầu nhập nên chưa ai duyệt: kiểm số lượng, giá nhập rồi bấm "Nhập kho".',
                'url' => route('admin.goods-receipts.index', ['status' => GoodsReceiptStatus::Draft->value, 'loai' => 'le']),
                'sql' => $countIn('goods_receipts', [GoodsReceiptStatus::Draft], 'purchase_request_id IS NULL')],
            'counts_complete' => ['section' => 'admin', 'icon' => 'fa-clipboard-check', 'title' => 'Phiếu kiểm kê chờ chốt',
                'hint' => 'NV kho quét xong thì mở phiếu, xem chênh lệch rồi bấm "Chốt phiếu".',
                'url' => route('admin.stock-counts.index', ['status' => StockCountStatus::Draft->value]),
                'sql' => $countIn('stock_counts', [StockCountStatus::Draft])],
            'defects_approve' => ['section' => 'admin', 'icon' => 'fa-triangle-exclamation', 'title' => 'Phiếu báo lỗi chờ duyệt',
                'hint' => 'Xem ảnh, ghi chú rồi duyệt (xuất hủy chậu) hoặc từ chối (chậu về kệ).',
                'url' => route('admin.defect-reports.index', ['status' => DefectReportStatus::Submitted->value]),
                'sql' => $countIn('defect_reports', [DefectReportStatus::Submitted])],
            'adjustments_approve' => ['section' => 'admin', 'icon' => 'fa-right-left', 'title' => 'Điều chỉnh nhập / trả NCC chờ duyệt',
                'hint' => 'Duyệt thì kho, giá vốn và phiếu nhập mới đổi; từ chối thì chậu được thả ra.',
                'url' => route('admin.receipt-adjustments.index', ['status' => ReceiptAdjustmentStatus::Submitted->value]),
                'sql' => $countIn('receipt_adjustments', [ReceiptAdjustmentStatus::Submitted])],
            'assigned_open' => ['section' => 'admin', 'icon' => 'fa-list-check', 'title' => 'Việc đã giao, nhân viên chưa xong', 'actionable' => false,
                'hint' => 'Theo dõi: mở để xem ai đã xem, ai đã xong; giao việc mới ở trang Giao việc.',
                'url' => route('admin.assignments.index', ['loc' => 'chua-xong']),
                'sql' => "SELECT COUNT(*) FROM staff_notice_recipients r JOIN staff_notices n ON n.id = r.staff_notice_id JOIN users u ON u.id = r.user_id WHERE n.kind = 'assignment' AND r.done_at IS NULL AND u.is_active = 1"],

            // ===== Nhân viên: việc quản trị viên giao (01/12)
            'my_assignments' => ['section' => 'mine', 'icon' => 'fa-bell', 'title' => 'Việc quản trị viên giao chưa xong', 'perUser' => true,
                'hint' => 'Làm xong thì bấm "Đã xong" trong trang Thông báo để quản trị viên biết.',
                'url' => route('admin.notices.index', ['loc' => 'chua-xong']),
                'sql' => "SELECT COUNT(*) FROM staff_notice_recipients r JOIN staff_notices n ON n.id = r.staff_notice_id WHERE r.user_id = ? AND n.kind = 'assignment' AND r.done_at IS NULL",
                'rows' => fn (User $u) => $this->assignmentRows($u)],
            'flash_approve' => ['section' => 'admin', 'icon' => 'fa-bolt', 'title' => 'Flash sale chờ duyệt',
                'hint' => 'Kiểm giá sale, số suất và thời gian rồi duyệt hoặc từ chối.',
                'url' => route('admin.flash-sales.index', ['status' => FlashSaleStatus::Submitted->value]),
                'sql' => $countIn('flash_sales', [FlashSaleStatus::Submitted])],
            'unprofitable_plants' => ['section' => 'admin', 'icon' => 'fa-scale-unbalanced', 'title' => 'Cây đang bán có giá bán ≤ giá vốn', 'once' => true,
                'hint' => 'Giá vốn bình quân sau nhập kho đã chạm hoặc vượt giá bán niêm yết: mở danh sách để điều chỉnh giá bán, tránh bán lỗ.',
                'url' => route('admin.plants.index', ['bien-ln' => 'lo']),
                'sql' => 'SELECT COUNT(*) FROM plants WHERE is_active = 1 AND deleted_at IS NULL AND cost_price > 0 AND price <= cost_price'],

            // ===== NV bán hàng: đơn hàng
            'confirm' => ['section' => 'orders', 'icon' => 'fa-check', 'title' => 'Đơn chờ xác nhận',
                'hint' => 'Kiểm tra đơn (gọi / nhắn khách nếu cần) rồi bấm "Xác nhận" để kho đóng gói.',
                'url' => route('admin.orders.index', ['status' => OrderStatus::Pending->value]),
                'sql' => $order(OrderStatus::Pending),
                'rows' => fn () => $this->orderRows(fn ($q) => $q->where('orders.status', OrderStatus::Pending->value), 'orders.created_at',
                    fn (Order $o) => [Format::money($o->total).' · đặt lúc '.Format::datetime($o->created_at), false])],
            'customer_returns' => ['section' => 'orders', 'icon' => 'fa-person-walking-arrow-loop-left', 'title' => 'Khách yêu cầu trả hàng',
                'hint' => 'Liên hệ khách hẹn gửi hàng về; khách đổi ý thì bấm "Hủy yêu cầu trả hàng". Kho nhận hàng, quản trị viên hoàn tiền.',
                'url' => route('admin.orders.index', ['status' => OrderStatus::Returning->value]),
                'sql' => $order(OrderStatus::Returning, 'completed_at IS NOT NULL')],

            // ===== NV kho: đóng gói, giao, hàng hoàn
            'pack' => ['section' => 'fulfillment', 'icon' => 'fa-box-open', 'title' => 'Đơn chờ đóng gói & giao',
                'hint' => 'Quét tem từng chậu khi đóng gói, nhập đơn vị vận chuyển + mã vận đơn rồi bấm "Giao hàng".',
                'url' => route('admin.orders.index', ['status' => OrderStatus::Confirmed->value]),
                'sql' => $order(OrderStatus::Confirmed),
                'rows' => fn () => $this->orderRows(fn ($q) => $q->where('orders.status', OrderStatus::Confirmed->value), 'orders.created_at',
                    fn (Order $o) => [Format::money($o->total).' · đặt lúc '.Format::datetime($o->created_at), false])],
            'returns_receive' => ['section' => 'fulfillment', 'icon' => 'fa-dolly', 'title' => 'Hàng hoàn chờ nhận về kho',
                'hint' => 'Hàng về tới kho: quét tem các chậu hỏng (chậu tốt không cần quét) rồi bấm "Xác nhận đã nhận hàng hoàn".',
                'url' => route('admin.orders.index', ['status' => OrderStatus::Returning->value]),
                'sql' => $order(OrderStatus::Returning),
                'rows' => fn () => $this->orderRows(fn ($q) => $q->where('orders.status', OrderStatus::Returning->value), 'orders.updated_at',
                    fn (Order $o) => [Format::money($o->total).($o->completed_at ? ' · khách trả sau khi nhận' : ' · giao không thành công'), false])],
            'delivering' => ['section' => 'fulfillment', 'icon' => 'fa-truck-fast', 'title' => 'Đơn đang giao', 'actionable' => false,
                'hint' => 'Theo dõi: bên vận chuyển báo đã giao thì bấm "Giao thành công"; giao không được thì báo NV bán hàng.',
                'url' => route('admin.orders.index', ['status' => OrderStatus::Shipping->value]),
                'sql' => $order(OrderStatus::Shipping)],

            // ===== NV kho: tồn kho, kiểm kê, tem
            'counts_scan' => ['section' => 'inventory', 'icon' => 'fa-clipboard-check', 'title' => 'Phiếu kiểm kê đang quét', 'notForAdmin' => true,
                'hint' => 'Quét hết chậu trên kệ, ghi chú chênh lệch rồi báo quản trị viên chốt phiếu.',
                'url' => route('admin.stock-counts.index', ['status' => StockCountStatus::Draft->value]),
                'sql' => $countIn('stock_counts', [StockCountStatus::Draft])],
            'unprinted' => ['section' => 'inventory', 'icon' => 'fa-qrcode', 'title' => 'Chậu trong kho chưa in tem', 'once' => true,
                'hint' => 'In tem, dán lên chậu rồi bấm "Đã in xong" trên trang in tem.',
                'url' => route('admin.units.labels', ['unprinted' => 1]),
                'sql' => $countIn('plant_units', [PlantUnitStatus::InStock], 'label_printed_at IS NULL')],
            'low_stock' => ['section' => 'inventory', 'icon' => 'fa-arrow-trend-down', 'title' => 'Cây dưới ngưỡng tồn', 'actionable' => false,
                'hint' => 'Theo dõi: tồn bán được đã chạm ngưỡng đặt hàng lại. Bộ phận nhập hàng lập yêu cầu nhập.',
                'url' => route('admin.inventory.index', ['tinh-trang' => 'duoi-nguong']),
                'sql' => $lowStock],

            // ===== Nhập hàng
            'low_no_request' => ['section' => 'purchasing', 'icon' => 'fa-cart-plus', 'title' => 'Cây dưới ngưỡng chưa có yêu cầu nhập', 'notForAdmin' => true, 'once' => true,
                'hint' => 'Lập yêu cầu nhập (nút "Lập từ hàng sắp hết" trên trang Yêu cầu nhập) rồi gửi duyệt.',
                'url' => route('admin.purchase-requests.index'),
                'sql' => $lowStock.' AND NOT EXISTS (SELECT 1 FROM purchase_request_items i JOIN purchase_requests r ON r.id = i.purchase_request_id'
                    ." WHERE i.plant_id = plants.id AND r.status IN ({$openRequest}) AND i.quantity_received < COALESCE(i.quantity_approved, i.quantity_requested))"
                    .' AND NOT EXISTS (SELECT 1 FROM goods_receipt_items gi JOIN goods_receipts g ON g.id = gi.goods_receipt_id'
                    ." WHERE gi.plant_id = plants.id AND g.purchase_request_id IS NULL AND g.status = '".GoodsReceiptStatus::Draft->value."' AND gi.quantity_received > 0)"],
            'pr_drafts' => ['section' => 'purchasing', 'icon' => 'fa-file-pen', 'title' => 'Yêu cầu nhập nháp chưa gửi duyệt', 'notForAdmin' => true,
                'hint' => 'Kiểm lại số lượng, giá dự kiến rồi bấm "Gửi duyệt".',
                'url' => route('admin.purchase-requests.index', ['status' => PurchaseRequestStatus::Draft->value]),
                'sql' => $countIn('purchase_requests', [PurchaseRequestStatus::Draft])],
            'pr_order' => ['section' => 'purchasing', 'icon' => 'fa-paper-plane', 'title' => 'Yêu cầu đã duyệt, chưa đặt NCC',
                'hint' => 'Gửi đơn cho nhà cung cấp rồi bấm "Đã đặt hàng với NCC".',
                'url' => route('admin.purchase-requests.index', ['status' => PurchaseRequestStatus::Approved->value]),
                'sql' => $countIn('purchase_requests', [PurchaseRequestStatus::Approved])],
            'receipts_draft' => ['section' => 'purchasing', 'icon' => 'fa-truck-ramp-box', 'title' => 'Phiếu nhập nháp chưa nhập kho',
                'hint' => 'Kiểm đếm hàng thực nhận, giá nhập rồi bấm "Nhập kho" (chậu được phát mã, in tem).',
                'url' => route('admin.goods-receipts.index', ['status' => GoodsReceiptStatus::Draft->value, 'loai' => 'yeu-cau']),
                'sql' => $countIn('goods_receipts', [GoodsReceiptStatus::Draft], 'purchase_request_id IS NOT NULL')],
            'pr_receive' => ['section' => 'purchasing', 'icon' => 'fa-hourglass-half', 'title' => 'Đã đặt NCC, chờ hàng về', 'actionable' => false,
                'hint' => 'Theo dõi: hàng về thì lập phiếu nhập từ yêu cầu (nhận thiếu thì nhận tiếp lần sau).',
                'url' => route('admin.purchase-requests.index', ['status' => 'cho-hang']),
                'sql' => $countIn('purchase_requests', [PurchaseRequestStatus::Ordered, PurchaseRequestStatus::PartiallyReceived])],

            // ===== Đánh giá & hỏi đáp
            'questions' => ['section' => 'reviews', 'icon' => 'fa-circle-question', 'title' => 'Câu hỏi chưa trả lời',
                'hint' => 'Trả lời câu hỏi của khách dưới cây / bài viết (câu trả lời của shop được ghim).',
                'url' => route('admin.comments.index'),
                'sql' => "SELECT COUNT(*) FROM comments c WHERE c.parent_id IS NULL AND c.status = '".CommentStatus::Published->value."' AND c.deleted_at IS NULL"
                    .' AND NOT EXISTS (SELECT 1 FROM comments r WHERE r.parent_id = c.id AND r.is_pinned = 1 AND r.deleted_at IS NULL)'],
            'reviews_pending' => ['section' => 'reviews', 'icon' => 'fa-star-half-stroke', 'title' => 'Đánh giá chờ duyệt lại',
                'hint' => 'Đánh giá đã bị từ chối rồi khách sửa lại: xem và duyệt hoặc từ chối.',
                'url' => route('admin.reviews.index', ['status' => ReviewStatus::Pending->value]),
                'sql' => $countIn('plant_reviews', [ReviewStatus::Pending], 'deleted_at IS NULL')],
            'reviews_low' => ['section' => 'reviews', 'icon' => 'fa-face-frown', 'title' => 'Đánh giá 1–2 sao chưa phản hồi',
                'hint' => 'Phản hồi khách (xin lỗi, hướng dẫn chăm cây, đề nghị đổi trả) để người xem sau thấy shop có xử lý.',
                'url' => route('admin.reviews.index', ['status' => ReviewStatus::Approved->value, 'loc' => 'sao-thap']),
                'sql' => $countIn('plant_reviews', [ReviewStatus::Approved], 'rating <= 2 AND shop_reply IS NULL AND deleted_at IS NULL')],

            // ===== Flash sale
            'flash_fix' => ['section' => 'flash_sales', 'icon' => 'fa-bolt', 'title' => 'Flash sale nháp / bị từ chối', 'notForAdmin' => true,
                'hint' => 'Sửa theo lý do từ chối (nếu có) rồi bấm "Gửi duyệt".',
                'url' => route('admin.flash-sales.index', ['status' => 'can-sua']),
                'sql' => $countIn('flash_sales', [FlashSaleStatus::Draft, FlashSaleStatus::Rejected])],
        ];
    }

    /**
     * Vài đơn đầu của một việc (kèm tên khách, không nạp quan hệ).
     *
     * @param  Closure(Builder<Order>): mixed  $scope
     * @param  Closure(Order): array{0: string, 1: bool}  $meta  [mô tả, gấp]
     * @return list<array{code: string, title: string, meta: string, url: string, urgent: bool}>
     */
    private function orderRows(Closure $scope, string $orderBy, Closure $meta): array
    {
        return Order::query()->join('users', 'users.id', '=', 'orders.user_id')
            ->select(['orders.id', 'orders.code', 'orders.total', 'orders.created_at', 'orders.completed_at', 'orders.payment_expires_at', 'users.name as customer_name'])
            ->where($scope)->orderBy($orderBy)->orderBy('orders.id')->limit(self::PREVIEW)->get()
            ->map(function (Order $o) use ($meta) {
                [$text, $urgent] = $meta($o);

                return ['code' => $o->code, 'title' => (string) $o->getAttribute('customer_name'), 'meta' => $text,
                    'url' => route('admin.orders.show', $o), 'urgent' => $urgent];
            })->values()->all();
    }

    /** @return list<array{code: string, title: string, meta: string, url: string, urgent: bool}> */
    private function assignmentRows(User $user): array
    {
        return StaffNoticeRecipient::query()->join('staff_notices', 'staff_notices.id', '=', 'staff_notice_recipients.staff_notice_id')
            ->where('staff_notice_recipients.user_id', $user->id)->where('staff_notices.kind', 'assignment')->whereNull('staff_notice_recipients.done_at')
            ->orderByRaw('staff_notices.due_at IS NULL')->orderBy('staff_notices.due_at')->orderBy('staff_notice_recipients.id')->limit(self::PREVIEW)
            ->get(['staff_notice_recipients.id', 'staff_notices.title', 'staff_notices.due_at'])
            ->map(function (StaffNoticeRecipient $r) {
                $due = $r->getAttribute('due_at') !== null ? Carbon::parse((string) $r->getAttribute('due_at'), 'UTC') : null;

                return ['code' => 'Việc', 'title' => (string) $r->getAttribute('title'), 'meta' => $due !== null ? 'hạn '.Format::datetime($due) : 'không có hạn',
                    'url' => route('admin.notices.index', ['loc' => 'chua-xong']), 'urgent' => $due !== null && $due->isPast()];
            })->values()->all();
    }

    /** @return list<array{code: string, title: string, meta: string, url: string, urgent: bool}> */
    private function refundRows(): array
    {
        return Payment::query()->join('orders', 'orders.id', '=', 'payments.order_id')->join('users', 'users.id', '=', 'orders.user_id')
            ->where('payments.type', PaymentType::Refund->value)->where('payments.status', PaymentState::Pending->value)
            ->select(['payments.id', 'payments.amount', 'payments.created_at', 'payments.order_id', 'orders.code as order_code', 'users.name as customer_name'])
            ->orderBy('payments.created_at')->orderBy('payments.id')->limit(self::PREVIEW)->get()
            ->map(fn (Payment $p) => ['code' => (string) $p->getAttribute('order_code'), 'title' => (string) $p->getAttribute('customer_name'),
                'meta' => 'đề xuất hoàn '.Format::money($p->amount).' · từ '.Format::datetime($p->created_at),
                'url' => route('admin.orders.show', $p->order_id), 'urgent' => false])->values()->all();
    }
}
