<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Quản trị') - GreenGarden Admin</title>
    @php $sri = (bool) config('shop.cdn_sri', true); @endphp
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"@if($sri) integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH" crossorigin="anonymous"@endif>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet"@if($sri) integrity="sha512-DTOQO9RWCH3ppGqcWaEA1BIZOC6xxalwEsw9c2QQeAIftl+Vegovlnee1c9QX4TctnWMn13TZye+giMm8e2LwA==" crossorigin="anonymous" referrerpolicy="no-referrer"@endif>
    {{-- Dùng chung biến màu / chữ với cửa hàng: public/css/app.css --}}
    <link href="{{ asset('css/app.css') }}?v={{ @filemtime(public_path('css/app.css')) }}" rel="stylesheet">
</head>
<body class="gg-admin">
@php
    $me = auth()->user();
    $isAdmin = $me->isAdmin();
    // [route, mẫu route để tô sáng, icon, nhãn, quyền cần có (1 nhóm hoặc danh sách: có một trong các nhóm)]. Nhân viên chỉ thấy mục được cấp quyền (trang Nhân viên);
    // nhóm "Quản trị" chỉ hiện với quản trị viên (nhân viên không thấy cả tiêu đề nhóm). Nhóm rỗng thì ẩn tiêu đề.
    $groups = [
        'Bán hàng' => [
            ['admin.dashboard', 'admin.dashboard', 'fa-chart-line', 'Thống kê', 'reports'],
            ['admin.defects.report', 'admin.defects.report', 'fa-chart-pie', 'Báo cáo hàng lỗi', ['reports', 'inventory']],
            ['admin.orders.index', 'admin.orders.*', 'fa-receipt', 'Đơn hàng', ['orders', 'fulfillment']],
            ['admin.reviews.index', 'admin.reviews.*', 'fa-star', 'Đánh giá', 'reviews'],
            ['admin.comments.index', 'admin.comments.*', 'fa-comments', 'Hỏi đáp', 'reviews'],
            ['admin.articles.index', 'admin.articles.*', 'fa-newspaper', 'Tin tức', 'content'],
            ['admin.slides.index', 'admin.slides.*', 'fa-images', 'Slide trang chủ', 'content'],
            ['admin.contact-channels.index', 'admin.contact-channels.*', 'fa-comment-dots', 'Kênh liên hệ', 'content'],
            ['admin.flash-sales.index', 'admin.flash-sales.*', 'fa-bolt', 'Flash sale', 'flash_sales'],
        ],
        'Kho & nhập hàng' => [
            ['admin.plants.index', 'admin.plants.*', 'fa-leaf', 'Cây cảnh', 'catalog'],
            ['admin.inventory.index', 'admin.inventory.*', 'fa-warehouse', 'Kho', 'inventory'],
            ['admin.units.index', 'admin.units.index', 'fa-qrcode', 'Tra cứu chậu', 'inventory'],
            ['admin.defect-reports.index', 'admin.defect-reports.*', 'fa-triangle-exclamation', 'Phiếu báo lỗi', 'inventory'],
            ['admin.stock-counts.index', 'admin.stock-counts.*', 'fa-clipboard-check', 'Phiếu kiểm kê', 'inventory'],
            ['admin.purchase-requests.index', 'admin.purchase-requests.*', 'fa-clipboard-list', 'Yêu cầu nhập', 'purchasing'],
            ['admin.goods-receipts.index', 'admin.goods-receipts.*', 'fa-truck-ramp-box', 'Phiếu nhập kho', 'purchasing'],
            ['admin.receipt-adjustments.index', 'admin.receipt-adjustments.*', 'fa-right-left', 'Điều chỉnh nhập / trả NCC', 'purchasing'],
            ['admin.suppliers.index', 'admin.suppliers.*', 'fa-handshake', 'Nhà cung cấp', 'purchasing'],
        ],
        'Quản trị' => [
            ['admin.coupons.index', 'admin.coupons.*', 'fa-ticket', 'Mã giảm giá', 'admin'],
            ['admin.customers.index', 'admin.customers.*', 'fa-users', 'Khách hàng', 'admin'],
            ['admin.tiers.index', 'admin.tiers.*', 'fa-crown', 'Hạng thành viên', 'admin'],
            ['admin.shipping-zones.index', 'admin.shipping-zones.*', 'fa-truck-fast', 'Phí vận chuyển', 'admin'],
            ['admin.bank-transfer.index', 'admin.bank-transfer.*', 'fa-qrcode', 'Thanh toán QR', 'admin'],
            ['admin.staff.index', 'admin.staff.*', 'fa-id-badge', 'Nhân viên', 'admin'],
            ['admin.assignments.index', 'admin.assignments.*', 'fa-list-check', 'Giao việc', 'admin'],
        ],
    ];
    $groups = array_filter(array_map(fn ($items) => array_values(array_filter($items,
        fn ($i) => $i[4] === 'admin' ? $isAdmin : $me->hasAnyPermission(...(array) $i[4]))), $groups));
    // Việc cần làm (01/12): quản trị viên = số việc chờ duyệt; nhân viên = số việc trong nhóm quyền của mình.
    // Chuông = thông báo chưa xem (cùng 1 câu đếm). Hai số này tự cập nhật bằng js/notices.js, không cần tải lại trang.
    $workQueue = app(\App\Services\WorkQueueService::class);
    $todoCount = $workQueue->badge($me);
    $unreadNotices = $workQueue->unreadNotices($me);
    // Ô tìm nhanh (01/12): chỉ hiện khi người xem có nhóm quyền tìm được (đơn / cây / chậu / phiếu); không chạy SQL
    $quickSearch = app(\App\Services\AdminSearchService::class);
    $searchPlaceholder = $quickSearch->scopes($me) !== [] ? $quickSearch->placeholder($me) : null;
    $searchValue = request()->routeIs('admin.search') ? \App\Support\Search::clean(request()->query('q')) : '';
