@extends('layouts.admin')
@section('title', 'Giao việc')

@section('content')
<h4 class="text-green fw-bold mb-1"><i class="fa fa-list-check"></i> Giao việc cho nhân viên</h4>
<p class="small text-muted">Ra lệnh kiểm kê, yêu cầu tạo flash sale, lập yêu cầu nhập... Nhân viên thấy thông báo nổi ngay trên màn hình (trong vòng chừng
    nửa phút), có chuông đếm và mục trong trang Việc cần làm; làm xong họ bấm "Đã xong". Gửi cho cả nhóm thì chỉ người có quyền làm loại việc đó nhận.</p>

<form action="{{ route('admin.assignments.store') }}" method="POST" class="gg-panel gg-panel-body mb-4" data-testid="assignment-form">@csrf
    <div class="row g-2">
        <div class="col-md-3">
            <label class="form-label small fw-semibold" for="a-audience">Giao cho</label>
            <select id="a-audience" name="audience" class="form-select form-select-sm">
                @foreach(\App\Models\StaffNotice::AUDIENCES as $k => $label)
                    <option value="{{ $k }}" @selected(old('audience', 'warehouse') === $k)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-md-3">
            <label class="form-label small fw-semibold" for="a-user">Nhân viên (khi giao cho một người)</label>
            <select id="a-user" name="user_id" class="form-select form-select-sm">
                <option value="">-- Chọn --</option>
                @foreach($employees as $e)
                    <option value="{{ $e->id }}" @selected((string) old('user_id') === (string) $e->id)>{{ $e->name }} ({{ $e->role->label() }})</option>
                @endforeach
            </select>
        </div>
        <div class="col-md-3">
            <label class="form-label small fw-semibold" for="a-category">Loại việc</label>
            <select id="a-category" name="category" class="form-select form-select-sm">
                @foreach(\App\Services\StaffNoticeService::CATEGORY_TARGETS as $k => $target)
                    <option value="{{ $k }}" @selected(old('category', 'stock_count') === $k)>{{ \App\Models\StaffNotice::CATEGORIES[$k][0] }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-md-3">
            <label class="form-label small fw-semibold" for="a-due">Hạn chót (không bắt buộc)</label>
            <input id="a-due" type="datetime-local" name="due_at" value="{{ old('due_at') }}" class="form-control form-control-sm">
        </div>
        <div class="col-12">
            <label class="form-label small fw-semibold" for="a-title">Việc cần làm</label>
            <input id="a-title" name="title" maxlength="150" required value="{{ old('title') }}" class="form-control form-control-sm"
                   placeholder="VD: Kiểm kê toàn bộ kệ sen đá trước thứ Bảy / Tạo flash sale cuối tuần cho cây văn phòng">
        </div>
        <div class="col-12">
            <label class="form-label small fw-semibold" for="a-body">Ghi chú thêm</label>
            <textarea id="a-body" name="body" rows="2" maxlength="2000" class="form-control form-control-sm">{{ old('body') }}</textarea>
        </div>
    </div>
    <button class="btn btn-green btn-sm mt-2"><i class="fa fa-paper-plane"></i> Giao việc</button>
</form>

@include('admin.partials.list-search', ['placeholder' => 'Tìm việc đã giao…'])
<div class="table-responsive">
    <table class="table bg-white shadow-sm align-middle gg-table-stack">
        <thead class="table-success"><tr><th>Việc</th><th>Giao cho</th><th>Hạn</th><th>Đã xem</th><th>Đã xong</th><th></th></tr></thead>
        <tbody>
        @forelse($assignments as $a)
            <tr>
                <td data-label="Việc"><div class="fw-semibold">{{ $a->title }}</div><div class="small text-muted">{{ $a->categoryLabel() }} · @vndt($a->created_at)</div></td>
                <td data-label="Giao cho">{{ \App\Models\StaffNotice::AUDIENCES[$a->audience] ?? $a->audience }}</td>
                <td data-label="Hạn">@if($a->due_at)<span class="{{ $a->isOverdue() && $a->done_count < $a->recipients_count ? 'text-danger fw-semibold' : '' }}">@vndt($a->due_at)</span>@else — @endif</td>
                <td data-label="Đã xem">{{ $a->read_count }}/{{ $a->recipients_count }}</td>
                <td data-label="Đã xong"><span class="badge {{ $a->done_count === $a->recipients_count ? 'bg-success' : 'bg-warning text-dark' }}">{{ $a->done_count }}/{{ $a->recipients_count }}</span></td>
                <td data-label=""><a href="{{ route('admin.assignments.show', $a) }}" class="btn btn-sm btn-outline-success">Chi tiết</a></td>
            </tr>
        @empty
            <tr><td colspan="6" class="text-center text-muted py-4">Chưa giao việc nào.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
{{ $assignments->links() }}
@endsection
