<?php

namespace Tests\Feature\Organization;

use App\Models\Field;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * PUT /api/profile menyempit (profil self-service): jabatan (`position`)
 * menjadi admin-only. Endpoint hanya menerima `phone` dan `rank`; `position`
 * yang hadir pada payload — termasuk `null` eksplisit — ditolak dengan 422
 * pesan domain dan TIDAK mengubah DB (stale client harus tahu kontraknya
 * berubah, bukan diabaikan diam-diam).
 */
class ProfileUpdateTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('db:seed', ['--class' => 'RolePermissionSeeder']);

        $field = Field::create(['name' => 'Bidang A']);
        $team = Team::create(['field_id' => $field->id, 'name' => 'Tim A']);
        $this->user = User::factory()->create([
            'team_id' => $team->id,
            'phone' => '08111111111',
            'rank' => 'Pengatur Muda',
            'position' => 'Staf Pelaksana',
        ]);
    }

    private function putProfile(array $payload): TestResponse
    {
        return $this->actingAs(Sanctum::actingAs($this->user))
            ->putJson('/api/profile', $payload);
    }

    public function test_valid_phone_and_rank_are_persisted(): void
    {
        $res = $this->putProfile([
            'phone' => '081298765432',
            'rank' => 'Penata Muda',
        ]);

        $res->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Profil berhasil diperbarui.')
            ->assertJsonPath('data.phone', '081298765432')
            ->assertJsonPath('data.rank', 'Penata Muda');

        $this->assertDatabaseHas('users', [
            'id' => $this->user->id,
            'phone' => '081298765432',
            'rank' => 'Penata Muda',
        ]);
    }

    public function test_null_phone_and_rank_clear_the_columns(): void
    {
        $res = $this->putProfile([
            'phone' => null,
            'rank' => null,
        ]);

        $res->assertOk();

        $this->assertDatabaseHas('users', [
            'id' => $this->user->id,
            'phone' => null,
            'rank' => null,
        ]);
    }

    public function test_position_string_is_rejected_with_422_and_left_untouched(): void
    {
        $res = $this->putProfile([
            'phone' => '081298765432',
            'rank' => 'Penata Muda',
            'position' => 'Analis Sistem Informasi',
        ]);

        $res->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Jabatan diatur oleh admin dan tidak dapat diubah mandiri.');

        $this->assertDatabaseHas('users', [
            'id' => $this->user->id,
            'phone' => '08111111111',
            'rank' => 'Pengatur Muda',
            'position' => 'Staf Pelaksana',
        ]);
    }

    public function test_explicit_null_position_is_rejected_with_422(): void
    {
        $res = $this->putProfile([
            'phone' => '081298765432',
            'rank' => 'Penata Muda',
            'position' => null,
        ]);

        $res->assertStatus(422)
            ->assertJsonPath('message', 'Jabatan diatur oleh admin dan tidak dapat diubah mandiri.');

        $this->assertDatabaseHas('users', [
            'id' => $this->user->id,
            'position' => 'Staf Pelaksana',
        ]);
    }

    public function test_absent_position_does_not_block_the_update(): void
    {
        $res = $this->putProfile([
            'phone' => '081298765432',
            'rank' => 'Penata Muda',
        ]);

        $res->assertOk();

        // Jabatan lama tetap utuh — hanya tidak bisa disentuh lewat endpoint ini.
        $this->assertDatabaseHas('users', [
            'id' => $this->user->id,
            'phone' => '081298765432',
            'position' => 'Staf Pelaksana',
        ]);
    }

    public function test_phone_longer_than_20_characters_still_answers_422(): void
    {
        $res = $this->putProfile(['phone' => str_repeat('8', 21)]);

        $res->assertStatus(422);
    }

    public function test_rank_longer_than_255_characters_answers_422(): void
    {
        $res = $this->putProfile(['rank' => str_repeat('A', 256)]);

        $res->assertStatus(422)->assertJsonValidationErrors('rank');
    }

    public function test_empty_string_phone_is_normalized_to_null_end_to_end(): void
    {
        // Ship review #43 Rec-3: `''` must never land in users.phone. The
        // global ConvertEmptyStringsToNull middleware normalizes it to null
        // before the FormRequest validates, so this pins the end-to-end
        // wiring: empty input from the UI clears the column.
        $res = $this->putProfile(['phone' => '', 'rank' => 'Penata Muda']);

        $res->assertOk()
            ->assertJsonPath('data.phone', null);

        $this->assertDatabaseHas('users', [
            'id' => $this->user->id,
            'phone' => null,
            'rank' => 'Penata Muda',
        ]);
    }

    public function test_admin_is_rejected_too_position_is_admin_endpoint_only(): void
    {
        // The restriction is endpoint-level, not role-level: jabatan is only
        // writable via PUT /api/admin/users/{user}, never via self-service —
        // even for a permission holder.
        $admin = User::factory()->create(['team_id' => $this->user->team_id]);
        $admin->assignRole('admin');

        $res = $this->actingAs(Sanctum::actingAs($admin))
            ->putJson('/api/profile', [
                'phone' => '081298765432',
                'position' => 'Analis Sistem Informasi',
            ]);

        $res->assertStatus(422)
            ->assertJsonPath('message', 'Jabatan diatur oleh admin dan tidak dapat diubah mandiri.');
        $this->assertDatabaseHas('users', ['id' => $admin->id, 'position' => null]);
    }

    public function test_position_with_another_invalid_field_is_still_rejected_and_untouched(): void
    {
        // FormRequest validation runs before the controller guard, so a
        // payload carrying both `position` and an invalid phone answers the
        // validation 422 (field errors), not the domain message. What matters
        // is pinned here: neither branch writes `position` — there is no
        // silent success and no partial update.
        $res = $this->putProfile([
            'phone' => str_repeat('8', 21),
            'position' => 'Analis Sistem Informasi',
        ]);

        $res->assertStatus(422);
        $this->assertDatabaseHas('users', [
            'id' => $this->user->id,
            'phone' => '08111111111',
            'position' => 'Staf Pelaksana',
        ]);
    }

    public function test_unauthenticated_request_is_rejected(): void
    {
        $this->putJson('/api/profile', ['phone' => '0812'])->assertUnauthorized();
    }
}
