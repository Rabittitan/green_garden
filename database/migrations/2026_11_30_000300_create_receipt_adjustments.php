<?php

use App\Support\DbCheck;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phiếu điều chỉnh nhập / trả hàng nhà cung cấp (chủ shop duyệt 30/11/2026, "làm hết 1–7"). CHỈ THÊM:
 *  - receipt_adjustments: gắn 1 phiếu nhập đã nhập kho; nhân viên nhóm Nhập hàng lập, quản trị viên KHÁC người lập duyệt.
 *    Mỗi phiếu nhập có tối đa 1 phiếu điều chỉnh chờ duyệt (cột sinh pending_key + UNIQUE).
 *  - receipt_adjustment_items: từng chậu trả NCC (return) / bớt vì nhập thừa (excess), hoặc sửa giá nhập 1 dòng (price).
 *  - stock_movements.receipt_adjustment_item_id + 2 loại bút toán mới: supplier_return (−) và receipt_correction (−).
 *  - goods_receipt_items.quantity_corrected: số chậu ghi nhập thừa đã bớt (số nhập gốc giữ nguyên làm bằng chứng).
 *  - Chậu: trạng thái mới to_supplier (đã trả NCC) / void (hủy mã vì nhập thừa); sự kiện to_supplier / voided.
 * Các CHECK cũ chk_sm_type / chk_sm_sign / chk_sm_ref / chk_pu_status / chk_pue_type được định nghĩa lại để nhận giá trị mới
 * (giá trị cũ giữ nguyên, không nới điều kiện nào của chúng).
 */
