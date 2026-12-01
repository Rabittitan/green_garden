<?php

namespace Tests\Feature\Regression;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsOrders;
use Tests\TestCase;

/**
 * Hồi quy (01/12, làm ô tìm nhanh quản trị):
 *  - ?q[]=... (mảng) ở ô tìm từng gây lỗi 500 "Array to string conversion" (Search::clean ép (string) mảng).
 *  - Ô tìm của danh sách đơn quản trị không thoát ký tự đại diện của LIKE: gõ "%" hiện mọi đơn.
 */
class SearchInputTest extends TestCase
{
    use BuildsOrders, RefreshDatabase;

    public function test_array_query_parameter_is_treated_as_no_keyword(): void
    {
        $this->get(route('plants.suggest').'?q[]=kim')->assertOk()->assertJsonPath('items', []);
        $this->get(route('news.index').'?q[]=kim')->assertOk();
        $this->actingAs($this->customer())->get(route('orders.index').'?q[]=kim')->assertOk();

        $this->actingAs($this->admin());
        foreach (['admin.inventory.index', 'admin.inventory.suggest', 'admin.purchase-requests.index', 'admin.goods-receipts.index',
            'admin.stock-counts.index', 'admin.defect-reports.index', 'admin.receipt-adjustments.index', 'admin.notices.index',
            'admin.plants.index', 'admin.customers.index', 'admin.coupons.index', 'admin.articles.index', 'admin.orders.index',
            'admin.search', 'admin.search.suggest'] as $name) {
            $status = $this->get(route($name).'?q[]=kim')->getStatusCode();
            $this->assertLessThan(500, $status, "{$name}?q[]=kim -> {$status}");
        }
    }

    public function test_percent_sign_in_admin_customer_and_coupon_search_does_not_list_everything(): void
    {
        $this->actingAs($this->admin())->get(route('admin.customers.index', ['q' => '%']))->assertOk()->assertDontSee('khach@greenlife.test');
        $this->get(route('admin.customers.index', ['q' => 'khach@']))->assertOk()->assertSee('khach@greenlife.test');
        $this->get(route('admin.coupons.index', ['q' => '_']))->assertOk()->assertDontSee('CHAOBAN')->assertDontSee('GIAM10');
        $this->get(route('admin.coupons.index', ['q' => 'chao']))->assertOk()->assertSee('CHAOBAN')->assertDontSee('GIAM10');
    }

    public function test_percent_sign_in_admin_order_search_does_not_list_every_order(): void
    {
        $a = $this->place();
        $b = $this->place();
        $this->actingAs($this->admin())->get(route('admin.orders.index', ['q' => '%']))->assertOk()
            ->assertDontSee($a->code)->assertDontSee($b->code);
        $this->get(route('admin.orders.index', ['q' => $a->code]))->assertOk()->assertSee($a->code)->assertDontSee($b->code);
    }
}
