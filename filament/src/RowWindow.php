<?php

declare(strict_types=1);

namespace TosunDebug\FilamentPreflight;

use Illuminate\Database\Query\Builder;
use InvalidArgumentException;
use UnexpectedValueException;

final readonly class RowWindow
{
    private function __construct(
        public array $records,
        public bool $hasPrevious,
        public bool $hasNext,
    ) {}

    /** Supply a scoped, unpaginated query with a unique integer id column. */
    public static function read(Builder $query, int $page, int $size = 50): self
    {
        if ($page < 1 || $size < 1 || $size > 100 || $page > intdiv(PHP_INT_MAX, $size)) {
            throw new InvalidArgumentException('Invalid page or window size.');
        }
        if ($query->limit !== null || $query->offset !== null || $query->groupLimit !== null || $query->unions) {
            throw new InvalidArgumentException('Use an unpaginated single query.');
        }

        $start = max(0, $page - 2) * $size;
        $center = $page === 1 ? 0 : $size;
        $rows = (clone $query)->reorder('id')->offset($start)->limit($center + 2 * $size)->get();
        // After a filter change the preceding page may still contain rows.
        if (count($rows) <= $center) {
            return new self([], $page > 1, false);
        }

        $records = [];
        foreach ($rows as $row) {
            $id = $row->id ?? null;
            if (!is_int($id) || isset($records[$id])) {
                throw new UnexpectedValueException('Expected unique integer id values.');
            }
            $records[$id] = (array) $row;
        }

        return new self($records, $page > 1, count($records) > $center + $size);
    }
}