@endphp
<div class="gg-admin-shell">
    {{-- ===== MENU TRÁI (điện thoại: trượt ra khi bấm nút menu) ===== --}}
    <aside class="gg-admin-sidebar" id="admin-sidebar">
        <a href="{{ route(\App\Support\NoAccessRedirect::adminLanding($me)) }}" class="gg-admin-brand"><span class="gg-logo"><i class="fa-solid fa-seedling"></i></span> GreenGarden Admin</a>
        <a href="{{ route('admin.tasks') }}" class="gg-admin-link mt-2 {{ request()->routeIs('admin.tasks') ? 'active' : '' }}" data-testid="menu-tasks">
            <i class="fa fa-list-check"></i> Việc cần làm
            <span class="badge rounded-pill bg-danger ms-auto {{ $todoCount > 0 ? '' : 'd-none' }}" data-todo-count data-testid="menu-tasks-count">{{ $todoCount }}</span></a>
        {{-- request()->routeIs(...) để tô sáng menu đang mở --}}
        @foreach($groups as $group => $items)
            <div class="gg-admin-group">{{ $group }}</div>
            @foreach($items as [$route, $pattern, $icon, $label])
                <a href="{{ route($route) }}" class="gg-admin-link {{ request()->routeIs($pattern) ? 'active' : '' }}"><i class="fa {{ $icon }}"></i> {{ $label }}</a>
            @endforeach
        @endforeach
        <div class="gg-admin-group">Khác</div>
        <a href="{{ route('home') }}" class="gg-admin-link"><i class="fa fa-store"></i> Xem cửa hàng</a>
        <form action="{{ route('logout') }}" method="POST" class="mb-3">
            @csrf
            <button class="gg-admin-link"><i class="fa fa-right-from-bracket"></i> Đăng xuất</button>
        </form>
    </aside>

    {{-- ===== NỘI DUNG ===== --}}
    <div class="gg-admin-main">
        <header class="gg-admin-top d-flex align-items-center justify-content-between gap-2"
                data-notice-poll="{{ route('admin.notices.poll') }}" data-notice-list="{{ route('admin.notices.index') }}" data-notice-user="{{ $me->id }}">
            <div class="d-flex align-items-center gap-2 gg-admin-top-title">
                <button type="button" class="btn btn-light d-lg-none" id="admin-menu-toggle" aria-label="Mở menu"><i class="fa fa-bars"></i></button>
                <span class="fw-bold">@yield('title', 'Quản trị')</span>
            </div>
            @if($searchPlaceholder)
                {{-- Ô tìm nhanh (01/12): gõ là gợi ý (js/search-suggest.js, nhóm theo loại); Enter = trang kết quả đầy đủ. Máy quét tem gõ mã + Enter cũng được --}}
                <form action="{{ route('admin.search') }}" method="GET" role="search" class="gg-admin-search" data-testid="admin-search">
                    <i class="fa fa-magnifying-glass" aria-hidden="true"></i>
                    <input type="search" name="q" id="admin-search-input" value="{{ $searchValue }}" maxlength="{{ \App\Support\Search::MAX }}"
                           placeholder="{{ $searchPlaceholder }}" aria-label="Tìm nhanh: {{ $searchPlaceholder }}" enterkeyhint="search"
                           data-suggest data-suggest-url="{{ route('admin.search.suggest') }}" data-suggest-min="2" data-testid="admin-search-input">
                </form>
            @endif
            <div class="d-flex align-items-center gap-2 small gg-admin-top-user">
                <a href="{{ route('admin.notices.index') }}" class="btn btn-light btn-sm gg-bell" aria-label="Thông báo ({{ $unreadNotices }} chưa xem)" data-testid="notice-bell">
                    <i class="fa fa-bell"></i>
                    <span class="badge rounded-pill bg-danger gg-bell-count {{ $unreadNotices > 0 ? '' : 'd-none' }}" data-notice-count>{{ $unreadNotices }}</span></a>
                <span class="gg-avatar">{{ mb_strtoupper(mb_substr(trim(auth()->user()->name), 0, 1)) }}</span>
                <span class="d-none d-sm-inline">{{ auth()->user()->name }}</span>
                <span class="badge gg-role">{{ auth()->user()->role->label() }}</span>
            </div>
        </header>
        <main class="gg-admin-content">
            @include('partials.toasts', ['withErrors' => true])

            @yield('content')
        </main>
    </div>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"@if($sri) integrity="sha384-YvpcrYf0tY3lHB60NNkmXc5s9fDVZLESaAA55NDzOxhy9GkcIdslK1eN7N6jIeHz" crossorigin="anonymous"@endif></script>
<script>
    // Điện thoại: bật/tắt menu trái; bấm ra ngoài menu thì đóng
    (function () {
        var bar = document.getElementById('admin-sidebar'), btn = document.getElementById('admin-menu-toggle');
        btn && btn.addEventListener('click', function (e) { e.stopPropagation(); bar.classList.toggle('show'); });
        document.addEventListener('click', function (e) { if (bar.classList.contains('show') && !bar.contains(e.target)) bar.classList.remove('show'); });
    })();
</script>
<script src="{{ asset('js/toasts.js') }}?v={{ @filemtime(public_path('js/toasts.js')) }}"></script>
<script src="{{ asset('js/notices.js') }}?v={{ @filemtime(public_path('js/notices.js')) }}"></script>
@if($searchPlaceholder)
<script src="{{ asset('js/search-suggest.js') }}?v={{ @filemtime(public_path('js/search-suggest.js')) }}"></script>
@endif
@stack('scripts')
</body>
</html>
