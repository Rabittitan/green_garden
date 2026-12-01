<?php

namespace Tests\Feature\Regression;

use App\Enums\OrderStatus;
use App\Enums\PurchaseRequestStatus;
use App\Exceptions\BusinessException;
use App\Models\Supplier;
use App\Services\DocumentCodeService;
use App\Services\PurchaseService;
use App\Services\WorkQueueService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsOrders;
use Tests\TestCase;

/**
 * Rà soát clean code theo luồng (01/12): những quy tắc trước đây được chép tay ở nhiều nơi nay có MỘT nguồn,
 * để sửa một chỗ không làm các chỗ khác lệch theo. Cùng câu báo lỗi lỗi thời khi hủy phiếu nhập đã nhập kho.
 */
class CleanCodeReview0112Test extends TestCase
{
    use BuildsOrders, RefreshDatabase;

    /** Việc "Cây dưới ngưỡng chưa có yêu cầu nhập" coi yêu cầu nào là "đang mở" giống hệt nút "Lập từ cây dưới ngưỡng". */
    public function test_low_stock_task_follows_the_open_request_statuses_of_purchasing(): void
    {
        $kho = $this->kho();
        DB::table('plants')->where('id', 1)->update(['reorder_point' => 100000]);          // cây 1 chắc chắn dưới ngưỡng
        $pr = app(PurchaseService::class)->createRequest($kho, [1 => ['quantity' => 5, 'estimated_unit_cost' => 1000]]);
        $count = function () use ($kho): int {
            request()->attributes->remove("work_queue.counts.{$kho->id}");               // mỗi lần đếm lại (bỏ số đã nhớ trong request)

            return collect(app(WorkQueueService::class)->items($kho, ['purchasing'], false))->firstWhere('key', 'low_no_request')->count;
        };

        DB::table('purchase_requests')->where('id', $pr->id)->update(['status' => PurchaseRequestStatus::Cancelled->value]);
        $withoutRequest = $count();
        foreach (PurchaseRequestStatus::cases() as $status) {
            DB::table('purchase_requests')->where('id', $pr->id)->update(['status' => $status->value]);
            $open = in_array($status, PurchaseService::OPEN_REQUEST_STATUSES, true);
            $this->assertSame($open ? $withoutRequest - 1 : $withoutRequest, $count(), "Yêu cầu nhập \"{$status->value}\"");
        }
    }

    public function test_cancelling_a_completed_receipt_points_to_receipt_adjustment(): void
    {
        $purchases = app(PurchaseService::class);
        $receipt = $purchases->createReceipt($this->kho(), Supplier::firstOrFail(), null, [1 => ['quantity_received' => 1, 'unit_cost' => 1000]]);
        $purchases->completeReceipt($receipt, $this->admin()->id);

        try {
            $purchases->cancelReceipt($receipt);
            $this->fail('Hủy được phiếu nhập đã nhập kho');
        } catch (BusinessException $e) {
            $this->assertStringContainsString('Điều chỉnh nhập / trả NCC', $e->getMessage());      // không còn khuyên "điều chỉnh bằng kiểm kê"
            $this->assertStringNotContainsString('kiểm kê', $e->getMessage());
        }
    }

    public function test_document_codes_count_up_per_type_and_month(): void
    {
        $codes = app(DocumentCodeService::class);
        $month = now(config('shop.display_timezone'))->format('ym');
        $this->assertSame("KK-{$month}-0001", $codes->next('KK', 'stock_counts'));
        app(PurchaseService::class)->createRequest($this->kho(), [1 => ['quantity' => 1, 'estimated_unit_cost' => 1000]]);
        app(PurchaseService::class)->createRequest($this->kho(), [2 => ['quantity' => 1, 'estimated_unit_cost' => 1000]]);
        $this->assertSame("YCN-{$month}-0003", $codes->next('YCN', 'purchase_requests'));
        $this->assertSame("KK-{$month}-0001", $codes->next('KK', 'stock_counts'));          // mỗi loại chứng từ đánh số riêng
    }

    /** Đơn "chưa giao" (chậu còn trên kệ) là một danh sách dùng chung cho hủy đơn, kiểm kê và đối soát #10. */
    public function test_before_shipping_is_the_single_list_of_orders_still_holding_pots(): void
    {
        $this->assertSame([OrderStatus::PendingPayment, OrderStatus::Pending, OrderStatus::Confirmed], OrderStatus::beforeShipping());
        foreach (OrderStatus::cases() as $s) {
            $this->assertSame(in_array($s, OrderStatus::beforeShipping(), true), $s->isBeforeShipping(), $s->value);
        }
        $this->place();                                                                      // đơn chờ xác nhận giữ 1 chậu trên kệ
        $this->artisan('shop:reconcile')->assertExitCode(0);
    }
}
