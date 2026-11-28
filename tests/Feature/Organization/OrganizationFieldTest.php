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
}
