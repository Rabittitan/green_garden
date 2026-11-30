<?php

use App\Support\DbCheck;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Đánh dấu chậu đã in tem (chủ shop duyệt 30/11/2026, "làm hết 1–7"). CHỈ THÊM 1 cột:
 * plant_units.label_printed_at = lúc nhân viên bấm "Đã in xong" trên trang in tem. NULL = chưa in (hoặc phát mã trước ngày có cột này:
 * shop kiểm rồi bấm "Đã in xong" cho lô đó). Chậu chưa có tem thì không quét giao / kiểm kê được, nên cần biết chậu nào còn sót.
 */
return new class extends Migration
{
    public function up(): void
    {
        DbCheck::assertSupportedEngine();

        Schema::table('plant_units', function (Blueprint $table) {
            $table->timestamp('label_printed_at')->nullable()->after('status_changed_at');
        });
    }

    public function down(): void
    {
        Schema::table('plant_units', function (Blueprint $table) {
            $table->dropColumn('label_printed_at');
        });
    }
};
