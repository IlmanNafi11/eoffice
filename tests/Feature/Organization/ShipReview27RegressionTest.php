<?php

namespace Tests\Feature\Organization;

use App\Domains\Wfh\Models\WfhTeamReport;
use App\Models\Field;
use App\Models\Team;
use App\Models\User;
use App\Support\Constants\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Ship review #27 regression guards. Every test in this class must fail on
 * the pre-fix code and pass once the root cause is removed.
 */
class ShipReview27RegressionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Field $field;

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('db:seed', ['--class' => 'RolePermissionSeeder']);
        $this->artisan('db:seed', ['--class' => 'SettingsSeeder']);

        $this->admin = User::factory()->create();
        $this->admin->assignRole(Roles::ADMIN);
        Sanctum::actingAs($this->admin);

        $this->field = Field::factory()->create(['name' => 'Bidang Aplikasi Dan Informatika']);
    }

    // === R1: detail payload must carry the real is_leader flag ===

    public function test_team_detail_marks_the_actual_leader(): void
    {
        $team = Team::factory()->create(['field_id' => $this->field->id]);
        $leader = User::factory()->create(['team_id' => $team->id]);
        $member = User::factory()->create(['team_id' => $team->id]);
        $team->update(['leader_id' => $leader->id]);

        $flags = $this->getJson("/api/admin/organization/teams/{$team->id}")
            ->assertOk()
            ->collect('data.members')
            ->mapWithKeys(fn (array $row) => [$row['id'] => $row['is_leader']]);

        $this->assertTrue($flags[$leader->id], 'the leader row must carry is_leader=true');
        $this->assertFalse($flags[$member->id], 'a plain member must carry is_leader=false');
    }

    // === R2: archived reports stay readable after their team is soft-deleted ===

    public function test_field_head_can_read_an_archived_report_of_a_soft_deleted_team(): void
    {
        [$report, $fieldHead] = $this->archivedReport();

        Sanctum::actingAs($fieldHead);

        $this->getJson("/api/admin/wfh/team-reports/{$report->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $report->id)
            ->assertJsonPath('data.team.id', $report->team_id)
            ->assertJsonPath('data.team.name', $report->team->name);
    }

    public function test_field_head_can_list_an_archived_report_of_a_soft_deleted_team(): void
    {
        [$report, $fieldHead] = $this->archivedReport();

        Sanctum::actingAs($fieldHead);

        $ids = $this->getJson('/api/admin/wfh/team-reports')
            ->assertOk()
            ->collect('data.*.id');

        $this->assertContains($report->id, $ids->all());
    }

    // === R3: trashed team ids must never reach users.team_id ===

    public function test_user_update_rejects_a_soft_deleted_team(): void
    {
        $user = User::factory()->create(['team_id' => null]);
        $team = Team::factory()->create(['field_id' => $this->field->id]);
        $oldTeamId = $team->id;
        $team->delete();

        $this->putJson("/api/admin/users/{$user->id}", ['team_id' => $oldTeamId])
            ->assertStatus(422)
            ->assertJsonValidationErrors('team_id');

        $this->assertNull($user->fresh()->team_id);
    }

    public function test_user_create_rejects_a_soft_deleted_team(): void
    {
        $team = Team::factory()->create(['field_id' => $this->field->id]);
        $teamId = $team->id;
        $team->delete();

        $this->postJson('/api/admin/users', [
            'name' => 'User Tim Mati',
            'nip' => '198001012099011001',
            'email' => 'tim-mati@example.test',
            'team_id' => $teamId,
            'roles' => ['staf'],
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('team_id');

        $this->assertDatabaseMissing('users', ['email' => 'tim-mati@example.test']);
    }

    // === R4: every boolean shape deactivates, revokes and demotes ===

    public function test_deactivating_with_zero_string_revokes_tokens_and_demotes_the_leader(): void
    {
        $team = Team::factory()->create(['field_id' => $this->field->id]);
        $leader = User::factory()->create(['team_id' => $team->id]);
        $leader->createToken('probe');
        $team->update(['leader_id' => $leader->id]);

        $this->putJson("/api/admin/users/{$leader->id}", ['is_active' => '0'])
            ->assertOk();

        $this->assertFalse((bool) $leader->fresh()->is_active);
        $this->assertSame(0, $leader->tokens()->count());
        $this->assertNull($team->fresh()->leader_id);
    }

    // === R5: non-scalar picker ids are 422, never 500 ===

    public function test_team_create_rejects_a_non_numeric_leader_id(): void
    {
        $this->postJson('/api/admin/organization/teams', [
            'name' => 'Tim Invalid',
            'leader_id' => 'bukan-angka',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('leader_id');

        $this->assertDatabaseMissing('teams', ['name' => 'Tim Invalid']);
    }

    public function test_bulk_assign_rejects_an_array_member_id(): void
    {
        $team = Team::factory()->create(['field_id' => $this->field->id]);

        $this->postJson("/api/admin/organization/teams/{$team->id}/members", [
            'user_ids' => [[$this->admin->id]],
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('user_ids.0');
    }

    public function test_bulk_assign_caps_the_batch_size(): void
    {
        $team = Team::factory()->create(['field_id' => $this->field->id]);
        $ids = User::factory()->count(101)->create()->pluck('id')->all();

        $this->postJson("/api/admin/organization/teams/{$team->id}/members", ['user_ids' => $ids])
            ->assertStatus(422)
            ->assertJsonValidationErrors('user_ids');

        $this->assertSame(0, $team->fresh()->members()->count());
    }

    // === R6 + test-engineer G2: all-or-nothing mixed batch ===

    public function test_mixed_bulk_assign_applies_nothing_when_one_id_is_invalid(): void
    {
        $target = Team::factory()->create(['field_id' => $this->field->id]);
        $oldTeam = Team::factory()->create(['field_id' => $this->field->id]);
        $valid = User::factory()->create(['team_id' => $oldTeam->id]);

        $this->postJson("/api/admin/organization/teams/{$target->id}/members", [
            'user_ids' => [$valid->id, 999999],
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('user_ids.1');

        $this->assertSame($oldTeam->id, $valid->fresh()->team_id);
        $this->assertSame(0, $target->fresh()->members()->count());
    }

    // === R7: a leader can be released from their team ===

    public function test_team_update_can_clear_the_leader_and_the_user_keeps_membership(): void
    {
        $team = Team::factory()->create(['field_id' => $this->field->id]);
        $leader = User::factory()->create(['team_id' => $team->id]);
        $team->update(['leader_id' => $leader->id]);

        $this->putJson("/api/admin/organization/teams/{$team->id}", [
            'name' => $team->name,
            'leader_id' => null,
        ])
            ->assertOk()
            ->assertJsonPath('data.leader_id', null);

        $this->assertNull($team->fresh()->leader_id);
        $this->assertSame($team->id, $leader->fresh()->team_id);
    }

    // === Security: search wildcards are escaped ===

    public function test_user_picker_treats_percent_as_a_literal_character(): void
    {
        $plain = User::factory()->create(['name' => 'Sari Dewi', 'team_id' => null]);
        Team::factory()->create(['field_id' => $this->field->id]);
        $literal = User::factory()->create(['name' => 'Sari% Dewi', 'team_id' => null]);

        $ids = $this->getJson('/api/users?q='.urlencode('%'))
            ->assertOk()
            ->collect('data.*.id')
            ->all();

        $this->assertContains($literal->id, $ids);
        $this->assertNotContains($plain->id, $ids);
    }

    // === Security: organization.manage is lockout-critical on the admin role ===

    public function test_admin_role_cannot_lose_organization_manage(): void
    {
        $adminRole = Role::findByName(Roles::ADMIN, 'web');

        $this->putJson("/api/admin/roles/{$adminRole->id}/permissions", [
            'permissions' => ['role.manage', 'permission.manage', 'user.manage'],
        ])
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        $this->assertTrue($adminRole->fresh()->hasPermissionTo('organization.manage'));
    }

    /** @return array{0: WfhTeamReport, 1: User} */
    private function archivedReport(): array
    {
        $team = Team::factory()->create(['field_id' => $this->field->id]);
        $creator = User::factory()->create(['team_id' => $team->id]);
        $creator->assignRole(Roles::ADMIN);

        $report = WfhTeamReport::factory()->status('pending')->create([
            'team_id' => $team->id,
            'report_date' => now()->toDateString(),
            'created_by' => $creator->id,
        ]);

        // The field head of the team's own field: a member of a sibling team
        // in the same field, exactly the actor `TeamReportScope` lets read
        // sibling-team reports.
        $siblingTeam = Team::factory()->create(['field_id' => $this->field->id]);
        $fieldHead = User::factory()->create(['team_id' => $siblingTeam->id]);
        $fieldHead->assignRole(Roles::KEPALA_BIDANG);
        $this->field->update(['head_id' => $fieldHead->id]);

        $team->delete();

        return [$report, $fieldHead];
    }

    // === Security Medium #1: writes obey the same visibility as the pickers ===

    public function test_bulk_assign_rejects_a_user_outside_the_callers_field(): void
    {
        $otherField = Field::factory()->create();
        $otherTeam = Team::factory()->create(['field_id' => $otherField->id]);
        $outsider = User::factory()->create(['team_id' => $otherTeam->id]);

        $manager = User::factory()->create(['team_id' => null]);
        $manager->assignRole(Roles::KEPALA_BIDANG);
        $manager->givePermissionTo('organization.manage');
        Sanctum::actingAs($manager);

        $team = Team::factory()->create(['field_id' => $this->field->id]);

        $this->postJson("/api/admin/organization/teams/{$team->id}/members", [
            'user_ids' => [$outsider->id],
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('user_ids.0');

        $this->assertSame($otherTeam->id, $outsider->fresh()->team_id);
    }

    public function test_team_create_rejects_a_leader_outside_the_callers_field(): void
    {
        $otherField = Field::factory()->create();
        $otherTeam = Team::factory()->create(['field_id' => $otherField->id]);
        $outsider = User::factory()->create(['team_id' => $otherTeam->id]);

        $manager = User::factory()->create(['team_id' => null]);
        $manager->assignRole(Roles::KEPALA_BIDANG);
        $manager->givePermissionTo('organization.manage');
        Sanctum::actingAs($manager);

        $this->postJson('/api/admin/organization/teams', [
            'name' => 'Tim Silang Bidang',
            'leader_id' => $outsider->id,
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('leader_id');

        $this->assertSame($otherTeam->id, $outsider->fresh()->team_id);
        $this->assertDatabaseMissing('teams', ['name' => 'Tim Silang Bidang']);
    }

    public function test_team_update_rejects_a_leader_outside_the_callers_field(): void
    {
        $otherField = Field::factory()->create();
        $otherTeam = Team::factory()->create(['field_id' => $otherField->id]);
        $outsider = User::factory()->create(['team_id' => $otherTeam->id]);

        $manager = User::factory()->create(['team_id' => null]);
        $manager->assignRole(Roles::KEPALA_BIDANG);
        $manager->givePermissionTo('organization.manage');
        Sanctum::actingAs($manager);

        $team = Team::factory()->create(['field_id' => $this->field->id]);

        $this->putJson("/api/admin/organization/teams/{$team->id}", [
            'leader_id' => $outsider->id,
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('leader_id');

        $this->assertSame($otherTeam->id, $outsider->fresh()->team_id);
    }

    public function test_field_update_rejects_a_head_outside_the_callers_field(): void
    {
        $otherField = Field::factory()->create();
        $otherTeam = Team::factory()->create(['field_id' => $otherField->id]);
        $outsider = User::factory()->create(['team_id' => $otherTeam->id]);

        $manager = User::factory()->create(['team_id' => null]);
        $manager->assignRole(Roles::KEPALA_BIDANG);
        $manager->givePermissionTo('organization.manage');
        Sanctum::actingAs($manager);

        $this->putJson('/api/admin/organization/field', [
            'name' => 'Bidang Baru',
            'head_id' => $outsider->id,
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('head_id');

        $this->assertSame($otherTeam->id, $outsider->fresh()->team_id);
    }
}
