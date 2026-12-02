<?php

namespace Tests\Feature\Regression;

use App\Models\PlantUnit;
use App\Services\ReceiptAdjustmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsOrders;
use Tests\TestCase;

/**
 * Lỗi 02/12: từ 01/12 cột kind / status của phiếu điều chỉnh nhập là enum, nhưng 2 view còn so với chuỗi ('return', 'price',
 * 'submitted'). Collection::where so lỏng enum với chuỗi luôn sai, nên:
 *  - trang phiếu điều chỉnh không hiện chậu / dòng sửa giá, quản trị viên duyệt mà không thấy mình duyệt gì;
 *  - trang phiếu nhập vẫn hiện nút "Lập phiếu điều chỉnh" khi đã có 1 phiếu chờ duyệt (bấm vào mới bị chặn).
 */
class EnumViews0212Test extends TestCase
{
    use BuildsOrders, RefreshDatabase;

    public function test_adjustment_page_shows_its_pots_and_prices_to_the_approver(): void
    {
        $receipt = $this->receiveGoods([1 => [4, 60000]]);
        [$back, $ghost] = PlantUnit::whereIn('goods_receipt_item_id', $receipt->items()->pluck('id'))->orderBy('id')->limit(2)->get()->all();
        $adj = app(ReceiptAdjustmentService::class)->create($this->kho(), $receipt,
            [$back->code => ['kind' => 'return', 'note' => 'Úng rễ'], $ghost->code => ['kind' => 'excess']],
            [$receipt->items()->sole()->id => 55000], null, 'NCC giao 1 chậu úng, ghi thừa 1, hóa đơn 55k');

        $this->actingAs($this->admin())->get(route('admin.receipt-adjustments.show', $adj))->assertOk()
            ->assertSee('data-testid="adjust-pots"', false)
            ->assertSeeText($back->displayCode())->assertSeeText($ghost->displayCode())->assertSeeText('Úng rễ')
            ->assertSeeText('Trừ kho 1 chậu trả NCC')->assertSeeText('Hủy mã 1 chậu ghi thừa')->assertSeeText('Sửa giá nhập 1 dòng');
    }

    public function test_receipt_page_hides_a_second_adjustment_while_one_is_pending(): void
    {
        $receipt = $this->receiveGoods([1 => [2, 60000]]);
        $create = route('admin.receipt-adjustments.create', $receipt);
        $this->actingAs($this->kho())->get(route('admin.goods-receipts.show', $receipt))->assertOk()->assertSee($create, false);

        $pot = PlantUnit::whereIn('goods_receipt_item_id', $receipt->items()->pluck('id'))->orderBy('id')->value('code');
        app(ReceiptAdjustmentService::class)->create($this->kho(), $receipt, [$pot => ['kind' => 'return']], [], null, 'Trả 1 chậu');
        $this->get(route('admin.goods-receipts.show', $receipt))->assertOk()->assertDontSee($create, false)
            ->assertSeeText('đang có 1 phiếu điều chỉnh chờ duyệt');
    }
}
