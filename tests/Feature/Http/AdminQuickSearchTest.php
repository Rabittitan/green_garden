<?php

namespace Tests\Feature\Http;

use App\Enums\PlantUnitStatus;
use App\Models\Plant;
use App\Models\PlantUnit;
use App\Models\User;
use App\Services\PurchaseService;
use App\Services\StockCountService;
use App\Support\UnitCode;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsOrders;
use Tests\TestCase;

/**
 * Ô tìm nhanh trên đầu mọi trang quản trị (01/12): đơn (mã, SĐT, tên người nhận), cây (tên, SKU), mã chậu, mã chứng từ.
 * Mỗi người chỉ thấy nhóm kết quả thuộc nhóm quyền của mình; trang gợi ý + trang kết quả chỉ đọc.
 */
class AdminQuickSearchTest extends TestCase
{
    use BuildsOrders, RefreshDatabase;

    /** @return array<string, list<string>> tiêu đề nhóm => tên các kết quả (JSON gợi ý) */
    private function suggest(User $user, string $q): array
    {
        $json = $this->actingAs($user)->getJson(route('admin.search.suggest', ['q' => $q]))->assertOk()
            ->assertJsonPath('all_url', route('admin.search', ['q' => $q]))->json();

        return collect($json['groups'])->mapWithKeys(fn ($g) => [$g['title'] => array_column($g['items'], 'name')])->all();
    }

    public function test_search_box_is_on_every_admin_page_with_a_placeholder_matching_the_role(): void
    {
        $sales = User::factory()->staff()->create();
        $reviewsOnly = User::factory()->staff()->create(['permissions' => ['reviews']]);
        $cases = [
            [$this->admin(), 'Tìm đơn, SĐT, cây, mã chậu, mã phiếu…'],
            [$this->kho(), 'Tìm đơn, SĐT, cây, mã chậu, mã phiếu…'],
            [$sales, 'Tìm đơn, SĐT, cây…'],                                  // NV bán hàng: không có kho / nhập hàng
        ];
        foreach ($cases as [$user, $placeholder]) {
            foreach (['admin.tasks', 'admin.notices.index'] as $page) {
                $this->actingAs($user)->get(route($page))->assertOk()
                    ->assertSee('data-testid="admin-search"', false)->assertSee('placeholder="'.$placeholder.'"', false)
                    ->assertSee(route('admin.search.suggest'), false)->assertSee('js/search-suggest.js', false);
            }
        }

        // Nhân viên chỉ có nhóm Đánh giá: không có gì để tìm -> không hiện ô; mở thẳng trang tìm thì được báo rõ
        $this->actingAs($reviewsOnly)->get(route('admin.reviews.index'))->assertOk()->assertDontSee('data-testid="admin-search"', false);
        $this->get(route('admin.search', ['q' => 'GL']))->assertOk()->assertSee('data-testid="search-no-scope"', false);
        $this->getJson(route('admin.search.suggest', ['q' => 'GL']))->assertOk()->assertExactJson(['groups' => [], 'all_url' => route('admin.search', ['q' => 'GL'])]);

        // Trang tìm không có từ khóa: hướng dẫn tìm được gì; ô tìm trên đầu trang giữ từ khóa đang tìm
        $this->actingAs($sales)->get(route('admin.search'))->assertOk()->assertSee('data-testid="search-hint"', false)
            ->assertSee('đơn hàng: mã đơn, số điện thoại, tên người nhận')->assertDontSee('chậu: mã trên tem');
        $this->get(route('admin.search', ['q' => 'Kim tiền']))->assertOk()->assertSee('value="Kim tiền"', false);
    }

