@extends('layouts.app')
@section('title', 'Bí Quyết Chăm Cây')

@section('content')
<div class="mb-4">
    <span class="gg-eyebrow">Tin tức</span>
    <h1 class="h2 fw-bold mb-1"><i class="fa fa-book-open text-green"></i> Bí Quyết Chăm Cây</h1>
    <p class="text-muted mb-0">Mẹo hay giúp cây cảnh của bạn luôn xanh tốt.</p>
</div>
<form method="GET" class="d-flex gap-2 mb-3" role="search" style="max-width: 480px" data-testid="news-search">
    <input name="q" value="{{ \App\Support\Search::clean(request('q')) }}" maxlength="50" class="form-control" placeholder="Tìm bài viết: tưới cây, sen đá, phong thủy…" aria-label="Tìm bài viết">
    <button class="btn btn-green"><i class="fa fa-magnifying-glass"></i></button>
    @if(request()->filled('q'))<a href="{{ route('news.index') }}" class="btn btn-link">Bỏ tìm</a>@endif
</form>

<div class="row g-3">
    @forelse($articles as $article)
        <div class="col-md-6 col-lg-4">@include('partials.article-card', ['article' => $article])</div>
    @empty
        <div class="col-12"><div class="text-center bg-white border rounded-4 py-5 text-muted">{{ request()->filled('q') ? 'Không tìm thấy bài viết nào khớp.' : 'Chưa có bài viết nào.' }}</div></div>
    @endforelse
</div>

{{-- Phân trang --}}
<div class="mt-4">{{ $articles->links() }}</div>
@endsection
