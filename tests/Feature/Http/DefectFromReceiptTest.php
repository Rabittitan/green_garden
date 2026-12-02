<?php

namespace Tests\Feature\Http;

use App\Models\DefectReport;
use App\Models\PlantUnit;
use App\Services\DefectReportService;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsOrders;
use Tests\TestCase;

/**
 * 02/12 (chủ shop: "chỉnh sửa lại UI báo lỗi sản phẩm nhập từ NCC"): từ trang phiếu nhập hoặc gõ mã phiếu nhập, trang Lập phiếu
 * báo lỗi mở danh sách chậu của phiếu đó để tích chậu lỗi, loại lỗi "Nhà cung cấp giao lỗi"; nói rõ trả NCC hay xuất hủy.
 */
class DefectFromReceiptTest extends TestCase
{
    use BuildsOrders, RefreshDatabase;

    /** @return list<PlantUnit> */
    private function pots(int $receiptId): array
    {
        return PlantUnit::whereIn('goods_receipt_item_id', fn ($q) => $q->from('goods_receipt_items')->where('goods_receipt_id', $receiptId)->select('id'))
            ->orderBy('id')->get()->all();
    }

    public function test_receipt_page_offers_return_or_write_off_and_opens_its_pots(): void
    {
        $receipt = $this->receiveGoods([1 => [3, 60000], 3 => [2, 40000]]);
        $kho = $this->kho();
        $this->actingAs($kho)->get(route('admin.goods-receipts.show', $receipt))->assertOk()
            ->assertSee('data-testid="receipt-return-btn"', false)
            ->assertSee(route('admin.defect-reports.create', ['phieu' => $receipt->code]), false);
        $this->actingAs($this->admin())->get(route('admin.goods-receipts.show', $receipt))->assertOk()
            ->assertDontSee('data-testid="receipt-defect-btn"', false)->assertDontSee('data-testid="receipt-return-btn"', false);   // QTV chỉ duyệt

        [$a, $b, $c, $d] = $this->pots($receipt->id);
        $order = app(OrderService::class)->confirm($this->place(cart: [1 => 1]), $this->admin());
        app(OrderService::class)->ship($order, 'GHN', 'X1', $this->admin(), [$a->code]);              // chậu đã giao: không chọn được
        $held = app(DefectReportService::class)->create($kho, [$b->code => ['type' => 'dead']], null);   // đang chờ duyệt ở phiếu khác

        $page = $this->actingAs($kho)->get(route('admin.defect-reports.create', ['phieu' => mb_strtolower($receipt->code)]))->assertOk()
            ->assertSee('data-testid="defect-receipt-pots"', false)->assertSeeText($receipt->supplier->name)
            ->assertSee('name="lines['.$c->code.'][type]" value="supplier"', false)
            ->assertSee('data-testid="defect-receipt-return-hint"', false)
            ->assertSee(route('admin.receipt-adjustments.create', $receipt), false)
            ->assertSee('<option value="supplier" selected', false)->getContent();
        foreach ([$a, $b] as $locked) {
            $this->assertMatchesRegularExpression('/id="pot-'.$locked->code.'"[^>]*disabled/s', $page, "Chậu {$locked->code} phải bị khóa");
        }
        $this->assertStringContainsString('chờ duyệt '.$held->code, $page);

        $this->post(route('admin.defect-reports.store'), ['note' => 'NCC giao úng',
            'lines' => [$c->code => ['type' => 'supplier'], $d->code => ['type' => 'supplier']]])->assertRedirect();
        $report = DefectReport::latest('id')->firstOrFail();
        $this->assertSame(['supplier', 'supplier'], $report->items()->orderBy('id')->pluck('defect_type')->all());
    }

    public function test_unknown_or_draft_receipt_code_shows_a_hint(): void
    {
        $draft = $this->receiveGoods([1 => [1, 60000]], complete: false);
        foreach (['PN-0000-0000', $draft->code, ['x']] as $code) {
            $this->actingAs($this->kho())->get(route('admin.defect-reports.create', ['phieu' => $code]))->assertOk()
                ->assertDontSee('data-testid="defect-receipt-pots"', false);
        }
        $this->get(route('admin.defect-reports.create', ['phieu' => 'PN-0000-0000']))->assertSee('data-testid="defect-receipt-miss"', false);
        $this->get(route('admin.defect-reports.create'))->assertOk()->assertSee('data-testid="defect-receipt-form"', false)
            ->assertDontSee('data-testid="defect-receipt-miss"', false);
    }
}
