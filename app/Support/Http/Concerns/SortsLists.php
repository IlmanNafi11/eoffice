<?php

namespace App\Support\Http\Concerns;

use Illuminate\Http\Request;

trait SortsLists
{
    /**
     * Uniform list sort resolution (SPEC sort-by): `sort` must be a whitelisted
     * column, `direction` must be exactly `asc` or `desc` (case-sensitive).
     *
     * Unknown column -> default pair; unknown direction -> the valid column
     * with the default direction. Never throws: an invalid request still gets
     * a 200 with the endpoint default (fallback diam, not 422).
     *
     * @param  list<string>  $allowed
     * @return array{sort: string, direction: string}
     */
    public static function resolveSort(Request $request, array $allowed, string $defaultSort, string $defaultDirection = 'desc'): array
    {
        return self::pickSort($request->input('sort'), $request->input('direction'), $allowed, $defaultSort, $defaultDirection);
    }

    /**
     * Defense in depth for the SQL boundary: the same whitelist check applied
     * to an already-resolved pair. Controllers call `resolveSort()`, but a
     * repository cannot tell a resolved pair from raw request input, so it
     * re-checks against its own column constant before `orderBy()`. A caller
     * that skips the resolver therefore fails safe to the endpoint default
     * instead of injecting a column.
     *
     * @param  array<string, mixed>  $resolved  pair with `sort`/`direction` keys
     * @param  list<string>  $allowed  same whitelist the controller resolved against
     * @return array{sort: string, direction: string}
     */
    public static function safeOrder(array $resolved, array $allowed, string $defaultSort, string $defaultDirection = 'desc'): array
    {
        return self::pickSort($resolved['sort'] ?? null, $resolved['direction'] ?? null, $allowed, $defaultSort, $defaultDirection);
    }

    /**
     * @param  list<string>  $allowed
     * @return array{sort: string, direction: string}
     */
    private static function pickSort(mixed $sort, mixed $direction, array $allowed, string $defaultSort, string $defaultDirection): array
    {
        if (! is_string($sort) || ! in_array($sort, $allowed, true)) {
            return ['sort' => $defaultSort, 'direction' => $defaultDirection];
        }

        if (! is_string($direction) || ! in_array($direction, ['asc', 'desc'], true)) {
            $direction = $defaultDirection;
        }

        return ['sort' => $sort, 'direction' => $direction];
    }
}
