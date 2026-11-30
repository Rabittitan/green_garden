<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ShippingZone;
use App\Models\ShippingZoneProvince;
use App\Services\ShippingZoneService;
use App\Support\VnDivisions;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Vùng phí vận chuyển: nhóm tỉnh + hệ số % (chỉ quản trị viên: giá hay biến động). Phí gốc nằm ở từng cây. */
class ShippingZoneController extends Controller
{
    public function __construct(private ShippingZoneService $zones) {}

    public function index(): View
    {
        $zones = ShippingZone::with('provinces')->orderBy('sort_order')->orderBy('id')->get();
        $assigned = $zones->flatMap(fn ($z) => $z->provinces->pluck('province'))->all();

        return view('admin.shipping-zones.index', [
            'zones' => $zones,
            'unassigned' => array_values(array_diff(VnDivisions::provinces(), $assigned)),
        ]);
    }

    public function create(): View
    {
        return view('admin.shipping-zones.form', $this->formData(new ShippingZone(['fee_percent' => 100])));
    }

    public function store(Request $request): RedirectResponse
    {
        $this->zones->save(null, $this->validated($request), $request->input('provinces', []));

        return redirect()->route('admin.shipping-zones.index')->with('success', 'Đã thêm vùng phí ship.');
    }

    public function edit(ShippingZone $shippingZone): View
    {
        return view('admin.shipping-zones.form', $this->formData($shippingZone->load('provinces')));
    }

    public function update(Request $request, ShippingZone $shippingZone): RedirectResponse
    {
        $this->zones->save($shippingZone, $this->validated($request), $request->input('provinces', []));

        return redirect()->route('admin.shipping-zones.index')->with('success', 'Đã cập nhật vùng phí ship.');
    }

    public function destroy(ShippingZone $shippingZone): RedirectResponse
    {
        $this->zones->delete($shippingZone);

        return redirect()->route('admin.shipping-zones.index')->with('success', 'Đã xóa vùng (các tỉnh của vùng chuyển về vùng mặc định).');
    }

    /** @return array<string, mixed> */
    private function formData(ShippingZone $zone): array
    {
        $taken = ShippingZoneProvince::with('zone')->when($zone->exists, fn ($q) => $q->where('shipping_zone_id', '<>', $zone->id))->get()
            ->mapWithKeys(fn ($p) => [$p->province => $p->zone->name])->all();

        return ['zone' => $zone, 'provinces' => VnDivisions::provinces(), 'taken' => $taken,
            'mine' => $zone->exists ? $zone->provinces->pluck('province')->all() : []];
    }

    /** @return array{name: string, fee_percent: int, is_default: bool, sort_order: int} */
    private function validated(Request $request): array
    {
        $d = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'fee_percent' => ['required', 'integer', 'min:1', 'max:1000'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:999'],
            'provinces' => ['nullable', 'array'], 'provinces.*' => ['string', 'max:100'],
        ], [], ['name' => 'tên vùng', 'fee_percent' => 'hệ số phí']);

        return ['name' => $d['name'], 'fee_percent' => (int) $d['fee_percent'], 'is_default' => $request->boolean('is_default'), 'sort_order' => (int) ($d['sort_order'] ?? 0)];
    }
}
