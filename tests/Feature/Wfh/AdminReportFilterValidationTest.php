<?php

namespace Tests\Feature\Wfh;

use App\Domains\Wfh\Models\WfhReport;
use App\Models\Field;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Ship review SEC-01: admin report filters reached Postgres unvalidated, so a
 * non-numeric team_id or an invented status produced a 22P02 bigint cast error
 * and a 500 instead of a 422. A 500 on caller-controlled input is both a
 * correctness bug and a cheap fingerprinting signal.
 */
class AdminReportFilterValidationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('db:seed', ['--class' => 'RolePermissionSeeder']);
        $this->artisan('db:seed', ['--class' => 'SettingsSeeder']);

        $field = Field::factory()->create();
        $team = Team::factory()->create(['field_id' => $field->id]);

        $this->admin = User::factory()->create([
            'team_id' => $team->id,
            'is_active' => true,
            'must_change_password' => false,
        ]);
        $this->admin->assignRole('admin');

        Sanctum::actingAs($this->admin);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function rejectedFilters(): array
    {
        return [
            'team_id not numeric' => ['team_id', 'abc'],
            // No `exists:teams,id` (ship review #37): with the shared
            // wfh.monitoring.view permission a 422 for an unknown team was a
            // team-existence oracle. An unknown id now matches nothing (the
            // scope check still bounds the list) — pinned separately below.
            'team_id zero' => ['team_id', '0'],
            'team_id beyond int4' => ['team_id', (string) PHP_INT_MAX],
            'status invented' => ['status', 'sudah-disetujui'],
            'status injection attempt' => ['status', "draft' OR 1=1 --"],
            'date garbage' => ['date', 'kemarin'],
            'month wrong shape' => ['month', '2026-13'],
            'date_from garbage' => ['date_from', 'not-a-date'],
        ];
    }

    public function test_unknown_team_id_returns_a_scoped_empty_list_not_a_422(): void
    {
        // Ship review #37: unknown team must be indistinguishable from an
        // out-of-scope one — a valid-shaped id that matches nothing answers
        // 200 with an empty list, not a 422 existence signal.
        $report = WfhReport::factory()->create([
            'user_id' => $this->admin->id,
            'report_date' => now()->toDateString(),
        ]);

        $response = $this->getJson('/api/admin/wfh/reports?team_id=999999')->assertOk();
        $this->assertSame([], collect($response->json('data'))->all());
        $this->assertSame(0, $response->json('meta.total'));

        // The report still exists and the filter remains functional.
        $this->getJson('/api/admin/wfh/reports?team_id=0')->assertStatus(422);
    }

    public function test_unknown_team_is_not_distinguishable_from_out_of_scope_for_a_non_admin(): void
    {
        // Ship review #38 (test-engineer Low): the oracle-closure rationale
        // names "any wfh.monitoring.view holder", but the unknown-team test
        // above only acts as admin — for an admin no out-of-scope team
        // exists, so the uniformity claim was unpinned. A kepala_bidang
        // must answer IDENTICALLY for an unknown id and an out-of-scope id:
        // 200 with an empty, field-bounded list.
        $field = Field::factory()->create();
        $ownTeam = Team::factory()->create(['field_id' => $field->id]);
        $kb = User::factory()->create(['team_id' => $ownTeam->id]);
        $kb->assignRole('kepala_bidang');
        $field->update(['head_id' => $kb->id]);

        WfhReport::factory()->create([
            'user_id' => $kb->id,
            'report_date' => now()->toDateString(),
        ]);

        Sanctum::actingAs($kb);

        $foreignTeam = Team::factory()->create(['field_id' => Field::factory()->create()->id]);
        foreach ([999999, $foreignTeam->id] as $teamId) {
            $response = $this->getJson("/api/admin/wfh/reports?team_id={$teamId}")->assertOk();
            $this->assertSame(0, $response->json('meta.total'));
        }
    }

    #[DataProvider('rejectedFilters')]
    public function test_garbage_filter_is_a_422_never_a_500(string $key, string $value): void
    {
        $response = $this->getJson('/api/admin/wfh/reports?'.http_build_query([$key => $value]));

        $this->assertNotSame(500, $response->status(), "Filter {$key} must be validated, not forwarded to Postgres.");

        $response->assertStatus(422);
        $response->assertJsonPath('success', false);
        $response->assertJsonStructure(['success', 'message', 'errors' => [$key]]);
    }

    public function test_valid_filters_still_work(): void
    {
        $report = WfhReport::factory()->create([
            'user_id' => $this->admin->id,
            'report_date' => now()->toDateString(),
            'status' => 'draft',
        ]);

        $response = $this->getJson('/api/admin/wfh/reports?status=draft&team_id='.$this->admin->team_id);

        $response->assertOk();

        $ids = collect($response->json('data'))->pluck('id');

        $this->assertTrue(
            $ids->contains($report->id),
            'A valid status/team filter must still return the matching report.',
        );
    }
}
