@extends('layouts.admin')
@section('title', 'Việc cần làm')

@section('content')
@php
    $me = auth()->user();
    $leadHours = intdiv((int) config('shop.payment.bank_transfer_remind_before_minutes'), 60);
@endphp
<div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-3">
    <div>
        <h4 class="text-green fw-bold mb-1"><i class="fa fa-list-check"></i> Việc cần làm</h4>
        <div class="small text-muted">{{ $me->name }} · {{ $me->role->label() }} · số liệu lúc @vndt(now()). Bấm vào một việc để mở đúng danh sách cần xử lý.</div>
    </div>
    <span class="badge {{ $todo > 0 ? 'bg-danger' : 'bg-success' }} fs-6" data-testid="tasks-total">
        {{ $todo > 0 ? $todo.' việc đang chờ bạn' : 'Không có việc nào đang chờ bạn' }}</span>
</div>
@if($me->isAdmin())
    <p class="small text-muted">Shop chỉ có 1 quản trị viên: nhân viên lập chứng từ, bạn duyệt. Số trên menu chỉ đếm khu "Chờ quản trị viên duyệt";
        các khu bên dưới là việc của nhân viên để bạn theo dõi.</p>
@endif

@foreach(\App\Services\WorkQueueService::SECTIONS as $key => [$label, $icon])
    @continue(! $sections->has($key))
    @php $open = $sections[$key]->filter(fn ($i) => $i->count > 0); $done = $sections[$key]->filter(fn ($i) => $i->count === 0); @endphp
    <section class="mb-4" data-testid="tasks-{{ $key }}">
        <h5 class="fw-bold mb-2"><i class="fa {{ $icon }} text-green"></i> {{ $label }}</h5>
        @if($open->isNotEmpty())
            <div class="row g-3">
                @foreach($open as $item)
                    <div class="col-md-6 col-xxl-4">
                        <div class="gg-panel h-100 p-3 {{ $item->urgent > 0 ? 'border border-danger' : '' }}" data-task="{{ $item->key }}">
                            <div class="d-flex align-items-start gap-2">
                                <i class="fa {{ $item->icon }} fs-5 text-green mt-1"></i>
                                <div class="flex-grow-1 min-w-0">
                                    <a href="{{ $item->url }}" class="fw-semibold text-decoration-none">{{ $item->title }}</a>
                                    <div class="small text-muted">{{ $item->hint }}</div>
                                </div>
                                <span class="badge {{ $item->actionable ? 'bg-warning text-dark' : 'bg-secondary' }} fs-6" data-task-count>{{ $item->count }}</span>
                            </div>
                            @if($item->urgent > 0)
                                <div class="small text-danger fw-semibold mt-2" data-testid="task-urgent"><i class="fa fa-clock"></i>
                                    {{ $item->urgent }} đơn còn dưới {{ $leadHours }} giờ là tự hủy</div>
                            @endif
                            @if($item->rows !== [])
                                <ul class="list-unstyled small mb-1 mt-2">
                                    @foreach($item->rows as $row)
                                        <li class="d-flex flex-wrap column-gap-2 border-top py-1">
                                            <a href="{{ $row['url'] }}" class="fw-semibold">{{ $row['code'] }}</a>
                                            <span class="flex-grow-1">{{ $row['title'] }}</span>
                                            <span class="{{ $row['urgent'] ? 'text-danger fw-semibold' : 'text-muted' }}">{{ $row['meta'] }}</span>
                                        </li>
                                    @endforeach
                                </ul>
                                @if($item->count > count($item->rows))
                                    <a href="{{ $item->url }}" class="small">Xem tất cả {{ $item->count }} →</a>
                                @endif
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
        @if($done->isNotEmpty())
            <div class="small text-muted mt-2"><i class="fa fa-check text-success"></i> Không có: {{ $done->pluck('title')->implode(' · ') }}</div>
        @endif
    </section>
@endforeach
@endsection
