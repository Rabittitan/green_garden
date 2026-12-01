<?php

namespace App\Http\Controllers;

use App\Enums\CommentStatus;
use App\Models\Article;
use App\Support\Search;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class ArticleController extends Controller
{
    // Trang danh sách tin tức
    public function index(Request $request): View
    {
        // Lấy bài mới nhất trước, 6 bài mỗi trang; ô tìm theo tiêu đề / tóm tắt (01/12)
        $q = Search::clean($request->query('q'));
        $articles = Article::published()
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('title', 'like', Search::contains($q))->orWhere('summary', 'like', Search::contains($q))))
            ->latest('published_at')->paginate(6)->withQueryString();

        // Gửi sang view resources/views/news/index.blade.php
        return view('news.index', compact('articles'));
    }

    // Trang chi tiết 1 bài
    public function show(int $id): View
    {
        // Tìm bài theo id, không thấy thì tự trả về trang 404
        $article = Article::published()->with(['author', 'plants'])->findOrFail($id);

        // Lấy 3 bài khác (trừ bài đang xem) để gợi ý đọc tiếp
        $others = Article::published()->where('id', '!=', $article->id)->latest('published_at')->take(3)->get();

        $comments = $article->comments()->whereNull('parent_id')->where('status', CommentStatus::Published->value)
            ->with(['user', 'replies' => fn ($q) => $q->where('status', CommentStatus::Published->value)->with('user')])
            ->orderByDesc('id')->simplePaginate(10)->withQueryString();

        return view('news.show', compact('article', 'others', 'comments'));
    }
}
