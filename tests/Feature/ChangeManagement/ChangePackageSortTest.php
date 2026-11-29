<?php

namespace Tests\Feature\ChangeManagement;

use App\Domains\ChangeManagement\Models\ChangeInitiation;
use App\Models\Field;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Uniform list sort for the change-package list (SPEC sort-by): `sort` must be
 * a whitelisted column (`status`) and `direction` exactly `asc`/`desc`;
 * anything else falls back silently to the endpoint default
 * (`created_at` desc) instead of a 422.
 */
class ChangePackageSortTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Field $field;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('db:seed', ['--class' => 'RolePermissionSeeder']);
        Cache::flush();

        $this->field = Field::factory()->create();
        $team = Team::factory()->create(['field_id' => $this->field->id]);
        $this->admin = User::factory()->create(['team_id' => $team->id]);
        $this->admin->assignRole('admin');
    }

    /**
     * Three packages whose creation order differs from both the default
     * (`created_at` desc) and the status ordering, so every assertion proves
     * which ordering actually ran.
     *
     * @return array{0: ChangeInitiation, 1: ChangeInitiation, 2: ChangeInitiation}
     */
    private function packages(): array
    {
        $pending = $this->createPackage('pending', '2026-07-10 10:00:00');
        $approved = $this->createPackage('approved', '2026-07-15 10:00:00');
        $draft = $this->createPackage('draft', '2026-07-20 10:00:00');

        return [$pending, $approved, $draft];
    }

    public function test_index_sorts_status_ascending(): void
    {
        [$pending, $approved, $draft] = $this->packages();
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/changes?sort=status&direction=asc')
            ->assertStatus(200)
            ->assertJsonPath('data.*.initiation.id', [$approved->id, $draft->id, $pending->id]);
    }

    public function test_index_without_params_keeps_created_at_desc(): void
    {
        [$pending, $approved, $draft] = $this->packages();
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/changes')
            ->assertStatus(200)
            ->assertJsonPath('data.*.initiation.id', [$draft->id, $approved->id, $pending->id]);
    }

    public function test_index_non_whitelisted_sort_falls_back_to_default(): void
    {
        [$pending, $approved, $draft] = $this->packages();
        Sanctum::actingAs($this->admin);

        // `created_at` is deliberately excluded from the whitelist (owner
        // decision): the request must still be a 200 in default order.
        $this->getJson('/api/changes?sort=created_at&direction=asc')
            ->assertStatus(200)
            ->assertJsonPath('data.*.initiation.id', [$draft->id, $approved->id, $pending->id]);
    }

    public function test_index_unknown_direction_keeps_sort_with_default_direction(): void
    {
        [$pending, $approved, $draft] = $this->packages();
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/changes?sort=status&direction=upwards')
            ->assertStatus(200)
            ->assertJsonPath('data.*.initiation.id', [$pending->id, $draft->id, $approved->id]);
    }

    public function test_index_same_status_breaks_ties_by_id(): void
    {
        $older = $this->createPackage('pending', '2026-07-10 10:00:00');
        $newer = $this->createPackage('pending', '2026-07-20 10:00:00');
        Sanctum::actingAs($this->admin);

        // Both share the sorted status; id keeps the order stable (and differs
        // from the created_at desc default, which would put `newer` first).
        $this->getJson('/api/changes?sort=status&direction=asc')
            ->assertStatus(200)
            ->assertJsonPath('data.*.initiation.id', [$older->id, $newer->id]);
    }

    /** Ship review #28: validation must never 4xx on sort input — the
     *  resolver owns the fallback (SPEC: invalid input falls back with 200,
     *  never 422). An array payload previously failed the `string` rule. */
    public function test_index_array_sort_falls_back_with_200(): void
    {
        [$pending, $approved, $draft] = $this->packages();
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/changes?sort[]=status&direction[]=asc')
            ->assertStatus(200)
            ->assertJsonPath('data.*.initiation.id', [$draft->id, $approved->id, $pending->id]);
    }

    /** SPEC sort-by mandated coverage: sorting an empty result must stay a
     *  200 with an empty list, never a 500. */
    public function test_index_sorts_empty_result_with_200(): void
    {
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/changes?sort=status&direction=asc&page=99')
            ->assertStatus(200)
            ->assertJsonPath('data', []);
    }

    private function createPackage(string $status, string $createdAt): ChangeInitiation
    {
        return ChangeInitiation::factory()->create([
            'field_id' => $this->field->id,
            'initiator_id' => $this->admin->id,
            'status' => $status,
            'created_at' => $createdAt,
        ]);
    }
}
