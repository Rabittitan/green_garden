<?php

use App\Support\DbCheck;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Thông báo cho nhân viên (chủ shop duyệt 01/12/2026, "Giao việc + báo tự động"). CHỈ THÊM 2 bảng, không đụng bảng cũ:
 *  - staff_notices: một lần quản trị viên giao việc (kind = assignment: ra lệnh kiểm kê, yêu cầu tạo flash sale...) hoặc một
 *    thông báo hệ thống tự gửi (kind = auto: chứng từ của nhân viên được duyệt / từ chối). url = đường dẫn tương đối trong khu
 *    quản trị để mở đúng chỗ cần làm.
 *  - staff_notice_recipients: từng người nhận, đã xem lúc nào, đã xong lúc nào (chỉ việc được giao mới có "đã xong").
 */
return new class extends Migration
{
    public function up(): void
    {
        DbCheck::assertSupportedEngine();

        Schema::create('staff_notices', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 12);                                   // assignment | auto
            $table->string('category', 20);                               // App\Models\StaffNotice::CATEGORIES
            $table->string('title', 150);
            $table->text('body')->nullable();
            $table->string('url', 500)->nullable();                       // tương đối, bắt đầu bằng /admin
            $table->string('audience', 12);                               // user | staff | warehouse | all (ai được giao lúc gửi)
            $table->timestamp('due_at')->nullable();                      // hạn chót (chỉ việc được giao)
            $table->foreignId('sender_id')->nullable()->constrained('users');   // NULL = hệ thống
            $table->timestamps();

            $table->index(['kind', 'id']);
        });
        DbCheck::addMany('staff_notices', [
            'chk_sn_kind' => DbCheck::in('kind', ['assignment', 'auto']),
            'chk_sn_category' => DbCheck::in('category', ['stock_count', 'flash_sale', 'purchase', 'receipt', 'defect', 'adjustment', 'catalog', 'order', 'other']),
            'chk_sn_audience' => DbCheck::in('audience', ['user', 'staff', 'warehouse', 'all']),
            'chk_sn_assignment' => "kind = 'assignment' OR (due_at IS NULL AND audience = 'user')",   // báo tự động: 1 người, không hạn
            'chk_sn_url' => "url IS NULL OR url LIKE '/admin%'",
        ]);

        Schema::create('staff_notice_recipients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('staff_notice_id')->constrained('staff_notices')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users');
            $table->timestamp('read_at')->nullable();
            $table->timestamp('done_at')->nullable();
            $table->timestamps();

            $table->unique(['staff_notice_id', 'user_id'], 'uq_snr_notice_user');
            $table->index(['user_id', 'read_at'], 'idx_snr_user_read');
        });
        DbCheck::add('staff_notice_recipients', 'chk_snr_done_read', 'done_at IS NULL OR read_at IS NOT NULL');   // đã xong thì đã xem
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_notice_recipients');
        Schema::dropIfExists('staff_notices');
    }
};
