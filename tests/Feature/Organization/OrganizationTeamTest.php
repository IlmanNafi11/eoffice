<?php

namespace Tests\Feature\Organization;

use App\Domains\Wfh\Models\WfhTeamReport;
use App\Models\Field;
use App\Models\Team;
use App\Models\User;
use App\Support\Constants\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Admin team CRUD (plan Task 8): create/show/update/delete with a soft delete
 * that keeps WFH report archive intact.
 */
class OrganizationTeamTest extends TestCase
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

    public function test_create_team_binds_singleton_field_and_moves_leader_into_team(): void
    {
        $oldTeam = Team::factory()->create(['field_id' => $this->field->id]);
        $leader = User::factory()->create(['team_id' => $oldTeam->id]);
        $oldTeam->update(['leader_id' => $leader->id]);

        $response = $this->postJson('/api/admin/organization/teams', [
            'name' => 'Tim Infrastruktur',
            'leader_id' => $leader->id,
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.name', 'Tim Infrastruktur')
            ->assertJsonPath('data.field_id', $this->field->id)
            ->assertJsonPath('data.leader_id', $leader->id)
            ->assertJsonPath('data.leader_name', $leader->name)
            ->assertJsonPath('data.members_count', 1);

        $teamId = $response->json('data.id');

        // A request-supplied field_id is ignored: the singleton field wins.
        $this->assertDatabaseHas('teams', ['id' => $teamId, 'field_id' => $this->field->id]);

        // Leader became the first member; the old team lost its leader.
        $this->assertSame($teamId, $leader->fresh()->team_id);
        $this->assertNull($oldTeam->fresh()->leader_id);
    }

    public function test_create_ignores_field_id_sent_by_the_client(): void
    {
        $otherField = Field::factory()->create();

        $response = $this->postJson('/api/admin/organization/teams', [
            'name' => 'Tim Lain',
            'field_id' => $otherField->id,
        ]);

        $response->assertCreated()->assertJsonPath('data.field_id', $this->field->id);
    }

    public function test_duplicate_live_team_name_is_rejected_but_soft_deleted_name_is_reusable(): void
    {
        Team::factory()->create(['name' => 'Tim Operasional', 'field_id' => $this->field->id]);

        $this->postJson('/api/admin/organization/teams', ['name' => 'Tim Operasional'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('name');

        // Soft-deleted names are reusable — import maps teams by name.
        Team::factory()->create(['name' => 'Tim Arsip', 'field_id' => $this->field->id])->delete();

        $this->postJson('/api/admin/organization/teams', ['name' => 'Tim Arsip'])
            ->assertCreated();
    }

    public function test_update_renames_team_and_moves_a_leader_from_another_team(): void
    {
        $team = Team::factory()->create(['name' => 'Tim Lama', 'field_id' => $this->field->id]);
        $otherTeam = Team::factory()->create(['field_id' => $this->field->id]);
        $newLeader = User::factory()->create(['team_id' => $otherTeam->id]);
        $otherTeam->update(['leader_id' => $newLeader->id]);

        $this->putJson("/api/admin/organization/teams/{$team->id}", [
            'name' => 'Tim Baru',
            'leader_id' => $newLeader->id,
        ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Tim Baru')
            ->assertJsonPath('data.leader_id', $newLeader->id);

        $this->assertSame($team->id, $newLeader->fresh()->team_id);
        $this->assertNull($otherTeam->fresh()->leader_id);
        $this->assertSame($newLeader->id, $team->fresh()->leader_id);
    }

    public function test_update_rejects_duplicate_name_of_another_live_team(): void
    {
        Team::factory()->create(['name' => 'Tim Terpakai', 'field_id' => $this->field->id]);
        $team = Team::factory()->create(['name' => 'Tim Sendiri', 'field_id' => $this->field->id]);

        $this->putJson("/api/admin/organization/teams/{$team->id}", ['name' => 'Tim Terpakai'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('name');

        // Keeping its own name is not a duplicate.
        $this->putJson("/api/admin/organization/teams/{$team->id}", ['name' => 'Tim Sendiri'])
            ->assertOk();
    }

    public function test_soft_delete_keeps_wfh_reports_and_detaches_members(): void
    {
        $team = Team::factory()->create(['field_id' => $this->field->id]);
        $leader = User::factory()->create(['team_id' => $team->id]);
        $member = User::factory()->create(['team_id' => $team->id]);
        $team->update(['leader_id' => $leader->id]);

        $report = WfhTeamReport::factory()->create(['team_id' => $team->id]);

        $this->deleteJson("/api/admin/organization/teams/{$team->id}")->assertNoContent();

        $this->assertSoftDeleted('teams', ['id' => $team->id]);
        $this->assertDatabaseHas('wfh_team_reports', ['id' => $report->id, 'team_id' => $team->id]);
        $this->assertNull($leader->fresh()->team_id);
        $this->assertNull($member->fresh()->team_id);
    }

    public function test_show_returns_team_with_leader_name_and_member_count(): void
    {
        $team = Team::factory()->create(['field_id' => $this->field->id]);
        $leader = User::factory()->create(['team_id' => $team->id]);
        User::factory()->create(['team_id' => $team->id]);
        $team->update(['leader_id' => $leader->id]);

        $this->getJson("/api/admin/organization/teams/{$team->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $team->id)
            ->assertJsonPath('data.leader_name', $leader->name)
            ->assertJsonPath('data.members_count', 2);
    }

    public function test_index_lists_live_teams_with_member_counts(): void
    {
        $team = Team::factory()->create(['field_id' => $this->field->id]);
        User::factory()->create(['team_id' => $team->id]);
        Team::factory()->create(['field_id' => $this->field->id])->delete();

        $this->getJson('/api/admin/organization/teams')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $team->id)
            ->assertJsonPath('data.0.members_count', 1);
    }

    public function test_soft_deleted_team_is_not_shown_or_updatable(): void
    {
        $team = Team::factory()->create(['field_id' => $this->field->id]);
        $team->delete();

        $this->getJson("/api/admin/organization/teams/{$team->id}")->assertNotFound();
        $this->putJson("/api/admin/organization/teams/{$team->id}", ['name' => 'X'])->assertNotFound();
        $this->deleteJson("/api/admin/organization/teams/{$team->id}")->assertNotFound();
    }

    public function test_staf_cannot_reach_team_crud(): void
    {
        $staf = User::factory()->create();
        $staf->assignRole(Roles::STAF);
        Sanctum::actingAs($staf);

        $team = Team::factory()->create(['field_id' => $this->field->id]);

        $this->getJson('/api/admin/organization/teams')->assertForbidden();
        $this->postJson('/api/admin/organization/teams', ['name' => 'Tim X'])->assertForbidden();
        $this->getJson("/api/admin/organization/teams/{$team->id}")->assertForbidden();
        $this->putJson("/api/admin/organization/teams/{$team->id}", ['name' => 'Tim Y'])->assertForbidden();
        $this->deleteJson("/api/admin/organization/teams/{$team->id}")->assertForbidden();
    }

    public function test_leader_and_member_ids_must_be_active_non_deleted_users(): void
    {
        $inactive = User::factory()->create(['is_active' => false]);
        $trashed = User::factory()->create();
        $trashed->delete();

        foreach ([$inactive, $trashed] as $candidate) {
            $this->postJson('/api/admin/organization/teams', [
                'name' => 'Tim Uji',
                'leader_id' => $candidate->id,
            ])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['leader_id']);

            $team = Team::factory()->create(['field_id' => $this->field->id]);

            $this->putJson("/api/admin/organization/teams/{$team->id}", [
                'name' => 'Tim Uji',
                'leader_id' => $candidate->id,
            ])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['leader_id']);

            $this->postJson("/api/admin/organization/teams/{$team->id}/members", [
                'user_ids' => [$candidate->id],
            ])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['user_ids.0']);
        }
    }

    public function test_members_store_rejects_empty_and_duplicate_free_input(): void
    {
        $team = Team::factory()->create(['field_id' => $this->field->id]);
        $member = User::factory()->create();

        $this->postJson("/api/admin/organization/teams/{$team->id}/members", ['user_ids' => []])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['user_ids']);

        // Duplicates are accepted and deduplicated by the service: one row,
        // no error.
        $this->postJson("/api/admin/organization/teams/{$team->id}/members", [
            'user_ids' => [$member->id, $member->id],
        ])->assertOk();

        $this->assertSame($team->id, $member->fresh()->team_id);
    }

    public function test_index_orders_teams_by_name(): void
    {
        Team::factory()->create(['name' => 'Tim C', 'field_id' => $this->field->id]);
        Team::factory()->create(['name' => 'Tim A', 'field_id' => $this->field->id]);
        Team::factory()->create(['name' => 'Tim B', 'field_id' => $this->field->id]);

        $this->getJson('/api/admin/organization/teams')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Tim A')
            ->assertJsonPath('data.1.name', 'Tim B')
            ->assertJsonPath('data.2.name', 'Tim C');
    }

    public function test_index_and_members_exclude_soft_deleted_users(): void
    {
        $team = Team::factory()->create(['field_id' => $this->field->id]);
        $member = User::factory()->create(['team_id' => $team->id]);
        $trashed = User::factory()->create(['team_id' => $team->id]);
        $trashed->delete();

        $this->getJson('/api/admin/organization/teams')
            ->assertOk()
            ->assertJsonPath('data.0.members_count', 1);

        $this->getJson("/api/admin/organization/teams/{$team->id}/members")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $member->id);
    }

    public function test_creating_a_team_without_any_field_row_fails_friendly(): void
    {
        $this->field->delete();
        $this->assertSame(0, Field::count());

        $this->postJson('/api/admin/organization/teams', ['name' => 'Tim Yatim'])
            ->assertStatus(404);
    }
}
