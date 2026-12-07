<?php

namespace App\Http\Controllers\Concerns;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

trait AppliesDataTableSorting
{
    /**
     * Apply whitelisted DataTables ordering to an Eloquent query with a default fallback.
     *
     * @param  array<string, Closure(Builder, string): void>  $columnHandlers
     */
    protected function applyDataTableSorting(
        Builder $query,
        Request $request,
        array $columnHandlers,
        Closure $defaultOrder,
    ): void {
        $query->reorder();

        $orders = $request->input('order', []);
        $columns = $request->input('columns', []);
        $applied = false;

        if (is_array($orders)) {
            foreach ($orders as $order) {
                $colIdx = $order['column'] ?? null;
                $colName = $colIdx !== null ? ($columns[$colIdx]['name'] ?? $columns[$colIdx]['data'] ?? null) : null;

                if (! is_string($colName) || ! isset($columnHandlers[$colName])) {
                    continue;
                }

                $dir = strtolower((string) ($order['dir'] ?? 'asc')) === 'desc' ? 'desc' : 'asc';
                $columnHandlers[$colName]($query, $dir);
                $applied = true;
            }
        }

        if (! $applied) {
            $defaultOrder($query);
        }
    }

    /**
     * Add a left join for sorting only once and preserve the base table columns.
     */
    protected function joinSortRelation(
        Builder $query,
        string $baseTable,
        string $joinTableWithAlias,
        string $first,
        string $second,
    ): void {
        $existingJoins = collect($query->getQuery()->joins ?? [])
            ->pluck('table')
            ->all();

        if (! in_array($joinTableWithAlias, $existingJoins, true)) {
            $query->leftJoin($joinTableWithAlias, $first, '=', $second);
        }

        if ($query->getQuery()->columns === null) {
            $query->select("{$baseTable}.*");
        }
    }
}
