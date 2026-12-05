<?php

use App\Http\Controllers\AddressController;
use App\Http\Controllers\Admin\ArticleController as AdminArticleController;
use App\Http\Controllers\Admin\AssignmentController as AdminAssignmentController;
use App\Http\Controllers\Admin\BankTransferController as AdminBankTransferController;
use App\Http\Controllers\Admin\CommentController as AdminCommentController;
use App\Http\Controllers\Admin\ContactChannelController as AdminContactChannelController;
use App\Http\Controllers\Admin\CouponController as AdminCouponController;
use App\Http\Controllers\Admin\CouponGiftRuleController as AdminCouponGiftRuleController;
use App\Http\Controllers\Admin\CustomerController as AdminCustomerController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\DefectReportController as AdminDefectReportController;
use App\Http\Controllers\Admin\FlashSaleController as AdminFlashSaleController;
use App\Http\Controllers\Admin\GoodsReceiptController as AdminGoodsReceiptController;
use App\Http\Controllers\Admin\HomeSlideController as AdminHomeSlideController;
use App\Http\Controllers\Admin\InventoryController as AdminInventoryController;
use App\Http\Controllers\Admin\NoticeController as AdminNoticeController;
use App\Http\Controllers\Admin\OrderController as AdminOrderController;
use App\Http\Controllers\Admin\PlantController as AdminPlantController;
use App\Http\Controllers\Admin\PlantUnitController as AdminPlantUnitController;
use App\Http\Controllers\Admin\PurchaseRequestController as AdminPurchaseRequestController;
use App\Http\Controllers\Admin\ReceiptAdjustmentController as AdminReceiptAdjustmentController;
use App\Http\Controllers\Admin\ReviewController as AdminReviewController;
use App\Http\Controllers\Admin\SearchController as AdminSearchController;
use App\Http\Controllers\Admin\ShippingZoneController as AdminShippingZoneController;
use App\Http\Controllers\Admin\StaffController as AdminStaffController;
use App\Http\Controllers\Admin\StockCountController as AdminStockCountController;
use App\Http\Controllers\Admin\SupplierController as AdminSupplierController;
use App\Http\Controllers\Admin\TierController as AdminTierController;
use App\Http\Controllers\Admin\WorkQueueController as AdminWorkQueueController;
use App\Http\Controllers\ArticleController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CartController;
use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\CommentController;
use App\Http\Controllers\CouponWalletController;
use App\Http\Controllers\EmailVerificationController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\MembershipController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\PasswordResetController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\PlantController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ReviewController;
use App\Http\Controllers\SitemapController;
use Illuminate\Support\Facades\Route;

// ===== KHÁCH VÃNG LAI =====
Route::get('/', [HomeController::class, 'index'])->name('home');
Route::get('/sitemap.xml', [SitemapController::class, 'index'])->name('sitemap');
Route::get('/cay-canh', [PlantController::class, 'index'])->name('plants.index');
Route::get('/cay-canh/goi-y', [PlantController::class, 'suggest'])->name('plants.suggest')->middleware('throttle:90,1');   // gợi ý khi đang gõ
Route::get('/cay-canh/{id}', [PlantController::class, 'show'])->name('plants.show');
Route::get('/tin-tuc', [ArticleController::class, 'index'])->name('news.index');
Route::get('/tin-tuc/{id}', [ArticleController::class, 'show'])->name('news.show');

// ===== GIỎ HÀNG (session, không cần đăng nhập) =====
Route::get('/gio-hang', [CartController::class, 'index'])->name('cart.index');
Route::post('/gio-hang/them/{id}', [CartController::class, 'add'])->whereNumber('id')->name('cart.add');
Route::post('/gio-hang/cap-nhat/{id}', [CartController::class, 'update'])->whereNumber('id')->name('cart.update');
Route::post('/gio-hang/xoa/{id}', [CartController::class, 'remove'])->whereNumber('id')->name('cart.remove');

