<?php

namespace Tests\Feature\Organization;

use App\Support\Constants\Roles;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OrganizationPermissionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_only_admin_has_organization_manage(): void
    {
        $this->assertTrue(Role::findByName(Roles::ADMIN)->hasPermissionTo('organization.manage'));
        $this->assertFalse(Role::findByName(Roles::KEPALA_BIDANG)->hasPermissionTo('organization.manage'));
        $this->assertFalse(Role::findByName(Roles::KEPALA_TIM)->hasPermissionTo('organization.manage'));
        $this->assertFalse(Role::findByName(Roles::STAF)->hasPermissionTo('organization.manage'));
    }
}