    public function test_each_role_only_finds_what_its_permission_groups_can_open(): void
    {
        $order = $this->place();
        $unit = PlantUnit::where('status', PlantUnitStatus::InStock->value)->orderBy('id')->firstOrFail();
        $pr = app(PurchaseService::class)->createRequest($this->kho(), [1 => ['quantity' => 3, 'estimated_unit_cost' => 1000]]);
        $count = app(StockCountService::class)->create($this->kho(), null, 'Kiểm thử ô tìm');
        $plant = Plant::findOrFail(1);

        $sales = User::factory()->staff()->create();
        $packer = User::factory()->warehouse()->create(['permissions' => ['fulfillment']]);
        $buyer = User::factory()->warehouse()->create(['permissions' => ['purchasing']]);
        $catalog = User::factory()->staff()->create(['permissions' => ['catalog']]);

        // Quản trị viên: mọi nhóm
        $this->assertSame([$order->code.' · Nguyễn Văn Khách'], $this->suggest($this->admin(), $order->code)['Đơn hàng']);
        $this->assertSame(['Chậu '.UnitCode::format($unit->code)], $this->suggest($this->admin(), $unit->code)['Mã chậu']);
        $this->assertSame([$pr->code], $this->suggest($this->admin(), $pr->code)['Yêu cầu nhập']);
        $this->assertSame([$count->code], $this->suggest($this->admin(), $count->code)['Phiếu kiểm kê']);

        // NV kho đủ nhóm: đơn, cây (mở sổ kho), chậu (quét tem: gõ thường, có gạch vẫn khớp), mọi chứng từ kho / nhập hàng
        $kho = $this->kho();
        $this->assertArrayHasKey('Đơn hàng', $this->suggest($kho, $order->code));
        $this->assertArrayHasKey('Mã chậu', $this->suggest($kho, strtolower(UnitCode::format($unit->code))));
        $this->assertArrayHasKey('Yêu cầu nhập', $this->suggest($kho, $pr->code));
        $this->assertArrayHasKey('Phiếu kiểm kê', $this->suggest($kho, $count->code));
        $this->actingAs($kho)->getJson(route('admin.search.suggest', ['q' => $plant->sku]))
            ->assertJsonPath('groups.0.items.0.url', route('admin.inventory.show', $plant))->assertJsonPath('groups.0.items.0.price', 'Tồn '.$plant->stock);

        // NV bán hàng: đơn + cây (mở trang sửa cây, thấy giá); KHÔNG thấy chậu, yêu cầu nhập, kiểm kê
        $this->assertArrayHasKey('Đơn hàng', $this->suggest($sales, $order->code));
        $this->assertSame([], $this->suggest($sales, $unit->code));
        $this->assertSame([], $this->suggest($sales, $pr->code));
        $this->assertSame([], $this->suggest($sales, $count->code));
        $this->actingAs($sales)->getJson(route('admin.search.suggest', ['q' => $plant->sku]))
            ->assertJsonPath('groups.0.items.0.url', route('admin.plants.edit', $plant))->assertJsonMissingPath('groups.0.items.0.badge');

        // Nhóm quyền bị bớt: chỉ Đóng gói -> chỉ đơn; chỉ Nhập hàng -> yêu cầu nhập, không thấy kiểm kê / chậu / đơn / cây;
        // chỉ Cây cảnh -> chỉ cây
        $this->assertArrayHasKey('Đơn hàng', $this->suggest($packer, $order->code));
        $this->assertSame([], $this->suggest($packer, $plant->sku));
        $this->assertSame([], $this->suggest($packer, $unit->code));
        $this->assertSame([$pr->code], $this->suggest($buyer, $pr->code)['Yêu cầu nhập']);
        $this->assertSame([], $this->suggest($buyer, $count->code));
        $this->assertSame([], $this->suggest($buyer, $order->code));
        $this->assertSame([], $this->suggest($catalog, $order->code));
        $this->assertArrayHasKey('Cây cảnh', $this->suggest($catalog, $plant->sku));

        // Trang kết quả (Enter) lọc giống hệt gợi ý
        $this->actingAs($sales)->get(route('admin.search', ['q' => $unit->code]))->assertOk()
            ->assertSee('data-testid="search-empty"', false)->assertDontSee(route('admin.units.index', ['ma' => $unit->code]), false);
        $this->actingAs($kho)->get(route('admin.search', ['q' => $unit->code]))->assertOk()
            ->assertSee('data-testid="search-group-units"', false)->assertSee(route('admin.units.index', ['ma' => $unit->code]), false)
            ->assertSee('data-testid="search-exact"', false);
        $this->actingAs($buyer)->get(route('admin.search', ['q' => $pr->code]))->assertOk()
            ->assertSee('data-testid="search-group-purchase_request"', false)->assertSee(route('admin.purchase-requests.show', $pr), false);
    }

    public function test_orders_match_code_phone_in_any_format_and_recipient_name(): void
    {
        $order = $this->place();                                             // SĐT người nhận 0900000002, tên "Nguyễn Văn Khách"
        $admin = $this->admin();
        foreach (['090 000 0002', '0900.000.002', '+84 900 000 002', '900000002', 'văn khách', strtolower($order->code)] as $q) {
            $this->assertContains($order->code.' · Nguyễn Văn Khách', $this->suggest($admin, $q)['Đơn hàng'] ?? [], "Không tìm được đơn bằng \"{$q}\"");
        }
        // Ký tự đại diện của LIKE gõ vào không khớp mọi đơn
        $this->assertArrayNotHasKey('Đơn hàng', $this->suggest($admin, '%'));
        $this->assertArrayNotHasKey('Đơn hàng', $this->suggest($admin, '__'));
    }

