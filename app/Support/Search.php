<?php

namespace App\Support;

/** Từ khóa tìm kiếm (ô tìm + gợi ý khi gõ): cắt độ dài, thoát ký tự đại diện của LIKE để "%" hay "_" khách gõ không khớp mọi dòng. */
final class Search
{
    public const MAX = 50;

    /** Mảng (?q[]=...) hay giá trị lạ = không có từ khóa (trước 01/12: lỗi 500 "Array to string conversion"). */
    public static function clean(mixed $raw): string
    {
        return is_scalar($raw) ? trim(mb_substr(trim((string) $raw), 0, self::MAX)) : '';
    }

    /** Mẫu LIKE "chứa": %từ khóa% (collation utf8mb4_unicode_ci: không phân biệt hoa thường, phần lớn dấu tiếng Việt). */
    public static function contains(string $q): string
    {
        return '%'.self::escape($q).'%';
    }

    public static function startsWith(string $q): string
    {
        return self::escape($q).'%';
    }

    private static function escape(string $q): string
    {
        return addcslashes($q, '\\%_');
    }
}
