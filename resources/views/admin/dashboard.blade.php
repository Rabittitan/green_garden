@extends('layouts.admin')
@section('title', 'Thống kê')

@section('content')
@php
    use App\Http\Controllers\Admin\DashboardController;
    $cur = $stats['cur'];
    $prev = $stats['prev'];
    // % so với kỳ trước: null khi kỳ trước = 0 (không chia cho 0, không bịa % tăng)
    $delta = fn (int $now, int $before) => $before > 0 ? round(($now - $before) * 100 / $before, 1) : null;
    $cards = [
        ['Doanh thu hàng hóa', $cur['revenue'], $prev['revenue'], true, 'fa-sack-dollar', '#e8f5e9', '#2e7d32', 'sau giảm giá và hoàn tiền, không gồm ship', false],
        ['Giá vốn hàng bán', $cur['cogs'], $prev['cogs'], true, 'fa-boxes-stacked', '#fff4d6', '#8a5a00', 'theo giá vốn lúc bán', false],
        ['Lợi nhuận gộp', $cur['profit'], $prev['profit'], true, 'fa-chart-line', '#e3f2fd', '#1565c0', 'doanh thu − giá vốn', true],
        ['Đơn hoàn thành', $cur['orders'], $prev['orders'], false, 'fa-receipt', '#f3e5f5', '#6a1b9a', 'giao thành công trong kỳ', false],
        ['Giá trị TB / đơn', $cur['aov'], $prev['aov'], true, 'fa-scale-balanced', '#e0f2f1', '#00695c', 'doanh thu ÷ số đơn', false],
        ['Phí ship thu của khách', $cur['shipping'], $prev['shipping'], true, 'fa-truck', '#eceff1', '#455a64', 'không tính vào doanh thu hàng', false],
    ];
@endphp
@if($approvals !== [])
    <div class="gg-panel p-3 mb-3 border border-warning" data-testid="dashboard-approvals">
        <div class="fw-bold mb-2"><i class="fa fa-stamp text-warning"></i> Chờ bạn duyệt
            <a href="{{ route('admin.tasks') }}" class="small fw-normal ms-2">Mở trang Việc cần làm →</a></div>
        <div class="d-flex flex-wrap gap-2">
            @foreach($approvals as $item)
                <a href="{{ $item->url }}" class="btn btn-sm {{ $item->urgent > 0 ? 'btn-danger' : 'btn-outline-dark' }}">
                    <i class="fa {{ $item->icon }}"></i> {{ $item->title }} <span class="badge bg-warning text-dark ms-1">{{ $item->count }}</span></a>
            @endforeach
        </div>
    </div>
@endif
<div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-3">
    <div>
        <span class="gg-eyebrow">Tổng quan</span>
        <h4 class="fw-bold mb-0">Thống kê kinh doanh</h4>
    </div>
    {{-- Chọn kỳ (01/12): 7 ngày · 1 tháng · theo năm · tự chọn từ ngày đến ngày. Kỳ dài hơn 62 ngày vẽ biểu đồ theo tháng. --}}
    <div class="d-flex flex-wrap align-items-center gap-2" data-testid="period-picker">
        <div class="btn-group btn-group-sm" role="group" aria-label="Chọn kỳ thống kê">
            @foreach(DashboardController::PERIODS as $k => [$label])
                <a href="{{ route('admin.dashboard', ['ky' => $k]) }}" class="btn {{ $period === (string) $k ? 'btn-success' : 'btn-outline-success' }}">{{ $label }}</a>
            @endforeach
        </div>
        <form method="GET" class="d-flex gap-1" aria-label="Xem theo năm">
            <input type="hidden" name="ky" value="nam">
            <select name="nam" class="form-select form-select-sm {{ $period === 'nam' ? 'border-success' : '' }}" style="width:auto" aria-label="Năm">
                @for($y = now(config('shop.display_timezone'))->year; $y >= now(config('shop.display_timezone'))->year - 4; $y--)
                    <option value="{{ $y }}" @selected($period === 'nam' && $from->year === $y)>Năm {{ $y }}</option>
                @endfor
            </select>
            <button class="btn btn-sm {{ $period === 'nam' ? 'btn-success' : 'btn-outline-success' }}">Xem</button>
        </form>
        <form method="GET" class="d-flex flex-wrap align-items-center gap-1" aria-label="Tự chọn khoảng ngày">
            <input type="hidden" name="ky" value="tuy-chon">
            <input type="date" name="tu" value="{{ $from->toDateString() }}" max="{{ now(config('shop.display_timezone'))->toDateString() }}" class="form-control form-control-sm" style="width:auto" aria-label="Từ ngày">
            <span class="small text-muted">→</span>
            <input type="date" name="den" value="{{ $to->toDateString() }}" max="{{ now(config('shop.display_timezone'))->toDateString() }}" class="form-control form-control-sm" style="width:auto" aria-label="Đến ngày">
            <button class="btn btn-sm {{ $period === 'tuy-chon' ? 'btn-success' : 'btn-outline-success' }}">Xem khoảng ngày</button>
        </form>
    </div>
