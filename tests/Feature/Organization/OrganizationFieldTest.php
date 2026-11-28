<?php

namespace Tests\Feature\Organization;

use App\Models\Field;
use App\Models\Team;
use App\Models\User;
use App\Support\Constants\Roles;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OrganizationFieldTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_admin_can_read_and_update_the_field(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Roles::ADMIN);
        Sanctum::actingAs($admin);

        $field = Field::factory()->create(['name' => 'Bidang Aplikasi Dan Informatika']);
        Team::factory()->count(2)->create(['field_id' => $field->id]);
        $head = User::factory()->create();

        $this->getJson('/api/admin/organization/field')
            ->assertOk()
            ->assertJsonPath('data.name', 'Bidang Aplikasi Dan Informatika')
            ->assertJsonPath('data.head', null)
            ->assertJsonPath('data.teams_count', 2);

        $this->putJson('/api/admin/organization/field', [
            'name' => 'Bidang Aplikasi Dan Informatika',
            'head_id' => $head->id,
        ])
            ->assertOk()
            ->assertJsonPath('data.head_id', $head->id)
            ->assertJsonPath('data.head.id', $head->id)
            ->assertJsonPath('data.head.name', $head->name)
            ->assertJsonPath('data.teams_count', 2);

        $this->assertDatabaseHas('fields', ['id' => $field->id, 'head_id' => $head->id]);
    }

    public function test_non_admin_cannot_access_field_endpoints(): void
    {
        $staf = User::factory()->create();
        $staf->assignRole(Roles::STAF);
        Sanctum::actingAs($staf);

        Field::factory()->create();

        $this->getJson('/api/admin/organization/field')->assertForbidden();
        $this->putJson('/api/admin/organization/field', ['name' => 'X'])->assertForbidden();
    }

    public function test_guest_is_rejected_on_every_organization_route(): void
    {
        Field::factory()->create();
        $team = Team::factory()->create();

        $this->getJson('/api/admin/organization/field')->assertUnauthorized();
        $this->getJson('/api/admin/organization/teams')->assertUnauthorized();
        $this->postJson('/api/admin/organization/teams', ['name' => 'X'])->assertUnauthorized();
        $this->putJson("/api/admin/organization/teams/{$team->id}", ['name' => 'X'])->assertUnauthorized();
        $this->getJson("/api/admin/organization/teams/{$team->id}")->assertUnauthorized();
        $this->deleteJson("/api/admin/organization/teams/{$team->id}")->assertUnauthorized();
        $this->getJson("/api/admin/organization/teams/{$team->id}/members")->assertUnauthorized();
        $this->postJson("/api/admin/organization/teams/{$team->id}/members", ['user_ids' => [1]])
            ->assertUnauthorized();
        $this->deleteJson("/api/admin/organization/teams/{$team->id}/members/1")
            ->assertUnauthorized();
    }

    public function test_empty_fields_table_returns_friendly_404_on_show_and_update(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Roles::ADMIN);
        Sanctum::actingAs($admin);

        $this->assertSame(0, Field::count());

        $this->getJson('/api/admin/organization/field')
            ->assertNotFound()
            ->assertJsonPath('message', 'Bidang tidak ditemukan.');

        $this->putJson('/api/admin/organization/field', ['name' => 'Bidang Baru'])
            ->assertNotFound()
            ->assertJsonPath('message', 'Bidang tidak ditemukan.');
    }

    public function test_update_clears_the_head_when_head_id_is_null(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Roles::ADMIN);
        Sanctum::actingAs($admin);

        $head = User::factory()->create();
        Field::factory()->create(['head_id' => $head->id]);

        $this->putJson('/api/admin/organization/field', [
            'name' => 'Bidang Aplikasi Dan Informatika',
            'head_id' => null,
        ])
            ->assertOk()
            ->assertJsonPath('data.head_id', null)
            ->assertJsonPath('data.head', null);
    }

    public function test_validation_rejects_missing_name_and_unknown_head(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Roles::ADMIN);
        Sanctum::actingAs($admin);

        Field::factory()->create();

        $this->putJson('/api/admin/organization/field', ['head_id' => 999])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'head_id']);

        $this->putJson('/api/admin/organization/field', ['name' => str_repeat('a', 256)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name']);
    }

    public function test_head_must_be_an_active_non_deleted_user(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Roles::ADMIN);
        Sanctum::actingAs($admin);

        Field::factory()->create();
        $inactive = User::factory()->create(['is_active' => false]);
        $trashed = User::factory()->create();
        $trashed->delete();

        foreach ([$inactive, $trashed] as $candidate) {
            $this->putJson('/api/admin/organization/field', [
                'name' => 'Bidang Aplikasi Dan Informatika',
                'head_id' => $candidate->id,
            ])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['head_id']);
        }
    }

    public function test_renaming_to_a_name_used_by_another_live_field_is_rejected(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Roles::ADMIN);
        Sanctum::actingAs($admin);

        Field::factory()->create(['name' => 'Bidang Aplikasi Dan Informatika']);
        Field::factory()->create(['name' => 'Bidang Lain']);

        $this->putJson('/api/admin/organization/field', ['name' => 'Bidang Lain'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name']);
    }

    public function test_saving_an_unchanged_field_does_not_bump_updated_at(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Roles::ADMIN);
        Sanctum::actingAs($admin);

        $field = Field::factory()->create(['name' => 'Bidang Aplikasi Dan Informatika']);
        $field->forceFill(['updated_at' => now()->subDay()])->saveQuietly();
        $before = $field->fresh()->updated_at;

        $this->putJson('/api/admin/organization/field', ['name' => 'Bidang Aplikasi Dan Informatika'])
            ->assertOk();

        $this->assertTrue($before->equalTo($field->fresh()->updated_at));
    }
}
