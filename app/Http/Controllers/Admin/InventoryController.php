<?php

namespace App\Http\Controllers\Admin;

use App\Enums\PlantUnitStatus;
use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\Plant;
use App\Services\PlantService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Kho: tồn hiện tại, sổ kho từng cây. Hàng lỗi: phiếu báo lỗi (DefectReportController). Kiểm kê: phiếu kiểm kê (StockCountController). */
class InventoryController extends Controller
{
    public function index(Request $request): View
    {
        $plants = Plant::with('category')
            ->when($request->boolean('low'), fn ($q) => $q->needsReorder())
            ->orderByRaw('stock <= reorder_point DESC')->orderBy('stock')->paginate(20)->withQueryString();

        return view('admin.inventory.index', compact('plants'));
    }

    /** Quản trị viên lưu ngưỡng nhập thêm của các cây trên trang Kho. */
    public function thresholds(Request $request, PlantService $plants): RedirectResponse
    {
        $data = $request->validate(['thresholds' => ['required', 'array', 'max:200'], 'thresholds.*' => ['nullable', 'integer', 'min:0', 'max:100000']],
            [], ['thresholds' => 'ngưỡng', 'thresholds.*' => 'ngưỡng nhập thêm']);
        try {
            $n = $plants->updateThresholds($data['thresholds'], $request->user());
        } catch (BusinessException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $n > 0 ? "Đã lưu ngưỡng nhập thêm cho {$n} cây." : 'Ngưỡng không có gì thay đổi.');
    }

    public function show(Plant $plant): View
    {
        $movements = $plant->stockMovements()->with(['orderItem.order', 'goodsReceiptItem.receipt', 'defectItem', 'adjustmentItem', 'creator'])
            ->latest('id')->paginate(30);
        $unitsOnShelf = $plant->units()->where('status', PlantUnitStatus::InStock->value)->count();
        $unlabeled = $plant->units()->where('status', PlantUnitStatus::InStock->value)->whereNull('label_printed_at')->count();

        return view('admin.inventory.show', compact('plant', 'movements', 'unitsOnShelf', 'unlabeled'));
    }
}