</div>
<p class="small text-muted mt-n2 mb-3">Đang xem <strong>{{ $from->format('d/m/Y') }} – {{ $to->format('d/m/Y') }}</strong> ({{ $days }} ngày),
    so với kỳ liền trước {{ $prevLabel }}.</p>

{{-- ===== THẺ SỐ LIỆU KỲ NÀY ===== --}}
<div class="row g-3 mb-3" data-testid="kpis">
    @foreach($cards as [$label, $now, $before, $isMoney, $icon, $bg, $fg, $hint, $isProfit])
        @php $d = $delta($now, $before); @endphp
        <div class="col-sm-6 col-xl-4"><div class="gg-stat">
            <div class="d-flex justify-content-between align-items-start">
                <div class="gg-stat-icon" style="background:{{ $bg }};color:{{ $fg }}"><i class="fa {{ $icon }}"></i></div>
                @if($d !== null)
                    <span class="gg-delta {{ $d >= 0 ? 'up' : 'down' }} small"><i class="fa fa-arrow-{{ $d >= 0 ? 'up' : 'down' }}"></i> {{ $d >= 0 ? 'Tăng' : 'Giảm' }} {{ number_format(abs($d), 1, ',', '.') }}%</span>
                @endif
            </div>
            <div class="gg-stat-label">{{ $label }} · {{ $periodLabel }}</div>
            <div class="gg-stat-value d-flex flex-wrap align-items-baseline gap-2">
                <span>{{ $isMoney ? \App\Support\Format::money($now) : number_format($now, 0, ',', '.') }}</span>
                @if($isProfit && $margins['cur_pct'] !== null)
                    <span class="badge {{ $margins['cur_pct'] <= 0 ? 'bg-danger' : ($margins['cur_pct'] < 15 ? 'bg-warning text-dark' : 'bg-success-subtle text-success border border-success-subtle') }} fs-6 fw-semibold" data-testid="gross-margin">
                        Biên LN {{ number_format($margins['cur_pct'], 1, ',', '.') }}%@if($margins['point_diff'] !== null) ({{ $margins['point_diff'] >= 0 ? '+' : '−' }}{{ number_format(abs($margins['point_diff']), 1, ',', '.') }} đ%)@endif
                    </span>
                @endif
            </div>
            <small>{{ $hint }} · kỳ trước {{ $isMoney ? \App\Support\Format::money($before) : number_format($before, 0, ',', '.') }}@if($isProfit && $margins['prev_pct'] !== null) ({{ number_format($margins['prev_pct'], 1, ',', '.') }}%)@endif</small>
            @if($isProfit && $margins['damage_loss'] > 0)
                <div class="small text-muted mt-1" data-testid="net-after-damage">Hao hụt xuất hủy hàng lỗi: <strong class="text-danger">−@money($margins['damage_loss'])</strong> · Còn lại: <strong>@money($margins['net_after_damage'])</strong></div>
            @endif
        </div></div>
    @endforeach
</div>