// ===== CỔNG THANH TOÁN =====
// IPN: VNPay gọi server -> server. Không đăng nhập, không CSRF (GET). Nơi DUY NHẤT ghi nhận tiền.
Route::get('/thanh-toan/vnpay/ipn', [PaymentController::class, 'vnpayIpn'])->name('payment.vnpay.ipn')->middleware('throttle:180,1');
// Cổng giả lập cho dev (PAYMENT_GATEWAY=fake), tự trả 404 khi dùng VNPay thật
Route::get('/thanh-toan/gia-lap', [PaymentController::class, 'fakeShow'])->name('payment.fake.show');
Route::post('/thanh-toan/gia-lap', [PaymentController::class, 'fakeSubmit'])->name('payment.fake.submit');

// ===== ĐĂNG NHẬP / ĐĂNG KÝ =====
Route::middleware('guest')->group(function () {
    Route::get('/dang-nhap', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/dang-nhap', [AuthController::class, 'login'])->name('login.post')->middleware('throttle:login');
    Route::get('/dang-ky', [AuthController::class, 'showRegister'])->name('register');
    Route::post('/dang-ky', [AuthController::class, 'register'])->name('register.post')->middleware('throttle:5,1');
    // Quên mật khẩu (tên route theo chuẩn Laravel: mail đặt lại dùng route('password.reset'))
    Route::get('/quen-mat-khau', [PasswordResetController::class, 'request'])->name('password.request');
    Route::post('/quen-mat-khau', [PasswordResetController::class, 'email'])->name('password.email')->middleware('throttle:5,1');
    Route::get('/dat-lai-mat-khau/{token}', [PasswordResetController::class, 'showReset'])->name('password.reset');
    Route::post('/dat-lai-mat-khau', [PasswordResetController::class, 'reset'])->name('password.update')->middleware('throttle:5,1');
});
Route::post('/dang-xuat', [AuthController::class, 'logout'])->name('logout')->middleware('auth');

// ===== XÁC THỰC EMAIL =====
Route::middleware('auth')->group(function () {
    Route::get('/email/xac-thuc', [EmailVerificationController::class, 'notice'])->name('verification.notice');
    Route::get('/email/xac-thuc/{id}/{hash}', [EmailVerificationController::class, 'verify'])
        ->middleware(['signed', 'throttle:6,1'])->name('verification.verify');
    Route::post('/email/gui-lai', [EmailVerificationController::class, 'resend'])
        ->middleware('throttle:3,1')->name('verification.send');
});

// ===== TÀI KHOẢN + ĐƠN HÀNG CỦA TÔI (đăng nhập; chưa xác thực email vẫn xem được) =====
Route::middleware('auth')->group(function () {
    Route::get('/tai-khoan', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::put('/tai-khoan', [ProfileController::class, 'update'])->name('profile.update');
    Route::put('/tai-khoan/mat-khau', [ProfileController::class, 'updatePassword'])->name('profile.password');
    Route::get('/tai-khoan/hang-thanh-vien', [MembershipController::class, 'show'])->name('account.membership');
    Route::get('/tai-khoan/ma-giam-gia', [CouponWalletController::class, 'index'])->name('account.coupons');

    Route::get('/tai-khoan/dia-chi', [AddressController::class, 'index'])->name('addresses.index');
    Route::post('/tai-khoan/dia-chi', [AddressController::class, 'store'])->name('addresses.store');
    Route::put('/tai-khoan/dia-chi/{address}', [AddressController::class, 'update'])->name('addresses.update');
    Route::post('/tai-khoan/dia-chi/{address}/mac-dinh', [AddressController::class, 'makeDefault'])->name('addresses.default');
    Route::delete('/tai-khoan/dia-chi/{address}', [AddressController::class, 'destroy'])->name('addresses.destroy');

    Route::get('/don-hang', [OrderController::class, 'index'])->name('orders.index');
    // Tự cập nhật trạng thái không cần tải lại trang (01/12): JSON chỉ đọc, js/live-status.js hỏi mỗi 20 giây
    Route::get('/don-hang/cap-nhat', [OrderController::class, 'liveList'])->name('orders.live-list')->middleware('throttle:120,1');
    Route::get('/don-hang/{order:code}/trang-thai', [OrderController::class, 'live'])->name('orders.live')->middleware('throttle:120,1');
    Route::get('/don-hang/{order:code}', [OrderController::class, 'show'])->name('orders.show');
    Route::post('/don-hang/{order:code}/thanh-toan', [OrderController::class, 'pay'])->name('orders.pay')->middleware('throttle:20,1');
    Route::post('/don-hang/{order:code}/huy', [OrderController::class, 'cancel'])->name('orders.cancel');
    Route::post('/don-hang/{order:code}/tra-hang', [OrderController::class, 'requestReturn'])->name('orders.return');
    Route::post('/don-hang/{order:code}/ghi-chu', [OrderController::class, 'updateNote'])->name('orders.note');
    Route::get('/don-hang/{order:code}/hoa-don', [OrderController::class, 'invoice'])->name('orders.invoice');

    // Trình duyệt quay về từ VNPay: chỉ hiển thị
    Route::get('/thanh-toan/vnpay/ket-qua', [PaymentController::class, 'vnpayReturn'])->name('payment.vnpay.return');
});

// ===== ĐÁNH GIÁ + HỎI ĐÁP (đăng nhập; chống spam bằng throttle) =====
Route::middleware(['auth', 'throttle:20,1'])->group(function () {
    Route::post('/cay-canh/{id}/danh-gia', [ReviewController::class, 'store'])->whereNumber('id')->name('reviews.store');
    Route::delete('/danh-gia/{review}', [ReviewController::class, 'destroy'])->name('reviews.destroy');
    Route::post('/danh-gia/{review}/huu-ich', [ReviewController::class, 'vote'])->name('reviews.vote');
    Route::post('/cay-canh/{id}/hoi-dap', [CommentController::class, 'storeForPlant'])->whereNumber('id')->name('comments.plant');
    Route::post('/tin-tuc/{id}/binh-luan', [CommentController::class, 'storeForArticle'])->whereNumber('id')->name('comments.article');
    Route::delete('/binh-luan/{comment}', [CommentController::class, 'destroy'])->name('comments.destroy');
});

// ===== ĐẶT HÀNG: đăng nhập + đã xác thực email =====
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/dat-hang', [CheckoutController::class, 'form'])->name('checkout.form');
    Route::get('/dat-hang/phi-ship', [CheckoutController::class, 'shippingQuote'])->name('checkout.shipping-quote')->middleware('throttle:60,1');
    Route::post('/dat-hang/ap-ma', [CheckoutController::class, 'applyCoupon'])->name('checkout.coupon.apply')->middleware('throttle:20,1');
    Route::post('/dat-hang/bo-ma', [CheckoutController::class, 'removeCoupon'])->name('checkout.coupon.remove');
    Route::post('/dat-hang', [CheckoutController::class, 'store'])->name('checkout.store')->middleware('throttle:10,1');
});

