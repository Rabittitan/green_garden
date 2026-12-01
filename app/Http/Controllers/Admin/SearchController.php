<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\AdminSearchService;
use App\Support\Search;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Ô tìm nhanh trên đầu mọi trang quản trị (01/12). Gõ: gợi ý (JSON cho public/js/search-suggest.js); Enter: trang kết quả đầy đủ.
 * Mở cho mọi nhân viên + quản trị viên; AdminSearchService chỉ trả nhóm kết quả thuộc quyền của người xem. Chỉ đọc.
 */
class SearchController extends Controller
{
    public function __construct(private AdminSearchService $search) {}

    public function index(Request $request): View
    {
        $q = Search::clean($request->query('q'));

        return view('admin.search.index', [
            'q' => $q,
            'scopes' => $this->search->scopes($request->user()),
            'groups' => $this->search->search($request->user(), $q, AdminSearchService::PAGE_LIMIT),
        ]);
    }

    public function suggest(Request $request): JsonResponse
    {
        $q = Search::clean($request->query('q'));
        $groups = $this->search->search($request->user(), $q, AdminSearchService::SUGGEST_LIMIT);

        return response()->json([
            'groups' => array_map(fn (array $g) => ['title' => $g['title'], 'items' => array_map(
                fn (array $hit) => array_filter(['name' => $hit['name'], 'meta' => $hit['meta'], 'badge' => $hit['badge'],
                    'price' => $hit['price'], 'image' => $hit['image'], 'url' => $hit['url']], fn ($v) => $v !== null),
                $g['items'])], $groups),
            'all_url' => route('admin.search', ['q' => $q]),
        ]);
    }
}
