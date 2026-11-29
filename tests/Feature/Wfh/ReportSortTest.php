<?php

namespace Tests\Feature\Wfh;

use App\Domains\Wfh\Models\WfhReport;
use App\Models\Field;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Uniform list sort for the WFH report lists (SPEC sort-by): `sort` and
 * `direction` query params reorder the list against a controller whitelist,
 * invalid input falls back silently to the default, and the `id` tie-breaker
 * keeps equal `report_date` values stable across pages.
 */
class ReportSortTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('db:seed', ['--class' => 'RolePermissionSeeder']);
        Carbon::setTestNow('2026-08-10');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * Personal list: three same-owner reports; the last one is `rejected`
     * because the partial unique index allows only one ACTIVE report per
     * (user, date) — the rejected row shares the date, so the id tie-breaker
     * is observable.
     *
     * @return list<WfhReport>
     */
    private function personalReports(): array
    {
        $user = User::factory()->create();
        $user->assignRole('staf');
        Sanctum::actingAs($user);

        $a = WfhReport::factory()->create([
            'user_id' => $user->id,
            'report_date' => '2026-07-20',
        ]);
        $b = WfhReport::factory()->create([
            'user_id' => $user->id,
            'report_date' => '2026-07-15',
        ]);
        $c = WfhReport::factory()->rejected()->create([
            'user_id' => $user->id,
            'report_date' => '2026-07-15',
        ]);

        return [$a, $b, $c];
    }

    public function test_index_sorts_report_date_ascending(): void
    {
        [$a, $b, $c] = $this->personalReports();

        $this->getJson('/api/wfh/reports?sort=report_date&direction=asc')
            ->assertStatus(200)
            ->assertJsonPath('data.*.id', [$b->id, $c->id, $a->id]);
    }

    public function test_index_sorts_by_status(): void
    {
        $user = User::factory()->create();
        $user->assignRole('staf');
        Sanctum::actingAs($user);

        // Distinct dates: only one ACTIVE report per (user, date) is allowed.
        $pending = WfhReport::factory()->pending()->create([
            'user_id' => $user->id,
            'report_date' => '2026-07-01',
        ]);
        $draft = WfhReport::factory()->create([
            'user_id' => $user->id,
            'report_date' => '2026-07-02',
        ]);
        $approved = WfhReport::factory()->approved()->create([
            'user_id' => $user->id,
            'report_date' => '2026-07-03',
        ]);

        // Alphabetical status grouping: approved, draft, pending.
        $this->getJson('/api/wfh/reports?sort=status&direction=asc')
            ->assertStatus(200)
            ->assertJsonPath('data.*.id', [$approved->id, $draft->id, $pending->id]);
    }

    public function test_index_unknown_sort_falls_back_to_default_desc(): void
    {
        [$a, $b, $c] = $this->personalReports();

        $this->getJson('/api/wfh/reports?sort=evil;drop')
            ->assertStatus(200)
            ->assertJsonPath('data.*.id', [$a->id, $b->id, $c->id]);
    }

    public function test_index_invalid_direction_keeps_column_with_default_direction(): void
    {
        [$a, $b, $c] = $this->personalReports();

        $this->getJson('/api/wfh/reports?sort=report_date&direction=ASC')
            ->assertStatus(200)
            ->assertJsonPath('data.*.id', [$a->id, $b->id, $c->id]);
    }

    public function test_index_no_params_matches_legacy_order(): void
    {
        [$a, $b, $c] = $this->personalReports();

        $this->getJson('/api/wfh/reports')
            ->assertStatus(200)
            ->assertJsonPath('data.*.id', [$a->id, $b->id, $c->id]);
    }

    public function test_index_equal_dates_stay_stable_across_pages(): void
    {
        $user = User::factory()->create();
        $user->assignRole('staf');
        Sanctum::actingAs($user);

        // Rejected rows may share a date; only one ACTIVE row per date exists.
        $ids = [];
        for ($i = 1; $i <= 4; $i++) {
            $ids[] = WfhReport::factory()->rejected()->create([
                'user_id' => $user->id,
                'report_date' => '2026-07-15',
            ])->id;
        }

        $page1 = $this->getJson('/api/wfh/reports?sort=report_date&direction=asc&per_page=2&page=1')
            ->assertStatus(200)
            ->json('data.*.id');
        $page2 = $this->getJson('/api/wfh/reports?sort=report_date&direction=asc&per_page=2&page=2')
            ->assertStatus(200)
            ->json('data.*.id');

        $this->assertSame([$ids[0], $ids[1]], $page1);
        $this->assertSame([$ids[2], $ids[3]], $page2);
    }

    public function test_admin_index_sorts_report_date_ascending(): void
    {
        $field = Field::factory()->create();
        $team = Team::factory()->create(['field_id' => $field->id]);

        $admin = User::factory()->create(['team_id' => $team->id]);
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);

        $owner = User::factory()->create(['team_id' => $team->id]);

        $late = WfhReport::factory()->create([
            'user_id' => $owner->id,
            'report_date' => '2026-07-20',
        ]);
        $early = WfhReport::factory()->create([
            'user_id' => $owner->id,
            'report_date' => '2026-07-10',
        ]);

        $this->getJson('/api/admin/wfh/reports?sort=report_date&direction=asc')
            ->assertStatus(200)
            ->assertJsonPath('data.*.id', [$early->id, $late->id]);
    }

    public function test_admin_index_unknown_sort_falls_back_to_default_desc(): void
    {
        $field = Field::factory()->create();
        $team = Team::factory()->create(['field_id' => $field->id]);

        $admin = User::factory()->create(['team_id' => $team->id]);
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);

        $owner = User::factory()->create(['team_id' => $team->id]);

        $late = WfhReport::factory()->create([
            'user_id' => $owner->id,
            'report_date' => '2026-07-20',
        ]);
        $early = WfhReport::factory()->create([
            'user_id' => $owner->id,
            'report_date' => '2026-07-10',
        ]);

        $this->getJson('/api/admin/wfh/reports?sort=evil;drop')
            ->assertStatus(200)
            ->assertJsonPath('data.*.id', [$late->id, $early->id]);
    }

    /** Ship review #28: validation must never 4xx on sort input — the
     *  resolver owns the fallback (SPEC: invalid input falls back with 200,
     *  never 422). An array payload previously failed the `string` rule on
     *  both endpoints. */
    public function test_index_array_sort_falls_back_with_200(): void
    {
        [$a, $b, $c] = $this->personalReports();

        $this->getJson('/api/wfh/reports?sort[]=report_date&direction[]=asc')
            ->assertStatus(200)
            ->assertJsonPath('data.*.id', [$a->id, $b->id, $c->id]);
    }

    public function test_admin_index_sorts_by_status(): void
    {
        $field = Field::factory()->create();
        $team = Team::factory()->create(['field_id' => $field->id]);

        $admin = User::factory()->create(['team_id' => $team->id]);
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);

        $owner = User::factory()->create(['team_id' => $team->id]);

        // Alphabetical status grouping: approved, draft, pending — creation
        // order differs from the sort order so the assertion proves which
        // ordering ran.
        $pending = WfhReport::factory()->pending()->create(['user_id' => $owner->id, 'report_date' => '2026-07-10']);
        $draft = WfhReport::factory()->create(['user_id' => $owner->id, 'report_date' => '2026-07-11']);
        $approved = WfhReport::factory()->approved()->create(['user_id' => $owner->id, 'report_date' => '2026-07-12']);

        $this->getJson('/api/admin/wfh/reports?sort=status&direction=asc')
            ->assertStatus(200)
            ->assertJsonPath('data.*.id', [$approved->id, $draft->id, $pending->id]);
    }

    /** SPEC sort-by mandated coverage: filter + sort interact on the real
     *  query builder (frontend tests mock the API, so only this layer proves
     *  the combination). */
    public function test_index_combines_filter_with_sort(): void
    {
        [$a, $b, $c] = $this->personalReports();

        // personalReports(): a 2026-07-20, then b and c both on 2026-07-15.
        // A lower bound of 2026-07-16 keeps only `a`, sorted asc trivially.
        $this->getJson('/api/wfh/reports?sort=report_date&direction=asc&date_from=2026-07-16')
            ->assertStatus(200)
            ->assertJsonPath('data.*.id', [$a->id]);

        $this->getJson('/api/wfh/reports?sort=report_date&direction=asc&date_from=2026-07-15&date_to=2026-07-15')
            ->assertStatus(200)
            ->assertJsonPath('data.*.id', [$b->id, $c->id]);
    }

    public function test_index_sorts_empty_result_with_200(): void
    {
        [$a] = $this->personalReports();

        $this->getJson('/api/wfh/reports?sort=report_date&direction=asc&page=99')
            ->assertStatus(200)
            ->assertJsonPath('data', []);
    }

    public function test_admin_index_sorts_empty_result_with_200(): void
    {
        $field = Field::factory()->create();
        $team = Team::factory()->create(['field_id' => $field->id]);

        $admin = User::factory()->create(['team_id' => $team->id]);
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);

        $this->getJson('/api/admin/wfh/reports?sort=status&direction=asc&page=99')
            ->assertStatus(200)
            ->assertJsonPath('data', []);
    }

    public function test_admin_index_array_sort_falls_back_with_200(): void
    {
        $field = Field::factory()->create();
        $team = Team::factory()->create(['field_id' => $field->id]);

        $admin = User::factory()->create(['team_id' => $team->id]);
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);

        $owner = User::factory()->create(['team_id' => $team->id]);

        $late = WfhReport::factory()->create([
            'user_id' => $owner->id,
            'report_date' => '2026-07-20',
        ]);
        $early = WfhReport::factory()->create([
            'user_id' => $owner->id,
            'report_date' => '2026-07-10',
        ]);

        $this->getJson('/api/admin/wfh/reports?sort[]=report_date&direction[]=asc')
            ->assertStatus(200)
            ->assertJsonPath('data.*.id', [$late->id, $early->id]);
    }
}
