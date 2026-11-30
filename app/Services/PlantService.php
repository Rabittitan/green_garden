<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\Plant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Danh mục cây: thêm (kèm tồn đầu kỳ qua sổ kho, chỉ quản trị viên), sửa thông tin, ngừng bán + xóa mềm.
 * Tồn kho / giá vốn KHÔNG sửa ở đây: chỉ đổi qua InventoryService (sổ kho).
 */
class PlantService
{
    public function __construct(private InventoryService $inventory) {}

    /** @param array<string, mixed> $fields */
    public function create(array $fields, int $openingStock, int $costPrice, bool $active, ?int $by): Plant
    {
        $isAdmin = $by !== null && (bool) User::find($by)?->isAdmin();
        if (! $isAdmin || ! isset($fields['reorder_point'])) {               // ngưỡng tồn: chỉ quản trị viên đặt (30/11)
            $fields['reorder_point'] = (int) config('shop.inventory.default_reorder_point', 5);
        }
        if ($openingStock > 0) {                                            // tồn đầu kỳ không qua duyệt: chỉ quản trị viên (góp ý 30/11)
            if (! $isAdmin) {
                throw new BusinessException('Chỉ quản trị viên được ghi tồn đầu kỳ. Nhân viên để tồn đầu kỳ 0 rồi nhập hàng qua yêu cầu nhập / phiếu nhập.');
            }
            if ($costPrice < 1) {
                throw new BusinessException('Giá nhập tồn đầu kỳ phải lớn hơn 0đ.');
            }
        }

        return DB::transaction(function () use ($fields, $openingStock, $costPrice, $active, $by) {
            $sku = ($fields['sku'] ?? null) ?: null;
            $plant = Plant::create(['sku' => $sku ?? 'TMP-'.Str::uuid(), 'slug' => $this->uniqueSlug((string) $fields['name']), 'is_active' => $active] + $fields);
            if ($sku === null) {                                                // mã tự sinh theo id: GL00017
                $plant->update(['sku' => 'GL'.str_pad((string) $plant->id, 5, '0', STR_PAD_LEFT)]);
            }
            $this->inventory->opening($plant, $openingStock, $costPrice, $by);

            return $plant;
        }, 3);
    }

    /** @param array<string, mixed> $fields */
    public function update(Plant $plant, array $fields, ?User $by = null): Plant
    {
        if ($by === null || ! $by->isAdmin()) {
            unset($fields['reorder_point']);                                // ngưỡng tồn: chỉ quản trị viên đổi
        }

        return DB::transaction(function () use ($plant, $fields) {
            $plant->update($fields);                                        // stock / cost_price không có trong $fields (và bị chặn ở model)

            return $plant;
        }, 3);
    }

    /**
     * Quản trị viên sửa nhanh ngưỡng nhập thêm của nhiều cây (trang Kho). Chỉ ghi cây có thay đổi.
     *
     * @param  array<int|string, int|string|null>  $thresholds  plant_id => ngưỡng mới
     * @return int số cây đã đổi ngưỡng
     */
    public function updateThresholds(array $thresholds, User $by): int
    {
        if (! $by->isAdmin()) {
            throw new BusinessException('Chỉ quản trị viên đặt ngưỡng nhập thêm.');
        }
        $clean = [];
        foreach ($thresholds as $id => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            if (! is_numeric($value) || (int) $value < 0 || (int) $value > 100000) {
                throw new BusinessException('Ngưỡng nhập thêm phải là số từ 0 đến 100.000.');
            }
            $clean[(int) $id] = (int) $value;
        }

        return DB::transaction(function () use ($clean) {
            $changed = 0;
            foreach (Plant::withTrashed()->whereIn('id', array_keys($clean))->orderBy('id')->get() as $plant) {
                if ($plant->reorder_point !== $clean[$plant->id]) {
                    $plant->update(['reorder_point' => $clean[$plant->id]]);
                    $changed++;
                }
            }

            return $changed;
        }, 3);
    }

    /** Ngừng bán rồi xóa mềm: đơn cũ, sổ kho, đánh giá vẫn giữ nguyên tham chiếu. */
    public function delete(Plant $plant): void
    {
        DB::transaction(function () use ($plant) {
            $plant->update(['is_active' => false]);
            $plant->delete();
        }, 3);
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'cay';
        $slug = $base;
        for ($i = 2; Plant::withTrashed()->where('slug', $slug)->exists(); $i++) {
            $slug = $base.'-'.$i;
        }

        return $slug;
    }
}