// ===== QUẢN TRỊ =====
// 'admin'          : nhân viên + quản trị
// 'admin:<quyền>'  : quản trị, hoặc nhân viên được cấp nhóm quyền đó (App\Enums\StaffPermission; trang Nhân viên)
// 'admin:admin'    : chỉ quản trị (mã giảm giá, hạng, khách hàng, nhân viên, tiền: xác nhận chuyển khoản / hoàn tiền, duyệt nhập)
Route::prefix('admin')->name('admin.')->middleware(['auth', 'admin'])->group(function () {
    // Trang đầu: nhân viên không có quyền "Thống kê" được chuyển tới mục đầu tiên mình được dùng
    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
    // Việc cần làm theo vai trò / nhóm quyền (trang đầu của nhân viên, 01/12). Chỉ đọc.
    Route::get('/viec-can-lam', [AdminWorkQueueController::class, 'index'])->name('tasks');
    // Thông báo của chính mình (01/12): việc quản trị viên giao + báo tự động. Xem / JSON chỉ đọc; đã xem / đã xong là POST.
    Route::get('/thong-bao', [AdminNoticeController::class, 'index'])->name('notices.index');
    Route::get('/thong-bao/moi', [AdminNoticeController::class, 'poll'])->name('notices.poll')->middleware('throttle:120,1');
    Route::post('/thong-bao/doc-het', [AdminNoticeController::class, 'readAll'])->name('notices.read-all');
    Route::post('/thong-bao/{recipient}/mo', [AdminNoticeController::class, 'open'])->name('notices.open');
    Route::post('/thong-bao/{recipient}/xong', [AdminNoticeController::class, 'done'])->name('notices.done');
    // Ô tìm nhanh trên đầu mọi trang quản trị (01/12): đơn, cây, mã chậu, mã phiếu; kết quả lọc theo nhóm quyền của người xem. Chỉ đọc.
    Route::get('/tim-kiem', [AdminSearchController::class, 'index'])->name('search');
    Route::get('/tim-kiem/goi-y', [AdminSearchController::class, 'suggest'])->name('search.suggest')->middleware('throttle:120,1');

    // Từng chậu: kiểm tra mã khi quét (giao hàng, báo lỗi, kiểm kê, điều chỉnh nhập) + in tem (phiếu nhập, kho).
    Route::get('/units/check', [AdminPlantUnitController::class, 'check'])
        ->middleware(['admin:fulfillment,inventory,purchasing', 'throttle:120,1'])->name('units.check');
    Route::middleware('admin:inventory,purchasing')->group(function () {
        Route::get('/units/labels', [AdminPlantUnitController::class, 'labels'])->name('units.labels');
        Route::post('/units/labels/printed', [AdminPlantUnitController::class, 'markPrinted'])->name('units.labels-printed');
    });

    // Cây cảnh (01/12): nhân viên nhóm Cây cảnh xem + sửa thông tin mô tả; thêm / xóa cây (và giá, phí ship, bật tắt bán) chỉ quản trị viên
    Route::middleware('admin:catalog')->group(function () {
        Route::resource('plants', AdminPlantController::class)->only(['index', 'edit', 'update']);
    });
    Route::middleware('admin:admin')->group(function () {
        Route::resource('plants', AdminPlantController::class)->only(['create', 'store', 'destroy']);
    });

    // Đơn hàng (tách vai trò 30/11): NV bán hàng xác nhận / hủy / ghi nhận khách trả hàng; NV kho đóng gói, giao, nhận hàng hoàn.
    // Cả hai xem được danh sách, chi tiết, hóa đơn (kho in hóa đơn kèm hàng).
    Route::middleware('admin:orders,fulfillment')->group(function () {
        Route::get('/orders', [AdminOrderController::class, 'index'])->name('orders.index');
        Route::get('/orders/cap-nhat', [AdminOrderController::class, 'liveList'])->name('orders.live-list')->middleware('throttle:120,1');
        Route::get('/orders/{order}/trang-thai', [AdminOrderController::class, 'live'])->name('orders.live')->middleware('throttle:120,1');
        Route::get('/orders/{order}', [AdminOrderController::class, 'show'])->name('orders.show');
        Route::get('/orders/{order}/invoice', [AdminOrderController::class, 'invoice'])->name('orders.invoice');
    });
    Route::middleware('admin:orders')->group(function () {
        Route::post('/orders/{order}/confirm', [AdminOrderController::class, 'confirm'])->name('orders.confirm');
        Route::post('/orders/{order}/cancel', [AdminOrderController::class, 'cancel'])->name('orders.cancel');
        Route::post('/orders/{order}/returning', [AdminOrderController::class, 'returning'])->name('orders.returning');
        Route::post('/orders/{order}/cancel-return', [AdminOrderController::class, 'cancelReturn'])->name('orders.cancel-return');
        // NV bán hàng tặng mã cho khách của đơn (có hạn mức, 30/11)
        Route::post('/orders/{order}/gift', [AdminCouponGiftRuleController::class, 'giftFromOrder'])->name('orders.gift');
    });
    Route::middleware('admin:fulfillment')->group(function () {
        Route::post('/orders/{order}/ship', [AdminOrderController::class, 'ship'])->name('orders.ship');
        Route::post('/orders/{order}/complete', [AdminOrderController::class, 'complete'])->name('orders.complete');
        Route::post('/orders/{order}/receive-return', [AdminOrderController::class, 'receiveReturn'])->name('orders.receive-return');
    });

    Route::middleware('admin:inventory')->group(function () {
        Route::get('/inventory', [AdminInventoryController::class, 'index'])->name('inventory.index');
        Route::get('/inventory/goi-y', [AdminInventoryController::class, 'suggest'])->name('inventory.suggest')->middleware('throttle:120,1');   // gợi ý khi gõ ô tìm
        Route::get('/inventory/{plant}', [AdminInventoryController::class, 'show'])->name('inventory.show');
        Route::get('/units', [AdminPlantUnitController::class, 'index'])->name('units.index');
        // Phiếu báo hàng lỗi: nhân viên lập (quét chậu lỗi), quản trị viên duyệt ở nhóm admin:admin bên dưới
        Route::resource('defect-reports', AdminDefectReportController::class)->only(['index', 'create', 'store', 'show'])->parameters(['defect-reports' => 'defectReport']);
        // Phiếu kiểm kê: NV kho lập, quét, ghi chú, hủy; chốt ở nhóm admin:admin bên dưới
        Route::resource('stock-counts', AdminStockCountController::class)->only(['index', 'store', 'show', 'update'])->parameters(['stock-counts' => 'stockCount']);
        Route::post('/stock-counts/{stockCount}/cancel', [AdminStockCountController::class, 'cancel'])->name('stock-counts.cancel');
        Route::post('/stock-counts/{stockCount}/scan', [AdminStockCountController::class, 'scan'])->name('stock-counts.scan');
    });

    // Đánh giá + hỏi đáp (gỡ đánh giá thống nhất qua "Từ chối" kèm lý do; không xóa mềm để tránh khách tự đăng đè không qua duyệt)
    Route::middleware('admin:reviews')->group(function () {
        Route::get('/reviews', [AdminReviewController::class, 'index'])->name('reviews.index');
        Route::post('/reviews/{review}/moderate', [AdminReviewController::class, 'moderate'])->name('reviews.moderate');
        Route::post('/reviews/{review}/reply', [AdminReviewController::class, 'reply'])->name('reviews.reply');
        Route::get('/comments', [AdminCommentController::class, 'index'])->name('comments.index');
        Route::post('/comments/{comment}/reply', [AdminCommentController::class, 'reply'])->name('comments.reply');
        Route::post('/comments/{comment}/toggle', [AdminCommentController::class, 'toggle'])->name('comments.toggle');
    });

    // Tin tức (ảnh bìa / ảnh trong bài) + slide ảnh đầu trang chủ
    Route::middleware('admin:content')->group(function () {
        Route::post('/articles/images', [AdminArticleController::class, 'uploadImage'])->name('articles.images');
        Route::post('/articles/preview', [AdminArticleController::class, 'preview'])->name('articles.preview');
        Route::resource('articles', AdminArticleController::class);
        Route::resource('slides', AdminHomeSlideController::class)->except(['show']);
        Route::get('/contact-channels', [AdminContactChannelController::class, 'index'])->name('contact-channels.index');
        Route::put('/contact-channels', [AdminContactChannelController::class, 'update'])->name('contact-channels.update');
    });

    // Flash sale: nhân viên tạo / sửa / gửi duyệt / hủy đợt chưa duyệt (duyệt, từ chối: nhóm admin:admin bên dưới)
    Route::middleware('admin:flash_sales')->group(function () {
        Route::resource('flash-sales', AdminFlashSaleController::class)->except(['destroy'])->parameters(['flash-sales' => 'flashSale']);
        Route::post('/flash-sales/{flashSale}/submit', [AdminFlashSaleController::class, 'submit'])->name('flash-sales.submit');
        Route::post('/flash-sales/{flashSale}/cancel', [AdminFlashSaleController::class, 'cancel'])->name('flash-sales.cancel');
    });

    // Nhập hàng: nhân viên lập yêu cầu / phiếu nhập, nhập kho (duyệt yêu cầu: nhóm admin:admin bên dưới)
    Route::middleware('admin:purchasing')->group(function () {
        Route::resource('suppliers', AdminSupplierController::class)->only(['index', 'store', 'edit', 'update']);
        Route::post('/purchase-requests/from-low-stock', [AdminPurchaseRequestController::class, 'fromLowStock'])->name('purchase-requests.from-low-stock');
        Route::resource('purchase-requests', AdminPurchaseRequestController::class)->except(['destroy']);
        Route::post('/purchase-requests/{purchase_request}/transition', [AdminPurchaseRequestController::class, 'transition'])->name('purchase-requests.transition');
        Route::post('/purchase-requests/{purchase_request}/order', [AdminPurchaseRequestController::class, 'order'])->name('purchase-requests.order');
        Route::resource('goods-receipts', AdminGoodsReceiptController::class)->only(['index', 'create', 'store', 'show']);
        Route::post('/goods-receipts/{goods_receipt}/complete', [AdminGoodsReceiptController::class, 'complete'])->name('goods-receipts.complete');
        Route::post('/goods-receipts/{goods_receipt}/cancel', [AdminGoodsReceiptController::class, 'cancel'])->name('goods-receipts.cancel');
        // Phiếu điều chỉnh nhập / trả NCC: nhân viên lập từ phiếu nhập đã nhập kho (duyệt / từ chối: nhóm admin:admin bên dưới)
        Route::get('/receipt-adjustments', [AdminReceiptAdjustmentController::class, 'index'])->name('receipt-adjustments.index');
        Route::get('/goods-receipts/{goods_receipt}/adjustments/create', [AdminReceiptAdjustmentController::class, 'create'])->name('receipt-adjustments.create');
        Route::post('/goods-receipts/{goods_receipt}/adjustments', [AdminReceiptAdjustmentController::class, 'store'])->name('receipt-adjustments.store');
        Route::get('/receipt-adjustments/{receiptAdjustment}', [AdminReceiptAdjustmentController::class, 'show'])->name('receipt-adjustments.show');
    });

    // Báo cáo hàng lỗi (số lượng + giá trị thiệt hại): nhóm Thống kê hoặc Kho
    Route::get('/defects/report', [AdminDefectReportController::class, 'report'])->middleware('admin:reports,inventory')->name('defects.report');

    Route::middleware('admin:admin')->group(function () {
        // Giao việc cho nhân viên (01/12): ra lệnh kiểm kê, yêu cầu tạo flash sale... + theo dõi đã xem / đã xong
        Route::get('/giao-viec', [AdminAssignmentController::class, 'index'])->name('assignments.index');
        Route::post('/giao-viec', [AdminAssignmentController::class, 'store'])->name('assignments.store');
        Route::get('/giao-viec/{notice}', [AdminAssignmentController::class, 'show'])->name('assignments.show');
        Route::post('/inventory/thresholds', [AdminInventoryController::class, 'thresholds'])->name('inventory.thresholds');   // ngưỡng nhập thêm
        Route::post('/defect-reports/{defectReport}/approve', [AdminDefectReportController::class, 'approve'])->name('defect-reports.approve');
        Route::post('/defect-reports/{defectReport}/reject', [AdminDefectReportController::class, 'reject'])->name('defect-reports.reject');
        Route::post('/receipt-adjustments/{receiptAdjustment}/approve', [AdminReceiptAdjustmentController::class, 'approve'])->name('receipt-adjustments.approve');
        Route::post('/receipt-adjustments/{receiptAdjustment}/reject', [AdminReceiptAdjustmentController::class, 'reject'])->name('receipt-adjustments.reject');
        // Phiếu kiểm kê: NV kho lập + quét (nhóm admin:inventory ở trên), CHỈ quản trị viên chốt (01/12: shop chỉ có 1 quản trị viên)
        Route::put('/stock-counts/{stockCount}/complete', [AdminStockCountController::class, 'complete'])->name('stock-counts.complete');
        Route::post('/purchase-requests/{purchase_request}/approve', [AdminPurchaseRequestController::class, 'approve'])->name('purchase-requests.approve');
        Route::post('/purchase-requests/{purchase_request}/reject', [AdminPurchaseRequestController::class, 'reject'])->name('purchase-requests.reject');
        Route::post('/orders/{order}/confirm-transfer', [AdminOrderController::class, 'confirmTransfer'])->name('orders.confirm-transfer');
        Route::post('/orders/{order}/refunds', [AdminOrderController::class, 'requestRefund'])->name('orders.refunds.store');
        Route::post('/payments/{payment}/confirm-refund', [AdminOrderController::class, 'confirmRefund'])->name('payments.confirm-refund');

        Route::resource('coupons', AdminCouponController::class)->withTrashed(['show']);
        Route::post('/coupons/{coupon}/toggle', [AdminCouponController::class, 'toggle'])->name('coupons.toggle');
        // Quà tặng khi mua: luật tặng mã tự động + tặng tay cho 1 khách
        Route::resource('coupon-gifts', AdminCouponGiftRuleController::class)->only(['index', 'create', 'store', 'edit', 'update'])->parameters(['coupon-gifts' => 'rule']);
        Route::post('/customers/{user}/gift', [AdminCouponGiftRuleController::class, 'giftToCustomer'])->name('customers.gift');
        Route::get('/customers', [AdminCustomerController::class, 'index'])->name('customers.index');
        Route::get('/customers/{user}', [AdminCustomerController::class, 'show'])->name('customers.show');
        Route::post('/customers/{user}/tier', [AdminCustomerController::class, 'setTier'])->name('customers.tier');
        Route::post('/customers/{user}/toggle-active', [AdminCustomerController::class, 'toggleActive'])->name('customers.toggle');
        // Phí vận chuyển theo vùng + cân nặng
        Route::resource('shipping-zones', AdminShippingZoneController::class)->except(['show'])->parameters(['shipping-zones' => 'shippingZone']);
        Route::get('/tiers', [AdminTierController::class, 'index'])->name('tiers.index');
        Route::put('/tiers', [AdminTierController::class, 'update'])->name('tiers.update');
        Route::get('/bank-transfer', [AdminBankTransferController::class, 'index'])->name('bank-transfer.index');
        Route::put('/bank-transfer', [AdminBankTransferController::class, 'update'])->name('bank-transfer.update');

        Route::post('/flash-sales/{flashSale}/approve', [AdminFlashSaleController::class, 'approve'])->name('flash-sales.approve');
        Route::post('/flash-sales/{flashSale}/reject', [AdminFlashSaleController::class, 'reject'])->name('flash-sales.reject');

        // Nhân viên: tạo tài khoản, cấp nhóm quyền, khóa / mở, đặt lại mật khẩu
        Route::resource('staff', AdminStaffController::class)->except(['show', 'destroy'])->parameters(['staff' => 'staff']);
    });
});
