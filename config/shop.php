<?php

/*
 * Tham số nghiệp vụ của GreenGarden Shop. Đổi chính sách ở đây, không sửa code.
 */
return [

    // Múi giờ HIỂN THỊ và cắt ngày báo cáo. DB vẫn lưu theo APP timezone (UTC) để không lệch dữ liệu cũ.
    'display_timezone' => 'Asia/Ho_Chi_Minh',

    'order_code_prefix' => 'GL',

    // Proxy tin cậy (nginx/Cloudflare/load balancer) để lấy đúng IP khách + nhận ra HTTPS.
    // VD: "10.0.0.0/8,172.16.0.0/12" hoặc "*" (chỉ khi app KHÔNG nhận kết nối trực tiếp từ internet). Trống = không tin proxy nào.
    'trusted_proxies' => env('TRUSTED_PROXIES'),

    'shipping' => [
        // Phí ship mặc định điền sẵn cho cây mới (sửa ở form từng cây): phí gốc + cộng thêm mỗi cây còn lại trong đơn
        'default_base_fee' => 30000,
        'default_extra_fee' => 5000,
        // Phí sau khi nhân hệ số % của vùng được làm tròn LÊN tới bội số này (đồng)
        'round_to' => 1000,
        // Miễn phí ship khi (tiền hàng sau giảm) >= ngưỡng. Hạng thành viên có thể có ngưỡng riêng thấp hơn.
        'free_min_order' => (int) env('SHOP_FREE_SHIPPING_MIN', 500000),
    ],

    'payment' => [
        // Giữ hàng chờ thanh toán (phút)
        'hold_minutes' => [
            'vnpay' => 15,
            'bank_transfer' => 24 * 60,
        ],
        // Chờ thêm sau hạn trước khi hủy, phòng IPN đến chậm vài giây
        'expire_grace_minutes' => 2,
        // Đơn chuyển khoản chưa được quản trị viên xác nhận: email nhắc 1 lần khi còn chừng này phút trước giờ tự hủy (01/12)
        'bank_transfer_remind_before_minutes' => 180,
        // Mỗi khách giữ tối đa bao nhiêu đơn chờ thanh toán cùng lúc (chống giữ hết hàng)
        'max_pending_orders_per_user' => 3,
        // Cổng VNPay: 'fake' (dev, tự giả lập) | 'vnpay' (sandbox/thật)
        'gateway' => env('PAYMENT_GATEWAY', 'fake'),
    ],

    'vnpay' => [
        'tmn_code' => env('VNPAY_TMN_CODE'),
        'hash_secret' => env('VNPAY_HASH_SECRET'),
        'url' => env('VNPAY_URL', 'https://sandbox.vnpayment.vn/paymentv2/vpcpay.html'),
        'version' => '2.1.0',
    ],

    'bank_transfer' => [
        'bank_name' => env('SHOP_BANK_NAME', 'Vietcombank'),
        'account_no' => env('SHOP_BANK_ACCOUNT_NO', ''),
        'account_name' => env('SHOP_BANK_ACCOUNT_NAME', 'GREENGARDEN SHOP'),
        // Mã ngân hàng NAPAS (BIN 6 số) của tài khoản trên, để trang đơn hiện mã QR VietQR (02/12). Để trống = không hiện QR,
        // chỉ hiện thông tin chữ. Không đặt mặc định: BIN sai ngân hàng thì tiền chuyển nhầm nơi. Xem .env.example.
        'bank_bin' => env('SHOP_BANK_BIN', ''),
    ],

    // NV bán hàng tặng mã thủ công cho khách (trang đơn hàng, 30/11): có hạn mức; quản trị viên không giới hạn.
    'gifts' => [
        'staff_max_value' => 50000,       // giảm tối đa mỗi mã (mã giảm tiền: giá trị; mã giảm %: mức giảm tối đa bắt buộc)
        'staff_monthly_limit' => 20,      // số mã mỗi nhân viên được tặng trong 1 tháng (giờ Việt Nam)
        'staff_max_valid_days' => 30,     // hạn dùng dài nhất
    ],

    // Ngưỡng nhập thêm (tồn <= ngưỡng: báo "sắp hết", email nhắc mỗi sáng). Chỉ quản trị viên đặt ngưỡng (30/11);
    // cây do nhân viên thêm nhận ngưỡng mặc định này (form của quản trị viên không điền sẵn, phải tự nhập).
    'inventory' => [
        'default_reorder_point' => 5,
    ],

    // Trang chủ: mục "Sản phẩm hot" = cây bán chạy nhất trong N ngày (đơn đã đặt, chưa hủy / hoàn)
    'home' => [
        'hot_days' => 30,
        'hot_limit' => 8,
    ],

    // Thông tin người bán in trên hóa đơn bán lẻ (trang "In hóa đơn" của đơn hàng). Đây KHÔNG phải hóa đơn GTGT.
    'seller' => [
        'name' => env('SHOP_SELLER_NAME', 'GreenGarden Shop'),
        'address' => env('SHOP_SELLER_ADDRESS', ''),
        'phone' => env('SHOP_SELLER_PHONE', ''),
        'email' => env('SHOP_SELLER_EMAIL', ''),
        'tax_code' => env('SHOP_SELLER_TAX_CODE', ''),
    ],

    // Địa chỉ nhận hàng trả về (hiện trong email + trang đơn khi khách yêu cầu trả hàng)
    'return_address' => env('SHOP_RETURN_ADDRESS', 'GreenGarden Shop - 12 Nguyễn Huệ, Phường Bến Nghé, Quận 1, TP. Hồ Chí Minh - 0900 000 001'),

    // Khách được trả hàng trong N ngày sau khi nhận. Hết hạn này đơn mới được cộng vào tổng chi tiêu xét hạng.
    'return_window_days' => 7,

    // Kiểm kê: phiếu ghi thất lạc VƯỢT một trong hai mức này thì phải do quản trị viên KHÁC người tạo phiếu chốt (30/11)
    'stock_count' => [
        'self_complete_max_lost_pots' => 2,
        'self_complete_max_lost_value' => 500000,
    ],
];
