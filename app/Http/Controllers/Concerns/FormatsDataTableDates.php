<?php

namespace App\Http\Controllers\Concerns;

use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Throwable;

trait FormatsDataTableDates
{
    /**
     * Format a date or datetime value for DataTables display (default: dd-mm-yyyy).
     */
    protected function formatDataTableDate(mixed $value, string $format = 'd-m-Y', ?string $empty = null): ?string
    {
        if ($value === null || $value === '') {
            return $empty;
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format($format);
        }

        try {
            return Carbon::parse((string) $value)->format($format);
        } catch (Throwable) {
            return (string) $value;
        }
    }

    /**
     * Normalize a dd-mm-yyyy or yyyy-mm-dd search keyword into yyyy-mm-dd for SQL date filtering.
     */
    protected function normalizeDateSearchKeyword(string $keyword): ?string
    {
        $trimmed = trim($keyword);

        if (preg_match('/^(\d{2})-(\d{2})-(\d{4})$/', $trimmed, $matches) === 1) {
            $day = (int) $matches[1];
            $month = (int) $matches[2];
            $year = (int) $matches[3];

            if (checkdate($month, $day, $year)) {
                return sprintf('%04d-%02d-%02d', $year, $month, $day);
            }
        }

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $trimmed, $matches) === 1) {
            $year = (int) $matches[1];
            $month = (int) $matches[2];
            $day = (int) $matches[3];

            if (checkdate($month, $day, $year)) {
                return sprintf('%04d-%02d-%02d', $year, $month, $day);
            }
        }

        return null;
    }

    /**
     * Apply a DataTables column filter supporting dd-mm-yyyy, yyyy-mm-dd, and dd-mm-yyyy HH:mm inputs.
     */
    protected function applyDataTableDateFilter(
        EloquentBuilder|QueryBuilder $query,
        string $column,
        string $keyword,
    ): void {
        $trimmed = trim($keyword);

        if ($trimmed === '') {
            return;
        }

        $normalizedDate = $this->normalizeDateSearchKeyword($trimmed);
        if ($normalizedDate !== null) {
            $query->whereDate($column, $normalizedDate);

            return;
        }

        if (preg_match('/^(\d{2})-(\d{2})-(\d{4})\s+(\d{2}:\d{2})$/', $trimmed, $matches) === 1) {
            $day = (int) $matches[1];
            $month = (int) $matches[2];
            $year = (int) $matches[3];

            if (checkdate($month, $day, $year)) {
                $prefix = sprintf('%04d-%02d-%02d %s', $year, $month, $day, $matches[4]);
                $query->where($column, 'like', $prefix.'%');

                return;
            }
        }

        $query->where($column, 'like', '%'.$trimmed.'%');
    }
}
