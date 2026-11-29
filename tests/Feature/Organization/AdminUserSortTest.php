<?php

namespace Tests\Feature\Organization;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Uniform list sort for the admin user list (SPEC sort-by): `sort` and
 * `direction` query params reorder the list against a controller whitelist
 * and invalid input falls back silently to the default (`name` asc).
 */
class AdminUserSortTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    /**
     * Admin actor plus three users whose creation order deliberately differs
     * from the alphabetical order (Wulan, Budi, Dewi -> Budi, Dewi, Wulan).
     *
     * @return array{0: User, 1: User, 2: User}
     */
    private function adminWithUsers(): array
    {
        $admin = User::factory()->create([
            'name' => 'Wulan',
            'must_change_password' => false,
            'is_active' => true,
        ]);
        $admin->assignRole('admin');

        $budi = User::factory()->create(['name' => 'Budi']);
        $dewi = User::factory()->create(['name' => 'Dewi']);

        return [$admin, $budi, $dewi];
    }

    public function test_index_sorts_name_descending(): void
    {
        [$admin, $budi, $dewi] = $this->adminWithUsers();
        Sanctum::actingAs($admin);

        $response = $this->getJson('/api/admin/users?sort=name&direction=desc')->assertOk();

        $this->assertRelativeOrder($response->json('data'), [$admin->id, $dewi->id, $budi->id]);
    }

    public function test_index_without_params_defaults_to_name_ascending(): void
    {
        [$admin, $budi, $dewi] = $this->adminWithUsers();
        Sanctum::actingAs($admin);

        $response = $this->getJson('/api/admin/users')->assertOk();

        $this->assertRelativeOrder($response->json('data'), [$budi->id, $dewi->id, $admin->id]);
    }

    public function test_index_unknown_sort_falls_back_to_default_ascending(): void
    {
        [$admin, $budi, $dewi] = $this->adminWithUsers();
        Sanctum::actingAs($admin);

        $response = $this->getJson('/api/admin/users?sort=password')->assertOk();

        $this->assertRelativeOrder($response->json('data'), [$budi->id, $dewi->id, $admin->id]);
    }

    public function test_index_unknown_direction_keeps_valid_sort_with_default_direction(): void
    {
        [$admin, $budi, $dewi] = $this->adminWithUsers();
        Sanctum::actingAs($admin);

        $response = $this->getJson('/api/admin/users?sort=name&direction=upwards')->assertOk();

        $this->assertRelativeOrder($response->json('data'), [$budi->id, $dewi->id, $admin->id]);
    }

    public function test_index_equal_names_break_ties_by_id_ascending(): void
    {
        $admin = User::factory()->create([
            'name' => 'Wulan',
            'must_change_password' => false,
            'is_active' => true,
        ]);
        $admin->assignRole('admin');

        $first = User::factory()->create(['name' => 'Andi']);
        $second = User::factory()->create(['name' => 'Andi']);
        Sanctum::actingAs($admin);

        // `per_page` keeps both same-name rows on the first page so the
        // tie-break stays observable regardless of seeded row count.
        $response = $this->getJson('/api/admin/users?sort=name&direction=asc&per_page=100')->assertOk();

        $this->assertRelativeOrder($response->json('data'), [$first->id, $second->id]);
    }

    /** Ship review #28: validation must never 4xx on sort input — the
     *  resolver owns the fallback (SPEC: invalid input falls back with 200,
     *  never 422). An array payload previously failed the `string` rule. */
    public function test_index_array_sort_falls_back_with_200(): void
    {
        [$admin, $budi, $dewi] = $this->adminWithUsers();
        Sanctum::actingAs($admin);

        $response = $this->getJson('/api/admin/users?sort[]=name&direction[]=asc')->assertOk();

        $this->assertRelativeOrder($response->json('data'), [$budi->id, $dewi->id, $admin->id]);
    }

    /** SPEC sort-by mandated coverage: sorting an empty result must stay a
     *  200 with an empty list, never a 500. */
    public function test_index_sorts_empty_result_with_200(): void
    {
        [$admin] = $this->adminWithUsers();
        Sanctum::actingAs($admin);

        $this->getJson('/api/admin/users?sort=name&direction=asc&page=99')
            ->assertStatus(200)
            ->assertJsonPath('data', []);
    }

    /**
     * Assert the given ids appear in the payload in exactly this order,
     * ignoring rows the seeders created (their names are random).
     *
     * @param  list<array{id: int}>  $rows
     * @param  list<int>  $expected
     */
    private function assertRelativeOrder(array $rows, array $expected): void
    {
        $actual = array_values(array_intersect(array_column($rows, 'id'), $expected));

        $this->assertSame($expected, $actual);
    }
}
