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
 * Uniform list sort for the admin team endpoints (SPEC sort-by): the team
 * list, the member list and the detail payload's `members[]` all accept
 * `sort=name` with `direction` and fall back silently to `name` asc.
 */
class TeamSortTest extends TestCase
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

        $this->field = Field::factory()->create();
    }

    /**
     * Three teams whose creation order differs from the alphabetical order.
     *
     * @return list<Team>
     */
    private function teamsInCreationOrder(): array
    {
        return [
            Team::factory()->create(['field_id' => $this->field->id, 'name' => 'Tim Wulan']),
            Team::factory()->create(['field_id' => $this->field->id, 'name' => 'Tim Budi']),
            Team::factory()->create(['field_id' => $this->field->id, 'name' => 'Tim Dewi']),
        ];
    }

    /**
     * @param  list<array{id: int}>  $rows
     * @param  list<int>  $expected
     */
    private function assertRelativeOrder(array $rows, array $expected): void
    {
        $actual = array_values(array_intersect(array_column($rows, 'id'), $expected));

        $this->assertSame($expected, $actual);
    }

    public function test_admin_index_sorts_team_name_descending(): void
    {
        [$wulan, $budi, $dewi] = $this->teamsInCreationOrder();

        $response = $this->getJson('/api/admin/organization/teams?sort=name&direction=desc')->assertOk();

        $this->assertRelativeOrder($response->json('data'), [$wulan->id, $dewi->id, $budi->id]);
    }

    public function test_admin_index_without_params_defaults_to_name_ascending(): void
    {
        [$wulan, $budi, $dewi] = $this->teamsInCreationOrder();

        $response = $this->getJson('/api/admin/organization/teams')->assertOk();

        $this->assertRelativeOrder($response->json('data'), [$budi->id, $dewi->id, $wulan->id]);
    }

    public function test_admin_index_unknown_sort_falls_back_to_default_ascending(): void
    {
        [$wulan, $budi, $dewi] = $this->teamsInCreationOrder();

        $response = $this->getJson('/api/admin/organization/teams?sort=field_id')->assertOk();

        $this->assertRelativeOrder($response->json('data'), [$budi->id, $dewi->id, $wulan->id]);
    }

    public function test_admin_index_unknown_direction_keeps_valid_sort_with_default_direction(): void
    {
        [$wulan, $budi, $dewi] = $this->teamsInCreationOrder();

        $response = $this->getJson('/api/admin/organization/teams?sort=name&direction=upwards')->assertOk();

        $this->assertRelativeOrder($response->json('data'), [$budi->id, $dewi->id, $wulan->id]);
    }

    public function test_admin_index_equal_names_break_ties_by_id_ascending(): void
    {
        $first = Team::factory()->create(['field_id' => $this->field->id, 'name' => 'Tim Andi']);
        $second = Team::factory()->create(['field_id' => $this->field->id, 'name' => 'Tim Andi']);

        $response = $this->getJson('/api/admin/organization/teams?sort=name&direction=desc')->assertOk();

        $this->assertRelativeOrder($response->json('data'), [$first->id, $second->id]);
    }

    /**
     * Members whose creation order differs from the alphabetical order.
     *
     * @return array{0: Team, 1: User, 2: User, 3: User}
     */
    private function teamWithMembers(): array
    {
        $team = Team::factory()->create(['field_id' => $this->field->id, 'name' => 'Tim Sortir']);

        $wulan = User::factory()->create(['team_id' => $team->id, 'name' => 'Wulan']);
        $budi = User::factory()->create(['team_id' => $team->id, 'name' => 'Budi']);
        $dewi = User::factory()->create(['team_id' => $team->id, 'name' => 'Dewi']);

        return [$team, $wulan, $budi, $dewi];
    }

    public function test_members_index_sorts_name_descending(): void
    {
        [$team, $wulan, $budi, $dewi] = $this->teamWithMembers();

        $response = $this->getJson("/api/admin/organization/teams/{$team->id}/members?sort=name&direction=desc")
            ->assertOk();

        $this->assertRelativeOrder($response->json('data'), [$wulan->id, $dewi->id, $budi->id]);
    }

    public function test_members_index_without_params_defaults_to_name_ascending(): void
    {
        [$team, $wulan, $budi, $dewi] = $this->teamWithMembers();

        $response = $this->getJson("/api/admin/organization/teams/{$team->id}/members")->assertOk();

        $this->assertRelativeOrder($response->json('data'), [$budi->id, $dewi->id, $wulan->id]);
    }

    public function test_detail_sorts_members_descending(): void
    {
        [$team, $wulan, $budi, $dewi] = $this->teamWithMembers();

        $response = $this->getJson("/api/admin/organization/teams/{$team->id}?sort=name&direction=desc")
            ->assertOk();

        $this->assertRelativeOrder($response->json('data.members'), [$wulan->id, $dewi->id, $budi->id]);
    }

    public function test_detail_without_params_defaults_to_members_name_ascending(): void
    {
        [$team, $wulan, $budi, $dewi] = $this->teamWithMembers();

        $response = $this->getJson("/api/admin/organization/teams/{$team->id}")->assertOk();

        $this->assertRelativeOrder($response->json('data.members'), [$budi->id, $dewi->id, $wulan->id]);
    }

    public function test_detail_unknown_sort_falls_back_to_members_name_ascending(): void
    {
        [$team, $wulan, $budi, $dewi] = $this->teamWithMembers();

        $response = $this->getJson("/api/admin/organization/teams/{$team->id}?sort=email")->assertOk();

        $this->assertRelativeOrder($response->json('data.members'), [$budi->id, $dewi->id, $wulan->id]);
    }

    public function test_detail_equal_member_names_break_ties_by_id_ascending(): void
    {
        $team = Team::factory()->create(['field_id' => $this->field->id]);
        $first = User::factory()->create(['team_id' => $team->id, 'name' => 'Andi']);
        $second = User::factory()->create(['team_id' => $team->id, 'name' => 'Andi']);

        $response = $this->getJson("/api/admin/organization/teams/{$team->id}?sort=name&direction=desc")
            ->assertOk();

        $this->assertRelativeOrder($response->json('data.members'), [$first->id, $second->id]);
    }

    public function test_members_index_unknown_sort_falls_back_to_name_ascending(): void
    {
        [$team, $wulan, $budi, $dewi] = $this->teamWithMembers();

        // membersIndex resolves independently of the detail/list endpoints,
        // so its own fallback needs its own guard against a copied default.
        $response = $this->getJson("/api/admin/organization/teams/{$team->id}/members?sort=email&direction=desc")
            ->assertOk();

        $this->assertRelativeOrder($response->json('data'), [$budi->id, $dewi->id, $wulan->id]);
    }

    public function test_detail_unknown_direction_keeps_name_with_ascending_default(): void
    {
        [$team, $wulan, $budi, $dewi] = $this->teamWithMembers();

        $response = $this->getJson("/api/admin/organization/teams/{$team->id}?sort=name&direction=DESC")
            ->assertOk();

        $this->assertRelativeOrder($response->json('data.members'), [$budi->id, $dewi->id, $wulan->id]);
    }

    public function test_array_sort_payload_falls_back_with_200(): void
    {
        [$team, $wulan, $budi, $dewi] = $this->teamWithMembers();

        // These endpoints carry no validation, so this guards the resolver's
        // is_string guard through the real HTTP stack.
        $this->getJson('/api/admin/organization/teams?sort[]=name&direction[]=asc')->assertOk();

        $members = $this->getJson("/api/admin/organization/teams/{$team->id}/members?sort[]=name")->assertOk();
        $this->assertRelativeOrder($members->json('data'), [$budi->id, $dewi->id, $wulan->id]);
    }
}
