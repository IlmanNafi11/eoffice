<?php

namespace Tests\Feature\Organization;

use App\Models\Field;
use App\Models\Team;
use App\Models\User;
use App\Support\Constants\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Ship review #26 R1/R2: the leader ∈ member invariant must hold on the
 * legacy user-mutation paths too, not only on the organization endpoints.
 *
 * `PUT /admin/users/{user}` rewrites users.team_id directly and two
 * offboarding paths (is_active=false, soft delete) remove a user from the
 * roster; none of them used to demote a team they led.
 */
class TeamLeadershipConsistencyTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Field $field;

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('db:seed', ['--class' => 'RolePermissionSeeder']);

        $this->admin = User::factory()->create();
        $this->admin->assignRole(Roles::ADMIN);
        Sanctum::actingAs($this->admin);

        $this->field = Field::factory()->create(['name' => 'Bidang Aplikasi Dan Informatika']);
    }

    private function leadingTeam(string $name = 'Tim Lama'): array
    {
        $team = Team::factory()->create(['name' => $name, 'field_id' => $this->field->id]);
        $leader = User::factory()->create(['team_id' => $team->id]);
        $team->update(['leader_id' => $leader->id]);

        return [$team, $leader];
    }

    public function test_user_update_moving_a_leader_to_another_team_demotes_the_old_team(): void
    {
        [$oldTeam, $leader] = $this->leadingTeam();
        $targetTeam = Team::factory()->create(['field_id' => $this->field->id]);

        $this->putJson("/api/admin/users/{$leader->id}", ['team_id' => $targetTeam->id])
            ->assertOk()
            ->assertJsonPath('data.team.id', $targetTeam->id);

        $this->assertSame($targetTeam->id, $leader->fresh()->team_id);
        $this->assertNull($oldTeam->fresh()->leader_id);
    }

    public function test_user_update_moving_a_leader_into_the_team_they_lead_keeps_leadership(): void
    {
        [$team, $leader] = $this->leadingTeam();

        $this->putJson("/api/admin/users/{$leader->id}", ['team_id' => $team->id])
            ->assertOk();

        $this->assertSame($leader->id, $team->fresh()->leader_id);
    }

    public function test_user_update_clearing_team_membership_demotes_leadership(): void
    {
        [$team, $leader] = $this->leadingTeam();

        $this->putJson("/api/admin/users/{$leader->id}", ['team_id' => null])
            ->assertOk();

        $this->assertNull($leader->fresh()->team_id);
        $this->assertNull($team->fresh()->leader_id);
    }

    public function test_deactivating_a_leader_demotes_the_team(): void
    {
        [$team, $leader] = $this->leadingTeam();

        $this->putJson("/api/admin/users/{$leader->id}", ['is_active' => false])
            ->assertOk();

        $this->assertNull($team->fresh()->leader_id);
        // Membership row itself stays; only leadership is released.
        $this->assertSame($team->id, $leader->fresh()->team_id);
    }

    public function test_soft_deleting_a_leader_releases_membership_and_leadership(): void
    {
        [$team, $leader] = $this->leadingTeam();

        $this->deleteJson("/api/admin/users/{$leader->id}")
            ->assertNoContent();

        $this->assertNull($team->fresh()->leader_id);
        $this->assertNull(User::query()->find($leader->id));
        // Restoring the user must not rejoin the old team through a stale
        // users.team_id (ship review #27 nit G5).
        $this->assertNull($leader->fresh(['team'])->team_id);
    }
}
