@extends('layouts.admin')
@section('title', 'Báo cáo hàng lỗi')

@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-3">
    <div><span class="gg-eyebrow">Kho</span><h4 class="fw-bold mb-0">Báo cáo hàng lỗi</h4></div>
    <div class="btn-group btn-group-sm" role="group" aria-label="Chọn kỳ">
        @foreach(\App\Http\Controllers\Admin\DefectReportController::PERIODS as $k => [$label])
            <a href="{{ route('admin.defects.report', ['ky' => $k]) }}" class="btn {{ $period === (string) $k ? 'btn-success' : 'btn-outline-success' }}">{{ $label }}</a>
        @endforeach
    </div>
</div>
@if($pending > 0)
    <div class="alert alert-warning small">Có {{ $pending }} phiếu báo lỗi đang chờ duyệt (chưa tính vào báo cáo). @if(auth()->user()->hasPermission('inventory'))<a href="{{ route('admin.defect-reports.index', ['status' => \App\Enums\DefectReportStatus::Submitted->value]) }}">Xem phiếu</a>@endif</div>
@endif

<div class="row g-3 mb-3" data-testid="defect-kpis">
    <div class="col-sm-6"><div class="gg-stat"><div class="gg-stat-label">Số chậu xuất hủy · {{ $periodLabel }}</div>
        <div class="gg-stat-value">{{ number_format($summary['qty'], 0, ',', '.') }}</div><small>phiếu báo lỗi đã duyệt + hàng hoàn bị hỏng</small></div></div>
    <div class="col-sm-6"><div class="gg-stat"><div class="gg-stat-label">Giá trị thiệt hại (giá vốn) · {{ $periodLabel }}</div>
        <div class="gg-stat-value text-danger">@money($summary['loss'])</div><small>giá vốn bình quân lúc xuất hủy</small></div></div>
</div>

<div class="row g-3">
    @foreach([['Theo loại lỗi', 'fa-tags', array_values($summary['byType']), 'label', 'by-type'], ['Theo cây', 'fa-leaf', $summary['byPlant'], 'name', 'by-plant'], ['Theo nhà cung cấp (lô nhập)', 'fa-handshake', $summary['bySupplier'], 'name', 'by-supplier']] as [$title, $icon, $rows, $key, $id])
        <div class="col-lg-4">
            <div class="gg-panel h-100">
                <div class="gg-panel-body pb-0 fw-semibold"><i class="fa {{ $icon }}"></i> {{ $title }}</div>
                <table class="table table-sm align-middle mb-0" data-testid="{{ $id }}">
                    <thead><tr><th></th><th class="text-end">Chậu</th><th class="text-end">Thiệt hại</th></tr></thead>
                    <tbody>
                        @forelse($rows as $r)
                            <tr><td>{{ $r[$key] }}</td><td class="text-end">{{ $r['qty'] }}</td><td class="text-end">@money($r['loss'])</td></tr>
                        @empty
                            <tr><td colspan="3" class="text-muted text-center py-3">Không có hàng lỗi trong kỳ.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    @endforeach
</div>

<div class="gg-panel mt-3" data-testid="supplier-quality">
    <div class="gg-panel-body pb-1">
        <div class="fw-semibold"><i class="fa fa-clipboard-check text-green"></i> Chất lượng giao hàng theo nhà cung cấp · {{ $periodLabel }}</div>
        <div class="small text-muted">Tổng hợp cả 3 luồng phát sinh từ nguồn hàng: chậu <strong>loại ngay lúc nhập</strong> (không vào kho, không tính tiền), chậu <strong>đã trả lại NCC</strong> qua phiếu điều chỉnh nhập (đối trừ công nợ) và chậu <strong>xuất hủy tại shop do lỗi từ NCC</strong> (đã tính vào thiệt hại ở trên).</div>
    </div>
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0 gg-table-stack">
            <thead>
                <tr>
                    <th>Nhà cung cấp</th>
                    <th class="text-end">Loại lúc nhập</th>
                    <th class="text-end">Đã trả lại NCC</th>
                    <th class="text-end">Giá trị trả NCC</th>
                    <th class="text-end">Xuất hủy (lỗi từ NCC)</th>
                    <th class="text-end">Tổng chậu lỗi nguồn NCC</th>
                </tr>
            </thead>
            <tbody>
                @forelse($summary['supplierQuality'] ?? [] as $sq)
                    <tr>
                        <td data-label="Nhà cung cấp" class="fw-semibold">{{ $sq['name'] }}</td>
                        <td data-label="Loại lúc nhập" class="text-end">{{ $sq['rejected'] }}</td>
                        <td data-label="Đã trả lại NCC" class="text-end">{{ $sq['returned'] }}</td>
                        <td data-label="Giá trị trả NCC" class="text-end">@money($sq['return_amount'])</td>
                        <td data-label="Xuất hủy (lỗi từ NCC)" class="text-end">{{ $sq['written_off'] }}</td>
                        <td data-label="Tổng chậu lỗi nguồn NCC" class="text-end fw-bold text-danger">{{ $sq['total'] }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6" data-label="" class="text-muted text-center py-3">Không có chậu loại, trả NCC hoặc lỗi từ nhà cung cấp trong kỳ.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
