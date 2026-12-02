<?php

namespace Tests\Feature\Http;

use App\Enums\PurchaseRequestStatus;
use App\Models\GoodsReceipt;
use App\Models\Supplier;
use App\Services\PurchaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsOrders;
use Tests\TestCase;

/**
 * 02/12 (chủ shop: "nhập mã phiếu nhập tự động cập nhật thông tin", "bỏ mục giá", "bỏ nhập lẻ"):
 * trang Lập phiếu nhập nhận mã yêu cầu nhập (gõ / quét / chọn), tự điền NCC + các cây còn phải nhận, không có ô giá.
 */
class ReceiptByCodeTest extends TestCase
{
    use BuildsOrders, RefreshDatabase;

    public function test_picker_lists_only_requests_waiting_for_goods(): void
    {
        $ordered = $this->orderedRequest([1 => [5, 120000]]);
        $approved = app(PurchaseService::class)->createRequest($this->kho(), [3 => ['quantity' => 2, 'estimated_unit_cost' => 50000]]);

        $this->actingAs($this->kho())->get(route('admin.goods-receipts.create'))->assertOk()
            ->assertSee('data-testid="receivable-requests"', false)
            ->assertSee('<option value="'.$ordered->code.'">', false)                     // gợi ý mã khi gõ
            ->assertDontSee($approved->code)
            ->assertDontSee('name="supplier_id"', false)->assertDontSee('[unit_cost]', false);
    }

    public function test_typing_the_code_fills_supplier_and_remaining_lines_without_price_inputs(): void
    {
        $pr = $this->orderedRequest([1 => [5, 120000], 3 => [2, 50000]], Supplier::where('code', 'NCC-002')->firstOrFail());
        $kho = $this->kho();

        foreach ([mb_strtolower($pr->code), ' '.$pr->code.' ', substr($pr->code, -4)] as $typed) {   // gõ thường / có dấu cách / vài số cuối
            $this->actingAs($kho)->get(route('admin.goods-receipts.create', ['ma' => $typed]))->assertOk()
                ->assertSee('name="purchase_request_id" value="'.$pr->id.'"', false)
                ->assertSee('data-testid="receipt-supplier-fixed"', false)->assertSeeText('Nhà vườn Củ Chi')
                ->assertSee('name="lines[1][quantity_received]"', false)->assertSee('name="lines[3][quantity_received]"', false)
                ->assertDontSee('[unit_cost]', false)->assertSee('data-testid="receipt-price-note"', false);
        }

        $this->post(route('admin.goods-receipts.store'), ['purchase_request_id' => $pr->id,
            'lines' => [1 => ['quantity_received' => 5, 'unit_cost' => 1], 3 => ['quantity_received' => 1, 'quantity_rejected' => 1]]])->assertRedirect();
        $receipt = GoodsReceipt::sole();
        $this->assertSame([120000, 50000], $receipt->items()->orderBy('plant_id')->pluck('unit_cost')->all());   // giá đã duyệt, bỏ qua giá gửi kèm
        $this->assertSame(5 * 120000 + 1 * 50000, $receipt->total_cost);
    }

    public function test_code_that_cannot_receive_or_matches_nothing(): void
    {
        $kho = $this->kho();
        $pr = app(PurchaseService::class)->createRequest($kho, [1 => ['quantity' => 5, 'estimated_unit_cost' => 1000]]);
        app(PurchaseService::class)->transition($pr, PurchaseRequestStatus::Submitted, $kho);
        app(PurchaseService::class)->approve($pr, $this->admin());                           // đã duyệt, chưa đặt NCC

        $this->actingAs($kho)->get(route('admin.goods-receipts.create', ['ma' => $pr->code]))
            ->assertRedirect(route('admin.purchase-requests.show', $pr))->assertSessionHas('error');
        $this->get(route('admin.goods-receipts.create', ['ma' => 'không-có']))->assertOk()
            ->assertSee('data-testid="receipt-code-miss"', false)->assertDontSee('name="purchase_request_id"', false);
        $this->get(route('admin.goods-receipts.create', ['ma' => ['x']]))->assertOk();      // ?ma[]= không làm trang lỗi
    }

    public function test_ambiguous_text_lists_the_matching_requests(): void
    {
        $a = $this->orderedRequest([1 => [5, 120000]]);
        $b = $this->orderedRequest([3 => [2, 50000]]);
        $supplier = Supplier::where('code', 'NCC-001')->firstOrFail();

        $this->actingAs($this->kho())->get(route('admin.goods-receipts.create', ['ma' => $supplier->name]))->assertOk()
            ->assertSee('data-testid="receipt-code-miss"', false)->assertSeeText('Có 2 yêu cầu khớp')
            ->assertSee($a->code)->assertSee($b->code)->assertDontSee('name="purchase_request_id"', false);
    }
}
