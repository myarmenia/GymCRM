<?php

namespace App\Support;

use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

final class ListPagination
{
    private const DEFAULT_SIZE = 20;
    private const BATCH_SIZE = 100;

    public static function size(string $pageName = 'page'): int
    {
        $size = self::selection($pageName);

        return $size === 'all' ? self::BATCH_SIZE : (int) $size;
    }

    public static function collection(Collection $rows, string $pageName = 'page'): LengthAwarePaginator
    {
        $page = LengthAwarePaginator::resolveCurrentPage($pageName);
        $size = self::size($pageName);

        return new LengthAwarePaginator(
            $rows->forPage($page, $size)->values(),
            $rows->count(),
            $size,
            $page,
            ['path' => LengthAwarePaginator::resolveCurrentPath(), 'pageName' => $pageName],
        );
    }

    public static function render(string $component, array $props, string ...$lists): Response
    {
        foreach ($lists as $key) {
            $paginator = $props[$key];

            $pageName = $paginator->getPageName();
            $selection = self::selection($pageName);
            $data = $paginator->withQueryString()->toArray() + [
                'page_name' => $pageName,
                'size_key' => self::sizeKey($pageName),
                'selected_size' => $selection,
            ];

            $append = $selection === 'all' && $paginator->currentPage() > 1
                && request()->header('X-List-Append') === $key;

            $props[$key] = $append ? Inertia::merge($data)->append('data', 'id') : $data;
        }

        return Inertia::render($component, $props);
    }

    private static function selection(string $pageName): string
    {
        $value = request()->query(self::sizeKey($pageName));

        return in_array($value, ['10', '20', '50', '100', 'all'], true)
            ? $value
            : (string) self::DEFAULT_SIZE;
    }

    private static function sizeKey(string $pageName): string
    {
        return $pageName === 'page' ? 'per_page' : substr($pageName, 0, -4).'per_page';
    }
}
