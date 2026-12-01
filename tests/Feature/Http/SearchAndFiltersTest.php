<?php

namespace Tests\Feature\Http;

use App\Models\Plant;
use App\Models\PlantUnit;
use App\Models\Supplier;
use App\Models\User;
use App\Services\DefectReportService;
use App\Services\PurchaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsOrders;
use Tests\TestCase;

/**
 * 30/11: gợi ý ngay khi khách gõ ở ô tìm (không phải bấm tìm), ô tìm + bộ lọc trang Kho (gõ có gợi ý, đổi ô chọn là lọc),
 * ô tìm cho các danh sách chứng từ kho.
 */
class SearchAndFiltersTest extends TestCase
{
    use BuildsOrders, RefreshDatabase;

    public function test_customer_gets_suggestions_while_typing(): void
    {
        Plant::where('name', 'Cây Kim Ngân')->update(['is_active' => false]);            // ngừng bán: không gợi ý
        $json = $this->getJson(route('plants.suggest', ['q' => 'kim']))->assertOk()->json();
        $names = array_column($json['items'], 'name');
        $this->assertContains('Cây Kim Tiền', $names);
        $this->assertNotContains('Cây Kim Ngân', $names);
        $this->assertSame('250.000đ', collect($json['items'])->firstWhere('name', 'Cây Kim Tiền')['price']);
        $this->assertStringContainsString('keyword=kim', $json['all_url']);

        $this->assertSame('Cây Lưỡi Hổ', $this->getJson(route('plants.suggest', ['q' => 'lưỡi']))->json('items.0.name'));   // tên bắt đầu bằng từ khóa
        $this->assertSame('Cây Lưỡi Hổ', $this->getJson(route('plants.suggest', ['q' => 'luoi ho']))->json('items.0.name'));  // gõ không dấu
        $this->assertSame([], $this->getJson(route('plants.suggest', ['q' => '%']))->json('items'));     // ký tự đại diện LIKE không khớp mọi cây
        $this->assertSame([], $this->getJson(route('plants.suggest', ['q' => '']))->json('items'));
        $this->assertNotEmpty($this->getJson(route('plants.suggest', ['q' => 'GL00003']))->json('items'));   // theo mã SKU

        $this->get(route('home'))->assertOk()->assertSee('data-suggest-url="'.route('plants.suggest').'"', false)->assertSee('js/search-suggest.js');
        $this->get(route('plants.index', ['keyword' => 'GL00003']))->assertOk()->assertSee('Cây Lưỡi Hổ');   // trang kết quả tìm cả SKU
    }

    public function test_stock_page_search_and_filters(): void
    {
        DB::table('plants')->where('id', 2)->update(['is_active' => false]);
        $kho = User::factory()->warehouse()->create();
        $this->actingAs($kho);
        $page = $this->get(route('admin.inventory.index'))->assertOk()->assertSee('data-testid="inventory-filters"', false)
            ->assertSee('data-suggest-url="'.route('admin.inventory.suggest').'"', false);
        $this->assertStringContainsString(Plant::count().' cây', $page->getContent());

        $this->get(route('admin.inventory.index', ['q' => 'GL00003']))->assertOk()->assertSee('Cây Lưỡi Hổ')->assertDontSee('Cây Kim Tiền');
        $this->get(route('admin.inventory.index', ['ban' => 'ngung-ban']))->assertOk()->assertSee('Cây Kim Ngân')->assertDontSee('Cây Kim Tiền');
        $this->get(route('admin.inventory.index', ['category' => 3]))->assertOk()->assertSee('Sen Đá Nâu')->assertDontSee('Cây Kim Tiền');
        $this->get(route('admin.inventory.index', ['tinh-trang' => 'het-hang']))->assertOk()->assertSee('Không có cây nào khớp bộ lọc');
        $this->get(route('admin.inventory.index', ['low' => 1]))->assertOk()->assertSee('Dang Cao Tri')->assertDontSee('Cây Kim Tiền');   // link email cũ vẫn chạy
        $this->get(route('admin.inventory.index', ['tinh-trang' => 'con-hang', 'sap-xep' => 'ton-nhieu']))->assertOk()
            ->assertSeeInOrder(['Sen Đá Nâu', 'Cây Lưỡi Hổ'])->assertDontSee('Dang Cao Tri');

        $json = $this->getJson(route('admin.inventory.suggest', ['q' => 'dang']))->assertOk()->json();
        $this->assertSame(['Dang Cao Tri', 'Tồn 1', 'Sắp hết'], [$json['items'][0]['name'], $json['items'][0]['price'], $json['items'][0]['badge']]);
        $this->assertStringEndsWith('/admin/inventory/16', $json['items'][0]['url']);

        $this->actingAs(User::factory()->staff()->create(['permissions' => ['orders']]))->getJson(route('admin.inventory.suggest', ['q' => 'kim']))->assertForbidden();
        $this->actingAs($this->customer())->getJson(route('plants.suggest', ['q' => 'kim']))->assertOk();
    }

    public function test_stock_document_lists_have_a_search_box(): void
    {
        $kho = User::factory()->warehouse()->create();
        $purchases = app(PurchaseService::class);
        $pr = $purchases->createRequest($kho, [3 => ['quantity' => 5, 'estimated_unit_cost' => 50000]]);
        $other = $purchases->createRequest($kho, [1 => ['quantity' => 2, 'estimated_unit_cost' => 50000]]);
        $receipt = $purchases->createReceipt($kho, Supplier::where('code', 'NCC-002')->firstOrFail(), null, [1 => ['quantity_received' => 1, 'unit_cost' => 1000]], 'HD-777');
        $pot = PlantUnit::where('plant_id', 5)->where('status', 'in_stock')->orderBy('id')->firstOrFail();
        $report = app(DefectReportService::class)->create($kho, [$pot->code => ['type' => 'dead']], null);

        $this->actingAs($kho);
        $this->get(route('admin.purchase-requests.index', ['q' => 'Lưỡi Hổ']))->assertOk()->assertSee('data-testid="list-search"', false)
            ->assertSee($pr->code)->assertDontSee($other->code);
        $this->get(route('admin.goods-receipts.index', ['q' => 'HD-777']))->assertOk()->assertSee($receipt->code);
        $this->get(route('admin.goods-receipts.index', ['q' => 'không có']))->assertOk()->assertDontSee($receipt->code);
        $this->get(route('admin.defect-reports.index', ['q' => $pot->displayCode()]))->assertOk()->assertSee($report->code);
        $this->get(route('admin.defect-reports.index', ['q' => 'Kim Tiền']))->assertOk()->assertDontSee($report->code);
        $this->get(route('admin.receipt-adjustments.index', ['q' => 'DC-']))->assertOk()->assertSee('data-testid="list-search"', false);
    }
}
