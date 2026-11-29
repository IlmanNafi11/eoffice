<?php

namespace Tests\Unit\Support\Http\Concerns;

use App\Support\Http\Concerns\SortsLists;
use Illuminate\Http\Request;
use Tests\TestCase;

class SortsListsTest extends TestCase
{
    private object $probe;

    protected function setUp(): void
    {
        parent::setUp();

        $this->probe = new class
        {
            use SortsLists;
        };
    }

    public function test_resolves_whitelisted_column_with_both_directions(): void
    {
        $asc = $this->probe->resolveSort(new Request(['sort' => 'status', 'direction' => 'asc']), ['name', 'status'], 'name');
        $desc = $this->probe->resolveSort(new Request(['sort' => 'status', 'direction' => 'desc']), ['name', 'status'], 'name');

        $this->assertSame(['sort' => 'status', 'direction' => 'asc'], $asc);
        $this->assertSame(['sort' => 'status', 'direction' => 'desc'], $desc);
    }

    public function test_missing_params_resolve_to_the_default_pair(): void
    {
        $this->assertSame(
            ['sort' => 'report_date', 'direction' => 'desc'],
            $this->probe->resolveSort(new Request, ['report_date', 'status'], 'report_date'),
        );

        $this->assertSame(
            ['sort' => 'name', 'direction' => 'asc'],
            $this->probe->resolveSort(new Request, ['name'], 'name', 'asc'),
        );
    }

    public function test_column_outside_the_whitelist_falls_back_to_the_default_pair(): void
    {
        $request = new Request(['sort' => 'evil; drop table users', 'direction' => 'asc']);

        $this->assertSame(
            ['sort' => 'name', 'direction' => 'desc'],
            $this->probe->resolveSort($request, ['name', 'status'], 'name'),
        );
    }

    public function test_whitelist_matching_is_case_sensitive(): void
    {
        $request = new Request(['sort' => 'Name', 'direction' => 'asc']);

        $this->assertSame(
            ['sort' => 'name', 'direction' => 'asc'],
            $this->probe->resolveSort($request, ['name'], 'name', 'asc'),
        );
    }

    public function test_garbage_direction_keeps_the_valid_column_and_uses_the_default_direction(): void
    {
        foreach (['ASC', 'ascending', '1', '', ['asc']] as $direction) {
            $request = new Request(['sort' => 'status', 'direction' => $direction]);

            $this->assertSame(
                ['sort' => 'status', 'direction' => 'desc'],
                $this->probe->resolveSort($request, ['status'], 'status', 'desc'),
            );
        }
    }

    public function test_non_string_sort_falls_back_to_the_default_pair(): void
    {
        $request = new Request(['sort' => ['name'], 'direction' => 'desc']);

        $this->assertSame(
            ['sort' => 'name', 'direction' => 'desc'],
            $this->probe->resolveSort($request, ['name', 'email'], 'name', 'desc'),
        );
    }
}