return new class extends Migration
{
    private const SM_TYPES = ['opening', 'sale', 'sale_cancel', 'sale_return', 'purchase_receipt', 'adjustment', 'damage'];

    private const PU_STATUSES = ['in_stock', 'sold', 'damaged', 'lost'];

    private const PUE_TYPES = ['created', 'shipped', 'returned', 'damaged', 'lost', 'found'];

    public function up(): void
    {
        DbCheck::assertSupportedEngine();

        Schema::table('goods_receipt_items', function (Blueprint $table) {
            $table->unsignedInteger('quantity_corrected')->default(0)->after('quantity_rejected');
        });
        DbCheck::add('goods_receipt_items', 'chk_gri_corrected', 'quantity_corrected <= quantity_received');

        Schema::create('receipt_adjustments', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();                                  // DC-2611-0001
            $table->foreignId('goods_receipt_id')->constrained('goods_receipts');
            $table->string('status', 12)->default('submitted');                   // submitted | approved | rejected
            $table->text('reason');
            $table->foreignId('old_supplier_id')->nullable()->constrained('suppliers');   // sửa NCC (phiếu không theo yêu cầu nhập)
            $table->foreignId('new_supplier_id')->nullable()->constrained('suppliers');
            $table->foreignId('created_by')->constrained('users');
            $table->foreignId('decided_by')->nullable()->constrained('users');
            $table->timestamp('decided_at')->nullable();
            $table->string('reject_reason', 255)->nullable();
            $table->timestamps();
            $table->unsignedBigInteger('pending_key')->nullable()->storedAs("IF(status = 'submitted', goods_receipt_id, NULL)");

            $table->unique('pending_key', 'uq_ra_pending');            // mỗi phiếu nhập tối đa 1 phiếu điều chỉnh chờ duyệt
            $table->index(['status', 'id']);
        });
        DbCheck::addMany('receipt_adjustments', [
            'chk_ra_status' => DbCheck::in('status', ['submitted', 'approved', 'rejected']),
            'chk_ra_decided' => "(status = 'submitted') = (decided_by IS NULL AND decided_at IS NULL)",
            'chk_ra_four_eyes' => 'decided_by IS NULL OR decided_by <> created_by',          // người lập không tự duyệt
            'chk_ra_supplier' => '(old_supplier_id IS NULL) = (new_supplier_id IS NULL) AND (new_supplier_id IS NULL OR new_supplier_id <> old_supplier_id)',
        ]);

        Schema::create('receipt_adjustment_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('receipt_adjustment_id')->constrained('receipt_adjustments');
            $table->foreignId('goods_receipt_item_id')->constrained('goods_receipt_items');
            $table->foreignId('plant_id')->constrained('plants');
            $table->string('kind', 10);                                           // return | excess | price
            $table->foreignId('plant_unit_id')->nullable()->constrained('plant_units');
            $table->unsignedBigInteger('old_unit_cost');                         // giá nhập của dòng lúc lập phiếu
            $table->unsignedBigInteger('new_unit_cost')->nullable();             // sửa giá: giá đúng
            $table->unsignedInteger('applied_qty')->nullable();                  // khi duyệt: số chậu được tính lại / bớt
            $table->unsignedBigInteger('avg_cost_before')->nullable();           // khi duyệt: giá vốn bình quân của cây trước / sau
            $table->unsignedBigInteger('avg_cost_after')->nullable();
            $table->string('note', 255)->nullable();
            $table->timestamps();

            $table->unique(['receipt_adjustment_id', 'plant_unit_id'], 'uq_rai_unit');      // 1 chậu tối đa 1 dòng / phiếu
        });
        DbCheck::addMany('receipt_adjustment_items', [
            'chk_rai_kind' => DbCheck::in('kind', ['return', 'excess', 'price']),
            'chk_rai_unit' => "(kind = 'price') = (plant_unit_id IS NULL)",
            'chk_rai_price' => "(kind = 'price') = (new_unit_cost IS NOT NULL) AND (new_unit_cost IS NULL OR (new_unit_cost > 0 AND new_unit_cost <> old_unit_cost))",
        ]);

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->foreignId('receipt_adjustment_item_id')->nullable()->after('defect_report_item_id')->constrained('receipt_adjustment_items');
        });
        $this->ledgerChecks([...self::SM_TYPES, 'supplier_return', 'receipt_correction'], true);
        DbCheck::add('stock_movements', 'chk_sm_radj_ref', "receipt_adjustment_item_id IS NULL OR type IN ('supplier_return','receipt_correction')");

        DB::statement('ALTER TABLE `plant_units` DROP CHECK `chk_pu_status`, ADD CONSTRAINT `chk_pu_status` CHECK ('
            .DbCheck::in('status', [...self::PU_STATUSES, 'to_supplier', 'void']).')');
        DB::statement('ALTER TABLE `plant_unit_events` DROP CHECK `chk_pue_type`, ADD CONSTRAINT `chk_pue_type` CHECK ('
            .DbCheck::in('type', [...self::PUE_TYPES, 'to_supplier', 'voided']).')');
    }

    public function down(): void
    {
        if (DB::table('stock_movements')->whereNotNull('receipt_adjustment_item_id')->exists()
            || DB::table('plant_units')->whereIn('status', ['to_supplier', 'void'])->exists()) {
            throw new RuntimeException('Đã có phiếu điều chỉnh nhập được duyệt (bút toán / chậu trạng thái mới): không quay lui được mà không mất lịch sử kho.');
        }
        DB::statement('ALTER TABLE `plant_unit_events` DROP CHECK `chk_pue_type`, ADD CONSTRAINT `chk_pue_type` CHECK ('.DbCheck::in('type', self::PUE_TYPES).')');
        DB::statement('ALTER TABLE `plant_units` DROP CHECK `chk_pu_status`, ADD CONSTRAINT `chk_pu_status` CHECK ('.DbCheck::in('status', self::PU_STATUSES).')');

        DB::statement('ALTER TABLE `stock_movements` DROP CHECK `chk_sm_radj_ref`');
        $this->ledgerChecks(self::SM_TYPES, false);
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('receipt_adjustment_item_id');
        });
        Schema::dropIfExists('receipt_adjustment_items');
        Schema::dropIfExists('receipt_adjustments');

        DB::statement('ALTER TABLE `goods_receipt_items` DROP CHECK `chk_gri_corrected`');
        Schema::table('goods_receipt_items', function (Blueprint $table) {
            $table->dropColumn('quantity_corrected');
        });
    }

    /**
     * Định nghĩa lại 3 CHECK của sổ kho (một câu ALTER). $withAdjustments: thêm 2 loại bút toán trả NCC / bớt nhập thừa.
     *
     * @param  list<string>  $types
     */
    private function ledgerChecks(array $types, bool $withAdjustments): void
    {
        $out = $withAdjustments ? "'sale','damage','supplier_return','receipt_correction'" : "'sale','damage'";
        $sign = "(type IN ({$out}) AND quantity < 0)"
            ." OR (type IN ('opening','sale_cancel','sale_return','purchase_receipt') AND quantity > 0)"
            ." OR (type = 'adjustment' AND quantity <> 0)";
        $ref = "(type IN ('sale','sale_cancel','sale_return') AND order_item_id IS NOT NULL AND goods_receipt_item_id IS NULL)"
            ." OR (type = 'purchase_receipt' AND goods_receipt_item_id IS NOT NULL AND order_item_id IS NULL)"
            ." OR (type IN ('opening','adjustment') AND order_item_id IS NULL AND goods_receipt_item_id IS NULL)"
            ." OR (type = 'damage' AND goods_receipt_item_id IS NULL)";
        if ($withAdjustments) {
            $ref .= " OR (type IN ('supplier_return','receipt_correction') AND receipt_adjustment_item_id IS NOT NULL"
                .' AND order_item_id IS NULL AND goods_receipt_item_id IS NULL)';
        }
        DB::statement('ALTER TABLE `stock_movements` DROP CHECK `chk_sm_type`, DROP CHECK `chk_sm_sign`, DROP CHECK `chk_sm_ref`, '
            .'ADD CONSTRAINT `chk_sm_type` CHECK ('.DbCheck::in('type', $types).'), '
            ."ADD CONSTRAINT `chk_sm_sign` CHECK ({$sign}), "
            ."ADD CONSTRAINT `chk_sm_ref` CHECK ({$ref})");
    }
};