    public function test_exact_code_group_comes_first_and_long_groups_link_to_the_full_list(): void
    {
        $pr = app(PurchaseService::class)->createRequest($this->kho(), [1 => ['quantity' => 3, 'estimated_unit_cost' => 1000]]);
        DB::table('plants')->where('id', 2)->update(['name' => 'Cây mẫu '.$pr->code]);   // cây cũng "chứa" mã phiếu, nhưng chỉ phiếu khớp đúng
        $this->actingAs($this->admin())->getJson(route('admin.search.suggest', ['q' => $pr->code]))->assertOk()
            ->assertJsonPath('groups.0.title', 'Yêu cầu nhập')->assertJsonPath('groups.1.title', 'Cây cảnh');

        // Nhiều hơn số dòng của trang: nhóm có link "Xem tất cả" sang danh sách đầy đủ (lọc sẵn từ khóa)
        for ($i = 0; $i < 21; $i++) {
            $this->place(cart: [($i % 10) + 1 => 1]);
        }
        $this->get(route('admin.search', ['q' => '0900000002']))->assertOk()
            ->assertSee('data-testid="search-group-orders"', false)->assertSee(e(route('admin.orders.index', ['q' => '0900000002'])), false);
        $this->assertSame(4, count($this->suggest($this->admin(), '0900000002')['Đơn hàng']));      // gợi ý: 4 dòng mỗi nhóm
    }

    public function test_search_reads_only_with_a_fixed_number_of_queries(): void
    {
        $order = $this->place();
        $unit = PlantUnit::where('status', PlantUnitStatus::InStock->value)->orderBy('id')->firstOrFail();
        app(PurchaseService::class)->createRequest($this->kho(), [1 => ['quantity' => 3, 'estimated_unit_cost' => 1000]]);
        $users = [$this->admin(), $this->kho(), User::factory()->staff()->create()];
        $writes = [];
        DB::listen(function (QueryExecuted $e) use (&$writes) {
            if (preg_match('/^\s*(insert|update|delete|replace)\b/i', $e->sql)) {
                $writes[] = $e->sql;
            }
        });

        foreach ($users as $user) {
            foreach ([$order->code, $unit->code, 'YCN', '0', 'Kim'] as $q) {
                $this->actingAs($user)->get(route('admin.search', ['q' => $q]))->assertOk();
                $this->getJson(route('admin.search.suggest', ['q' => $q]))->assertOk();
            }
        }
        $this->assertSame([], $writes, 'Ô tìm nhanh ghi DB');

        // Số câu SQL của phần tìm không tăng theo dữ liệu: đo 1 lượt tìm "0" (khớp đơn, cây, phiếu) trước / sau khi thêm dữ liệu
        $measure = function () {
            $n = 0;
            DB::listen(function () use (&$n) {
                $n++;
            });
            $this->actingAs($this->admin())->get(route('admin.search', ['q' => '0']))->assertOk();

            return $n;
        };
        $small = $measure();
        for ($i = 0; $i < 5; $i++) {
            $this->place();
        }
        app(PurchaseService::class)->createRequest($this->kho(), [2 => ['quantity' => 1, 'estimated_unit_cost' => 1000]]);
        $large = $measure();
        $this->assertLessThanOrEqual(15, $large);
        $this->assertSame($small, $large, "Trang tìm: {$small} -> {$large} câu SQL khi thêm dữ liệu");
    }

    public function test_results_page_escapes_customer_text_and_warehouse_sees_stock_state(): void
    {
        $order = $this->place();
        DB::table('orders')->where('id', $order->id)->update(['recipient_name' => '<b>Khách "lạ"</b>']);   // tên do khách nhập: phải escape
        $this->actingAs($this->admin())->get(route('admin.search', ['q' => $order->code]))->assertOk()
            ->assertDontSee('<b>Khách', false)->assertSee('&lt;b&gt;Khách &quot;lạ&quot;&lt;/b&gt;', false);

        DB::table('plants')->where('id', 1)->update(['reorder_point' => 100000]);            // dưới ngưỡng tồn
        $plant = Plant::findOrFail(1);
        $this->actingAs($this->kho())->getJson(route('admin.search.suggest', ['q' => $plant->sku]))->assertOk()
            ->assertJsonPath('groups.0.title', 'Cây cảnh')->assertJsonPath('groups.0.items.0.name', $plant->name)
            ->assertJsonPath('groups.0.items.0.badge', $plant->stock === 0 ? 'Hết hàng' : 'Sắp hết');
    }
}
