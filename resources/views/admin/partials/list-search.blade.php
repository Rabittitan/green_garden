{{-- Ô tìm cho các danh sách chứng từ (30/11). Biến: $placeholder. Giữ nguyên các bộ lọc khác đang chọn của trang. --}}
<form method="GET" class="d-flex flex-wrap gap-2 mb-3" role="search" data-testid="list-search">
    @foreach(request()->except(['q', 'page']) as $k => $v)
        @if(is_string($v))<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endif
    @endforeach
    <input name="q" value="{{ \App\Support\Search::clean(request('q')) }}" maxlength="50" class="form-control form-control-sm" style="max-width: 320px" placeholder="{{ $placeholder }}" aria-label="{{ $placeholder }}">
    <button class="btn btn-sm btn-outline-success"><i class="fa fa-magnifying-glass"></i> Tìm</button>
    @if(request()->filled('q'))<a href="{{ request()->fullUrlWithoutQuery(['q', 'page']) }}" class="btn btn-sm btn-link">Bỏ tìm</a>@endif
</form>
