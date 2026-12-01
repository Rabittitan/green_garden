@extends('layouts.admin')
@section('title', 'Việc đã giao')

@section('content')
<a href="{{ route('admin.assignments.index') }}" class="small">← Giao việc</a>
<h4 class="text-green fw-bold mt-1 mb-1"><i class="fa {{ $notice->categoryIcon() }}"></i> {{ $notice->title }}</h4>
<div class="small text-muted mb-2">{{ $notice->categoryLabel() }} · giao bởi {{ $notice->sender?->name }} lúc @vndt($notice->created_at)
    · {{ \App\Models\StaffNotice::AUDIENCES[$notice->audience] ?? $notice->audience }}
    @if($notice->due_at) · <span class="{{ $notice->isOverdue() ? 'text-danger fw-semibold' : '' }}">hạn @vndt($notice->due_at)</span>@endif</div>
@if($notice->body)<div class="gg-panel gg-panel-body mb-3" style="white-space: pre-line">{{ $notice->body }}</div>@endif

<div class="table-responsive">
    <table class="table bg-white shadow-sm align-middle gg-table-stack" data-testid="assignment-recipients">
        <thead class="table-success"><tr><th>Nhân viên</th><th>Đã xem</th><th>Đã xong</th></tr></thead>
        <tbody>
        @foreach($notice->recipients as $r)
            <tr>
                <td data-label="Nhân viên">{{ $r->user->name }} <span class="small text-muted">({{ $r->user->role->label() }})</span></td>
                <td data-label="Đã xem">@if($r->read_at) @vndt($r->read_at) @else <span class="text-muted">Chưa xem</span> @endif</td>
                <td data-label="Đã xong">@if($r->done_at)<span class="badge bg-success">@vndt($r->done_at)</span>@else <span class="badge bg-warning text-dark">Chưa xong</span>@endif</td>
            </tr>
        @endforeach
        </tbody>
    </table>
</div>
@endsection
