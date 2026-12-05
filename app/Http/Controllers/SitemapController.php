<?php

namespace App\Http\Controllers;

use App\Models\Article;
use App\Models\Plant;
use Illuminate\Http\Response;

/**
 * Sitemap XML cho công cụ tìm kiếm (chỉ đọc, 2 câu SQL cố định, giới hạn 5.000 mục).
 * Liệt kê trang chủ, danh sách cây, tin tức, các cây đang mở bán và bài viết đã xuất bản.
 */
class SitemapController extends Controller
{
    public function index(): Response
    {
        $urls = [
            ['loc' => route('home'), 'lastmod' => null],
            ['loc' => route('plants.index'), 'lastmod' => null],
            ['loc' => route('news.index'), 'lastmod' => null],
        ];

        foreach (Plant::active()->orderByDesc('id')->limit(5000)->get(['id', 'updated_at']) as $plant) {
            $urls[] = ['loc' => route('plants.show', $plant->id), 'lastmod' => $plant->updated_at?->toAtomString()];
        }
        foreach (Article::published()->orderByDesc('published_at')->limit(5000)->get(['id', 'updated_at']) as $article) {
            $urls[] = ['loc' => route('news.show', $article->id), 'lastmod' => $article->updated_at?->toAtomString()];
        }

        $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
            ."<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n";
        foreach ($urls as $u) {
            $loc = htmlspecialchars($u['loc'], ENT_XML1);
            $xml .= "  <url><loc>{$loc}</loc>"
                .($u['lastmod'] !== null ? '<lastmod>'.htmlspecialchars($u['lastmod'], ENT_XML1).'</lastmod>' : '')
                ."</url>\n";
        }
        $xml .= "</urlset>\n";

        return response($xml, 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
    }
}
