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
        $sort = $request->input('sort');
        $direction = $request->input('direction');

        if (! is_string($sort) || ! in_array($sort, $allowed, true)) {
            return ['sort' => $defaultSort, 'direction' => $defaultDirection];
        }

        if (! is_string($direction) || ! in_array($direction, ['asc', 'desc'], true)) {
            $direction = $defaultDirection;
        }

        return ['sort' => $sort, 'direction' => $direction];
    }
}
