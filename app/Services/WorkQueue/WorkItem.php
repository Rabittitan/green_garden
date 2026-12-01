<?php

namespace App\Services\WorkQueue;

/**
 * Một việc trên trang "Việc cần làm": số chứng từ / đơn đang chờ và nơi xử lý.
 * $urgent: số việc gấp trong đó (vd đơn chuyển khoản sắp tự hủy); $actionable = false: chỉ để theo dõi, không cộng vào số trên menu.
 *
 * @phpstan-type Row array{code: string, title: string, meta: string, url: string, urgent: bool}
 */
final class WorkItem
{
    /**
     * @param  list<array{code: string, title: string, meta: string, url: string, urgent: bool}>  $rows  vài dòng đầu (cũ nhất / gấp nhất trước)
     */
    public function __construct(
        public readonly string $key,
        public readonly string $section,
        public readonly string $icon,
        public readonly string $title,
        public readonly string $hint,
        public readonly string $url,
        public readonly int $count,
        public readonly bool $actionable = true,
        public readonly int $urgent = 0,
        public readonly array $rows = [],
    ) {}
}
