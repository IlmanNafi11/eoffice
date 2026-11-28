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
 * Team membership endpoints (plan Task 9): bulk assign, list, and remove.
 * The invariant under test: a team's leader_id always points at a user whose
 * team_id is that team.
 */
class TeamMembershipTest extends TestCase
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

    public function test_members_index_lists_members_with_leadership_flag(): void
    {
        $team = Team::factory()->create(['field_id' => $this->field->id]);
        $leader = User::factory()->create(['team_id' => $team->id, 'position' => 'Analis']);
        $member = User::factory()->create(['team_id' => $team->id]);
        $team->update(['leader_id' => $leader->id]);

        $response = $this->getJson("/api/admin/organization/teams/{$team->id}/members");

        $response->assertOk()->assertJsonCount(2, 'data');

        $leaders = collect($response->json('data'))->where('is_leader', true)->pluck('id')->all();
        $this->assertSame([$leader->id], $leaders);
    }

    public function test_members_index_orders_members_alphabetically(): void
    {
        $team = Team::factory()->create(['field_id' => $this->field->id]);
        $c = User::factory()->create(['team_id' => $team->id, 'name' => 'Candra Wibawa']);
        $a = User::factory()->create(['team_id' => $team->id, 'name' => 'Ayu Lestari']);
        $b = User::factory()->create(['team_id' => $team->id, 'name' => 'Bagas Prakoso']);

        $ids = $this->getJson("/api/admin/organization/teams/{$team->id}/members")
            ->assertOk()
            ->collect('data.*.id')
            ->all();

        $this->assertSame([$a->id, $b->id, $c->id], $ids);
    }

    public function test_bulk_assign_moves_users_from_any_team_and_clears_old_leadership(): void
    {
        $team = Team::factory()->create(['field_id' => $this->field->id]);
        $oldTeam = Team::factory()->create(['field_id' => $this->field->id]);
        $oldLeader = User::factory()->create(['team_id' => $oldTeam->id]);
        $oldTeam->update(['leader_id' => $oldLeader->id]);
        $teamless = User::factory()->create(['team_id' => null]);

        $this->postJson("/api/admin/organization/teams/{$team->id}/members", [
            'user_ids' => [$oldLeader->id, $teamless->id],
        ])
            ->assertOk()
            ->assertJsonPath('message', 'Anggota tim berhasil diperbarui.');

        $this->assertSame($team->id, $oldLeader->fresh()->team_id);
        $this->assertSame($team->id, $teamless->fresh()->team_id);
        // The team the moved leader left is demoted.
        $this->assertNull($oldTeam->fresh()->leader_id);
        $this->assertNull($team->fresh()->leader_id);
    }

    public function test_remove_member_clears_leadership_and_keeps_user(): void
    {
        $team = Team::factory()->create(['field_id' => $this->field->id]);
        $leader = User::factory()->create(['team_id' => $team->id]);
        $team->update(['leader_id' => $leader->id]);

        $this->deleteJson("/api/admin/organization/teams/{$team->id}/members/{$leader->id}")
            ->assertNoContent();

        $this->assertNull($leader->fresh()->team_id);
        $this->assertNull($team->fresh()->leader_id);
        $this->assertDatabaseHas('users', ['id' => $leader->id]);
    }

    public function test_remove_plain_member_leaves_leadership_alone(): void
    {
        $team = Team::factory()->create(['field_id' => $this->field->id]);
        $leader = User::factory()->create(['team_id' => $team->id]);
        $member = User::factory()->create(['team_id' => $team->id]);
        $team->update(['leader_id' => $leader->id]);

        $this->deleteJson("/api/admin/organization/teams/{$team->id}/members/{$member->id}")
            ->assertNoContent();

        $this->assertNull($member->fresh()->team_id);
        $this->assertSame($leader->id, $team->fresh()->leader_id);
    }

    public function test_team_detail_carries_members_and_leader_name(): void
    {
        $team = Team::factory()->create(['name' => 'Tim Data', 'field_id' => $this->field->id]);
        $leader = User::factory()->create(['team_id' => $team->id]);
        User::factory()->create(['team_id' => $team->id]);
        $team->update(['leader_id' => $leader->id]);

        $this->getJson("/api/admin/organization/teams/{$team->id}")
            ->assertOk()
            ->assertJsonPath('data.name', 'Tim Data')
            ->assertJsonPath('data.leader_name', $leader->name)
            ->assertJsonPath('data.members_count', 2)
            ->assertJsonCount(2, 'data.members')
            ->assertJsonStructure([
                'data' => ['id', 'name', 'field_id', 'leader_id', 'members_count', 'members' => [
                    '*' => ['id', 'name', 'nip', 'position', 'team_id', 'is_leader'],
                ]],
            ]);
    }

    public function test_bulk_assign_rejects_empty_and_unknown_user_ids(): void
    {
        $team = Team::factory()->create(['field_id' => $this->field->id]);

        $this->postJson("/api/admin/organization/teams/{$team->id}/members", ['user_ids' => []])
            ->assertStatus(422)
            ->assertJsonValidationErrors('user_ids');

        $this->postJson("/api/admin/organization/teams/{$team->id}/members", ['user_ids' => [99999]])
            ->assertStatus(422)
            ->assertJsonValidationErrors('user_ids.0');
    }

    public function test_soft_deleted_team_returns_404(): void
    {
        $team = Team::factory()->create(['field_id' => $this->field->id]);
        $user = User::factory()->create(['team_id' => $team->id]);
        $team->delete();

        $this->getJson("/api/admin/organization/teams/{$team->id}/members")->assertNotFound();
        $this->postJson("/api/admin/organization/teams/{$team->id}/members", ['user_ids' => [$user->id]])
            ->assertNotFound();
        $this->deleteJson("/api/admin/organization/teams/{$team->id}/members/{$user->id}")
            ->assertNotFound();
    }

    public function test_staf_cannot_manage_members(): void
    {
        $staf = User::factory()->create();
        $staf->assignRole(Roles::STAF);
        Sanctum::actingAs($staf);

        $team = Team::factory()->create(['field_id' => $this->field->id]);
        $member = User::factory()->create(['team_id' => $team->id]);

        $this->getJson("/api/admin/organization/teams/{$team->id}/members")->assertForbidden();
        $this->postJson("/api/admin/organization/teams/{$team->id}/members", ['user_ids' => [$member->id]])
            ->assertForbidden();
        $this->deleteJson("/api/admin/organization/teams/{$team->id}/members/{$member->id}")
            ->assertForbidden();
    }
}
