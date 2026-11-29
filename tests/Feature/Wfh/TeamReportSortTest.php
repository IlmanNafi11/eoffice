<?php

namespace Tests\Feature\Wfh;

use App\Domains\Wfh\Models\WfhTeamReport;
use App\Models\Field;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Uniform list sort for the team-report list (SPEC sort-by): `sort` and
 * `direction` query params reorder the list against a controller whitelist
 * and invalid input falls back silently to the default (`report_date` desc).
 */
class TeamReportSortTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('db:seed', ['--class' => 'RolePermissionSeeder']);
        $this->artisan('db:seed', ['--class' => 'SettingsSeeder']);
    }

    /**
     * Admin with one team and three reports on distinct dates — the table has
     * a unique index on (team_id, report_date).
     *
     * @return array{0: User, 1: WfhTeamReport, 2: WfhTeamReport, 3: WfhTeamReport}
     */
    private function adminWithReports(): array
    {
        $admin = $this->adminWithTeam();
        $team = $admin->team;

        $early = $this->createReport($team, 'pending', '2026-07-10');
        $mid = $this->createReport($team, 'rejected', '2026-07-15');
        $late = $this->createReport($team, 'pending', '2026-07-20');

        return [$admin, $early, $mid, $late];
    }

    public function test_index_sorts_report_date_ascending(): void
    {
        [$admin, $early, $mid, $late] = $this->adminWithReports();
        Sanctum::actingAs($admin);

        $this->getJson('/api/admin/wfh/team-reports?sort=report_date&direction=asc')
            ->assertStatus(200)
            ->assertJsonPath('data.*.id', [$early->id, $mid->id, $late->id]);
    }

    public function test_index_unknown_sort_falls_back_to_default_desc(): void
    {
        [$admin, $early, $mid, $late] = $this->adminWithReports();
        Sanctum::actingAs($admin);

        $this->getJson('/api/admin/wfh/team-reports?sort=evil;drop')
            ->assertStatus(200)
            ->assertJsonPath('data.*.id', [$late->id, $mid->id, $early->id]);
    }

    public function test_index_unknown_direction_keeps_valid_sort_with_default_direction(): void
    {
        [$admin, $early, $mid, $late] = $this->adminWithReports();
        Sanctum::actingAs($admin);

        $this->getJson('/api/admin/wfh/team-reports?sort=report_date&direction=upwards')
            ->assertStatus(200)
            ->assertJsonPath('data.*.id', [$late->id, $mid->id, $early->id]);
    }

    public function test_index_without_params_matches_legacy_desc_order(): void
    {
        [$admin, $early, $mid, $late] = $this->adminWithReports();
        Sanctum::actingAs($admin);

        $this->getJson('/api/admin/wfh/team-reports')
            ->assertStatus(200)
            ->assertJsonPath('data.*.id', [$late->id, $mid->id, $early->id]);
    }

    /** Ship review #28: validation must never 4xx on sort input — the
     *  resolver owns the fallback (SPEC: invalid input falls back with 200,
     *  never 422). An array payload previously failed the `string` rule. */
    public function test_index_array_sort_falls_back_with_200(): void
    {
        [$admin, $early, $mid, $late] = $this->adminWithReports();
        Sanctum::actingAs($admin);

        $this->getJson('/api/admin/wfh/team-reports?sort[]=report_date&direction[]=asc')
            ->assertStatus(200)
            ->assertJsonPath('data.*.id', [$late->id, $mid->id, $early->id]);
    }

    /** SPEC sort-by mandated coverage: filter + sort interact on the real
     *  query builder, and an empty result stays a 200. */
    public function test_index_combines_filter_with_sort(): void
    {
        [$admin, $early, $mid, $late] = $this->adminWithReports();
        Sanctum::actingAs($admin);

        $this->getJson('/api/admin/wfh/team-reports?sort=report_date&direction=asc&status=pending')
            ->assertStatus(200)
            ->assertJsonPath('data.*.id', [$early->id, $late->id]);
    }

    public function test_index_sorts_empty_result_with_200(): void
    {
        [$admin] = $this->adminWithReports();
        Sanctum::actingAs($admin);

        $this->getJson('/api/admin/wfh/team-reports?sort=report_date&direction=asc&page=99')
            ->assertStatus(200)
            ->assertJsonPath('data', []);
    }

    private function adminWithTeam(): User
    {
        $field = Field::create(['name' => 'Bidang Admin']);
        $team = Team::create(['field_id' => $field->id, 'name' => 'Tim Admin']);
        $admin = User::factory()->create(['team_id' => $team->id]);
        $admin->assignRole('admin');
        $admin->setRelation('team', $team->load('field'));

        return $admin;
    }

    private function createReport(Team $team, string $status, string $date): WfhTeamReport
    {
        // created_by hanya butuh user apa pun — jangan beri role admin pada
        // actor uji yang tidak memerlukannya (ship review).
        $creator = User::factory()->create(['team_id' => $team->id]);

        return WfhTeamReport::factory()->status($status)->create([
            'team_id' => $team->id,
            'report_date' => $date,
            'created_by' => $creator->id,
        ]);
    }
}
