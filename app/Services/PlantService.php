<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\Plant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Danh mục cây: thêm (kèm tồn đầu kỳ qua sổ kho), sửa thông tin, ngừng bán + xóa mềm.
 * Tồn kho / giá vốn KHÔNG sửa ở đây: chỉ đổi qua InventoryService (sổ kho).
 *
 * Phân quyền (chủ shop, 01/12): chỉ quản trị viên thêm cây, xóa cây và đổi các ô trong ADMIN_ONLY (tiền, mã, trạng thái bán,
 * ngưỡng tồn). Nhân viên nhóm Cây cảnh chỉ sửa thông tin mô tả; ô ADMIN_ONLY họ gửi lên bị bỏ qua.
 * $by = null: lệnh nội bộ (seeder, artisan, test dựng dữ liệu), không bị giới hạn.
 */
class PlantService
{
    /** Ô chỉ quản trị viên đổi: giá bán, phí ship, mã SKU, bật / tắt bán, ngưỡng nhập thêm. */
    public const ADMIN_ONLY = ['price', 'ship_base_fee', 'ship_extra_fee', 'sku', 'is_active', 'reorder_point'];

    public function __construct(private InventoryService $inventory) {}

    /** @param array<string, mixed> $fields */
    public function create(array $fields, int $openingStock, int $costPrice, bool $active, ?int $by): Plant
    {
        $user = $by !== null ? User::find($by) : null;
        if ($by !== null && ! $user?->isAdmin()) {                          // 01/12: nhân viên không thêm cây (chỉ sửa mô tả)
            throw new BusinessException('Chỉ quản trị viên thêm cây mới. Nhân viên sửa được thông tin mô tả của cây đang có.');
        }
        if (! isset($fields['reorder_point'])) {                            // ngưỡng tồn: chỉ quản trị viên đặt (30/11)
            $fields['reorder_point'] = (int) config('shop.inventory.default_reorder_point', 5);
        }
        if ($openingStock > 0 && $costPrice < 1) {                          // tồn đầu kỳ cần giá vốn > 0 (góp ý 30/11)
            throw new BusinessException('Giá nhập tồn đầu kỳ phải lớn hơn 0đ.');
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
        if ($by !== null && ! $by->isAdmin()) {
            $fields = array_diff_key($fields, array_flip(self::ADMIN_ONLY));  // nhân viên: chỉ thông tin mô tả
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

    /** Ngừng bán rồi xóa mềm: đơn cũ, sổ kho, đánh giá vẫn giữ nguyên tham chiếu. Chỉ quản trị viên (01/12). */
    public function delete(Plant $plant, ?User $by = null): void
    {
        if ($by !== null && ! $by->isAdmin()) {
            throw new BusinessException('Chỉ quản trị viên xóa cây.');
        }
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