<div class="row g-3 mb-3">
    {{-- ===== DOANH THU THEO NGÀY ===== --}}
    <div class="col-xl-8">
        <div class="gg-panel gg-panel-body h-100">
            <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
                <div>
                    <div class="gg-stat-label">Doanh thu hàng hóa theo {{ $trend['unit'] }} · {{ $periodLabel }}</div>
                    <div class="gg-hero-value" data-testid="trend-total">@money($trend['total'])</div>
                </div>
            </div>
            <div class="gg-chart" id="revenue-chart-wrap">
                <canvas id="revenue-chart" role="img" aria-label="Biểu đồ doanh thu hàng hóa theo {{ $trend['unit'] }}, {{ $periodLabel }}"></canvas>
                <div class="gg-chart-fallback small text-muted">Không tải được thư viện biểu đồ. Xem số liệu ở bảng bên dưới.</div>
            </div>
            <details class="mt-2 small">
                <summary class="text-green">Xem bảng số liệu theo {{ $trend['unit'] }}</summary>
                <div class="table-responsive mt-2" style="max-height:260px">
                    <table class="table table-sm mb-0">
                        <thead><tr><th>{{ $trend['unit'] === 'tháng' ? 'Tháng' : 'Ngày' }}</th><th class="text-end">Đơn hoàn thành</th><th class="text-end">Doanh thu</th><th class="text-end">Lãi gộp</th><th class="text-end">Biên LN</th></tr></thead>
                        <tbody>
                            @foreach(array_reverse($trend['days']) as $d)
                                <tr><td>{{ $d['label'] }}</td><td class="text-end">{{ $d['orders'] }}</td><td class="text-end">@money($d['revenue'])</td>
                                    <td class="text-end {{ $d['profit'] < 0 ? 'text-danger' : '' }}">@money($d['profit'])</td>
                                    <td class="text-end text-muted">{{ $d['margin_pct'] !== null ? number_format($d['margin_pct'], 1, ',', '.').'%' : '—' }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </details>
            <p class="small text-muted mb-0 mt-2">Tính theo ngày giao thành công (giờ Việt Nam).</p>
        </div>
    </div>

    {{-- ===== TÌNH TRẠNG ĐƠN ĐẶT TRONG KỲ ===== --}}
    <div class="col-xl-4">
        <div class="gg-panel gg-panel-body h-100">
            <div class="gg-stat-label mb-1"><i class="fa fa-clipboard-check"></i> Tình trạng đơn đặt · {{ $periodLabel }}</div>
            <p class="small text-muted mb-2">Đơn đặt trong kỳ, theo trạng thái hiện tại. % trên tổng đơn đặt = tỉ lệ hoàn thành / hủy / trả hàng.</p>
            @include('admin.partials.donut', ['id' => 'order-status', 'money' => false, 'centerLabel' => 'đơn đặt', 'empty' => 'Chưa có đơn đặt trong kỳ.',
                'items' => [
                    ['label' => 'Hoàn thành', 'value' => $rates['completed'], 'color' => DashboardController::STATUS_COLORS['completed']],
                    ['label' => 'Đang xử lý / giao', 'value' => $rates['processing'], 'color' => DashboardController::STATUS_COLORS['processing']],
                    ['label' => 'Trả hàng', 'value' => $rates['returned'], 'color' => DashboardController::STATUS_COLORS['returned']],
                    ['label' => 'Đã hủy', 'value' => $rates['cancelled'], 'color' => DashboardController::STATUS_COLORS['cancelled']],
                ]])
        </div>
    </div>
</div>

<div class="row g-3 mb-3">
    {{-- ===== THEO DANH MỤC ===== --}}
    <div class="col-lg-6">
        <div class="gg-panel gg-panel-body h-100">
            <div class="gg-stat-label mb-1"><i class="fa fa-layer-group"></i> Doanh thu theo danh mục</div>
            <p class="small text-muted mb-2">Doanh thu dòng hàng thuần của đơn hoàn thành (đã trừ giảm giá và phần hoàn tiền phân bổ).</p>
            @include('admin.partials.donut', ['id' => 'by-category', 'money' => true, 'centerLabel' => 'doanh thu', 'empty' => 'Chưa có đơn hoàn thành trong kỳ.',
                'items' => array_map(fn ($c) => ['label' => $c['name'], 'value' => $c['revenue'], 'color' => $c['color']], $byCategory)])
        </div>
    </div>
    {{-- ===== THEO CÁCH THANH TOÁN ===== --}}
    <div class="col-lg-6">
        <div class="gg-panel gg-panel-body h-100">
            <div class="gg-stat-label mb-1"><i class="fa fa-wallet"></i> Doanh thu theo cách thanh toán</div>
            <p class="small text-muted mb-2">Đơn hoàn thành trong kỳ, cùng công thức thẻ "Doanh thu hàng hóa".</p>
            @include('admin.partials.donut', ['id' => 'by-payment', 'money' => true, 'centerLabel' => 'doanh thu', 'empty' => 'Chưa có đơn hoàn thành trong kỳ.',
                'items' => $byPayment])
        </div>
    </div>
</div>

<div class="row g-3">
    {{-- ===== TOP CÂY ===== --}}
    <div class="col-lg-7">
        <div class="card shadow-sm h-100">
            <div class="card-header bg-white fw-bold"><i class="fa fa-fire text-danger"></i> Top 5 cây theo doanh thu</div>
            <div class="table-responsive">
                <table class="table mb-0 align-middle" data-testid="top-plants">
                    <thead><tr><th>#</th><th>Cây</th><th class="text-end">Đã bán</th><th class="text-end">Doanh thu</th><th class="text-end">Lãi gộp</th></tr></thead>
                    <tbody>
                        @forelse($topPlants as $i => $p)
                            <tr><td>{{ $i + 1 }}</td><td>{{ $p['name'] }}</td><td class="text-end">{{ $p['qty'] }}</td>
                                <td class="text-end fw-bold">@money($p['revenue'])</td>
                                <td class="text-end {{ $p['profit'] < 0 ? 'text-danger' : 'text-success' }}">@money($p['profit'])
                                    <div class="small text-muted">{{ number_format($p['margin_pct'] ?? 0, 1, ',', '.') }}%</div></td></tr>
                        @empty
                            <tr><td colspan="5" class="text-center text-muted py-3">Chưa có đơn hoàn thành trong kỳ.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    {{-- ===== TOP KHÁCH ===== --}}
    <div class="col-lg-5">
        <div class="card shadow-sm h-100">
            <div class="card-header bg-white fw-bold"><i class="fa fa-user-group text-green"></i> Top 5 khách hàng</div>
            <div class="table-responsive">
                <table class="table mb-0 align-middle" data-testid="top-customers">
                    <thead><tr><th>Khách</th><th class="text-end">Đơn</th><th class="text-end">Doanh thu</th></tr></thead>
                    <tbody>
                        @forelse($topCustomers as $c)
                            <tr><td>@if(auth()->user()->isAdmin())<a href="{{ route('admin.customers.show', $c['id']) }}" class="text-decoration-none">{{ $c['name'] }}</a>@else{{ $c['name'] }}@endif
                                    <div class="small text-muted">{{ $c['email'] }}</div></td>
                                <td class="text-end">{{ $c['orders'] }}</td><td class="text-end fw-bold">@money($c['revenue'])</td></tr>
                        @empty
                            <tr><td colspan="3" class="text-center text-muted py-3">Chưa có đơn hoàn thành trong kỳ.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
@endsection

@push('scripts')
{{-- Số liệu biểu đồ: JSON trong thẻ riêng (không chèn biến vào JS) --}}
@php $chartData = ['labels' => array_column($trend['days'], 'label'), 'revenue' => array_column($trend['days'], 'revenue'), 'orders' => array_column($trend['days'], 'orders')]; @endphp
<script type="application/json" id="revenue-data">@json($chartData)</script>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.5.1/dist/chart.umd.min.js"@if(config('shop.cdn_sri', true)) integrity="sha384-jb8JQMbMoBUzgWatfe6COACi2ljcDdZQ2OxczGA3bGNeWe+6DChMTBJemed7ZnvJ" crossorigin="anonymous"@endif></script>
<script>
    (function () {
        var wrap = document.getElementById('revenue-chart-wrap');
        // CDN lỗi: cột ngày còn bảng số liệu; biểu đồ tròn còn vòng vẽ bằng CSS + chú thích
        if (!window.Chart || !wrap) { wrap && wrap.classList.add('gg-chart-off'); return; }
        var money = function (v) { return new Intl.NumberFormat('vi-VN').format(v) + 'đ'; };
        var count = function (v) { return new Intl.NumberFormat('vi-VN').format(v); };

        // ===== Biểu đồ tròn (vành khuyên): khe trắng 2px giữa các phần, rê chuột nổi phần đó lên =====
        document.querySelectorAll('script[data-donut]').forEach(function (tag) {
            var p = JSON.parse(tag.textContent), canvas = document.getElementById(tag.dataset.donut);
            var total = p.values.reduce(function (a, b) { return a + b; }, 0);
            new Chart(canvas, {
                type: 'doughnut',
                data: { labels: p.labels, datasets: [{ data: p.values, backgroundColor: p.colors, hoverBackgroundColor: p.colors,
                    borderColor: '#fff', borderWidth: 2, hoverBorderColor: '#fff', borderRadius: 4, hoverOffset: 8 }] },
                options: {
                    responsive: true, maintainAspectRatio: false, cutout: '64%', layout: { padding: 8 },
                    animation: { animateRotate: true, duration: 700 },
                    plugins: {
                        legend: { display: false },                    // chú thích HTML bên cạnh: tên + số + %
                        tooltip: { backgroundColor: '#1f2a23', padding: 10, boxPadding: 4, callbacks: {
                            label: function (i) {
                                var pct = total > 0 ? (i.parsed * 100 / total).toLocaleString('vi-VN', { maximumFractionDigits: 1 }) : 0;
                                return ' ' + i.label + ': ' + (p.money ? money(i.parsed) : count(i.parsed) + ' đơn') + ' (' + pct + '%)';
                            }
                        } }
                    }
                }
            });
            canvas.closest('.gg-donut').classList.add('gg-donut-live');
        });

        var d = JSON.parse(document.getElementById('revenue-data').textContent);
        var compact = function (v) {
            if (v >= 1e9) return (v / 1e9).toLocaleString('vi-VN', { maximumFractionDigits: 1 }) + ' tỷ';
            if (v >= 1e6) return (v / 1e6).toLocaleString('vi-VN', { maximumFractionDigits: 1 }) + ' tr';
            if (v >= 1e3) return Math.round(v / 1e3) + 'k';
            return v;
        };
        new Chart(document.getElementById('revenue-chart'), {
            // Cột theo ngày: doanh thu mỗi ngày là giá trị rời rạc
            type: 'bar',
            data: { labels: d.labels, datasets: [{
                label: 'Doanh thu', data: d.revenue, hoverBackgroundColor: '#1b5e20',
                backgroundColor: function (c) {                   // cột chuyển màu từ xanh lá tươi (trên) xuống xanh đậm (đáy)
                    var a = c.chart.chartArea; if (!a) return '#2e7d32';
                    var g = c.chart.ctx.createLinearGradient(0, a.bottom, 0, a.top); g.addColorStop(0, '#2e7d32'); g.addColorStop(1, '#4cc764'); return g;
                },
                borderRadius: { topLeft: 4, topRight: 4 }, borderSkipped: 'bottom', maxBarThickness: 18,
                categoryPercentage: .85, barPercentage: .9, minBarLength: 0
            }] },
            options: {
                responsive: true, maintainAspectRatio: false, animation: false,
                interaction: { mode: 'index', intersect: false },
                plugins: {
                    legend: { display: false },
                    tooltip: { backgroundColor: '#1f2a23', padding: 10, displayColors: false, callbacks: {
                        title: function (i) { return 'Ngày ' + i[0].label; },
                        label: function (i) { return 'Doanh thu: ' + money(i.parsed.y); },
                        afterLabel: function (i) { return 'Đơn hoàn thành: ' + d.orders[i.dataIndex]; }
                    } }
                },
                scales: {
                    x: { grid: { display: false }, border: { color: '#d7dfd7' }, ticks: { color: '#6b7a70', maxTicksLimit: 8, maxRotation: 0, autoSkip: true } },
                    y: { beginAtZero: true, border: { display: false }, grid: { color: '#eef2ee' },
                         ticks: { color: '#6b7a70', maxTicksLimit: 5, callback: compact } }
                }
            }
        });
    })();
</script>
@endpush
