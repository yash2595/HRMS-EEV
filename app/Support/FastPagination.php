<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;

class FastPagination
{
    /**
     * Paginate while skipping the extra COUNT(*) query when page 1 already fits all rows.
     *
     * @param  array<int, string>  $columns
     */
    public static function paginate(
        EloquentBuilder|QueryBuilder $query,
        int $perPage,
        array $columns = ['*'],
        ?int $page = null,
    ): LengthAwarePaginator {
        $perPage = max(1, $perPage);
        $currentPage = max(1, $page ?? Paginator::resolveCurrentPage());

        if ($currentPage === 1) {
            $rows = (clone $query)->forPage(1, $perPage + 1)->get($columns);

            if ($rows->count() <= $perPage) {
                return new LengthAwarePaginator(
                    $rows->values(),
                    $rows->count(),
                    $perPage,
                    1,
                    ['path' => Paginator::resolveCurrentPath(), 'pageName' => 'page'],
                );
            }

            $items = $rows->slice(0, $perPage)->values();
            $total = $query instanceof EloquentBuilder
                ? $query->toBase()->getCountForPagination()
                : $query->getCountForPagination();

            return new LengthAwarePaginator(
                $items,
                max($total, $items->count()),
                $perPage,
                1,
                ['path' => Paginator::resolveCurrentPath(), 'pageName' => 'page'],
            );
        }

        return $query->paginate($perPage, $columns, 'page', $currentPage);
    }
}
