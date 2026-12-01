@extends('layouts.admin')
@section('title', 'Tìm kiếm')

{{-- Trang kết quả của ô tìm nhanh trên đầu trang (01/12). Mỗi nhóm chỉ hiện khi người xem có quyền mở trang đích. Chỉ đọc. --}}
@section('content')
@if($scopes === [])
    <div class="card card-body text-muted" data-testid="search-no-scope">
        Bạn chưa được giao nhóm quyền nào tìm được ở đây (đơn hàng, cây cảnh, kho, nhập hàng). Cần thì báo quản trị viên.
    </div>
@elseif($q === '')
    <div class="card card-body" data-testid="search-hint">
        <h5 class="fw-bold mb-2"><i class="fa fa-magnifying-glass text-success"></i> Tìm nhanh</h5>
        <p class="mb-2">Gõ vào ô tìm trên đầu trang: gợi ý hiện ngay khi gõ, bấm <strong>Enter</strong> để xem trang kết quả đầy đủ.
            Máy quét tem (quét = gõ mã + Enter) cũng dùng được ô này. Bạn tìm được:</p>
        <ul class="mb-0">
            @foreach($scopes as [, $long])<li>{{ $long }}</li>@endforeach
        </ul>
    </div>
@elseif($groups === [])
    <div class="card card-body text-center py-5" data-testid="search-empty">
        <div class="text-muted mb-2"><i class="fa fa-magnifying-glass fa-2x"></i></div>
        <p class="mb-1">Không tìm thấy kết quả cho “<strong>{{ $q }}</strong>”.</p>
        <p class="small text-muted mb-0">Bạn tìm được: {{ implode('; ', array_column($scopes, 1)) }}.</p>
    </div>
@else
    <p class="text-muted small mb-2" data-testid="search-summary">Kết quả cho “<strong>{{ $q }}</strong>”, chỉ gồm các mục bạn được xem.</p>
    @foreach($groups as $g)
        <section class="card mb-3" data-testid="search-group-{{ $g['key'] }}">
            <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                <span><i class="fa {{ $g['icon'] }} text-success me-1"></i> {{ $g['title'] }}
                    <span class="badge rounded-pill bg-light text-dark border ms-1">{{ count($g['items']) }}{{ $g['more_url'] ? '+' : '' }}</span></span>
                @if($g['more_url'])
                    <a href="{{ $g['more_url'] }}" class="small fw-semibold" data-testid="search-more">Xem tất cả trong danh sách <i class="fa fa-arrow-right"></i></a>
                @endif
            </div>
            <div class="gg-search-hits">
                @foreach($g['items'] as $hit)
                    <a href="{{ $hit['url'] }}" class="gg-search-hit" data-testid="search-hit">
                        @if($hit['image'])<img src="{{ $hit['image'] }}" alt="" loading="lazy">@endif
                        <span class="gg-search-hit-body">
                            <span class="gg-search-hit-name">{{ $hit['name'] }}
                                @if($hit['exact'])<span class="badge bg-success ms-1" data-testid="search-exact">Khớp đúng mã</span>@endif</span>
                            <span class="gg-search-hit-meta">{{ $hit['meta'] }}</span>
                        </span>
                        @if($hit['badge'] || $hit['price'])
                            <span class="gg-search-hit-right">
                                @if($hit['badge'])<span class="gg-suggest-badge">{{ $hit['badge'] }}</span>@endif
                                @if($hit['price'])<strong>{{ $hit['price'] }}</strong>@endif
                            </span>
                        @endif
                    </a>
                @endforeach
            </div>
        </section>
    @endforeach
@endif
@endsection
