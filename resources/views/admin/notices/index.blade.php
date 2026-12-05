@extends('layouts.admin')
@section('title', 'Thông báo')

@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-3">
    <div>
        <h4 class="text-green fw-bold mb-1"><i class="fa fa-bell"></i> Thông báo</h4>
        <div class="small text-muted">Việc quản trị viên giao cho bạn và thông báo tự động khi chứng từ của bạn được duyệt / từ chối.
            Thông báo mới tự hiện lên, không cần tải lại trang.</div>
    </div>
    <form action="{{ route('admin.notices.read-all') }}" method="POST">@csrf
        <button class="btn btn-sm btn-outline-secondary"><i class="fa fa-check-double"></i> Đánh dấu tất cả đã xem</button></form>
</div>

@include('admin.partials.list-search', ['placeholder' => 'Tìm trong tiêu đề, nội dung…'])
@php $qKeep = \App\Support\Search::clean(request('q')) ?: null; @endphp
<div class="d-flex flex-wrap gap-2 mb-3">
    @foreach(\App\Http\Controllers\Admin\NoticeController::FILTERS as $key => $label)
        <a href="{{ route('admin.notices.index', array_filter(['loc' => $key, 'q' => $qKeep])) }}" class="btn btn-sm {{ $filter === $key ? 'btn-success' : 'btn-outline-secondary' }}">{{ $label }}</a>
    @endforeach
</div>

<div class="d-grid gap-2" data-testid="notice-list">
    @forelse($rows as $r)
        @php $n = $r->notice; @endphp
        <div class="gg-panel p-3 {{ $r->read_at === null ? 'border border-warning' : '' }}" data-notice="{{ $r->id }}">
            <div class="d-flex flex-wrap align-items-start gap-2">
                <i class="fa {{ $n->categoryIcon() }} fs-5 text-green mt-1"></i>
                <div class="flex-grow-1">
                    <div class="fw-semibold">{{ $n->title }}
                        @if($r->read_at === null)<span class="badge bg-warning text-dark ms-1">Mới</span>@endif
                        @if($n->isAssignment())
                            <span class="badge {{ $r->done_at ? 'bg-success' : 'bg-info text-dark' }} ms-1">{{ $r->done_at ? 'Đã xong' : 'Việc được giao' }}</span>
                        @endif
                    </div>
                    <div class="small text-muted">{{ $n->categoryLabel() }} · {{ $n->sender?->name ?? 'Hệ thống' }} · @vndt($n->created_at)
                        @if($n->due_at) · <span class="{{ $n->isOverdue() && ! $r->done_at ? 'text-danger fw-semibold' : '' }}">hạn @vndt($n->due_at)</span>@endif</div>
                    @if($n->body)<div class="small mt-1" style="white-space: pre-line">{{ $n->body }}</div>@endif
                </div>
                <div class="d-flex flex-wrap gap-1">
                    <form action="{{ route('admin.notices.open', $r) }}" method="POST">@csrf
                        <button class="btn btn-sm btn-outline-success">{{ $n->url ? 'Mở để làm' : 'Đã xem' }}</button></form>
                    @if($n->isAssignment() && ! $r->done_at)
                        <form action="{{ route('admin.notices.done', $r) }}" method="POST">@csrf
                            <button class="btn btn-sm btn-success" data-testid="notice-done"><i class="fa fa-check"></i> Đã xong</button></form>
                    @endif
                </div>
            </div>
        </div>
    @empty
        <div class="gg-panel p-4 text-center text-muted">Không có thông báo nào.</div>
    @endforelse
</div>
<div class="mt-3">{{ $rows->links() }}</div>
@endsection
