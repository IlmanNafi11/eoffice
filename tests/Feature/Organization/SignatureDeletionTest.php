<?php

namespace Tests\Feature\Organization;

use App\Models\Field;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * DELETE /api/profile/signature. Contract:
 * - 200 envelope `{signature_url: null}` and message "Tanda tangan berhasil
 *   dihapus." (idempotent: no signature is still a success).
 * - The pointer is committed to null first; unlink only runs after and only
 *   when it is still null, so a delete racing a re-upload never erases the
 *   new bytes.
 * - A pointer whose file already vanished is tolerated: no error, pointer
 *   stays null.
 */
class SignatureDeletionTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('db:seed', ['--class' => 'RolePermissionSeeder']);

        $field = Field::create(['name' => 'Bidang A']);
        $team = Team::create(['field_id' => $field->id, 'name' => 'Tim A']);
        $this->user = User::factory()->create(['team_id' => $team->id]);
    }

    private function deleteSignature(): TestResponse
    {
        return $this->actingAs(Sanctum::actingAs($this->user))
            ->deleteJson('/api/profile/signature');
    }

    public function test_deletes_signature_and_file(): void
    {
        Storage::fake('local');
        $this->setUserSignature($this->user);
        $path = $this->user->fresh()->signature_path;

        $res = $this->deleteSignature();

        $res->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Tanda tangan berhasil dihapus.')
            ->assertJsonPath('data.signature_url', null);

        $this->assertNull($this->user->fresh()->signature_path);
        Storage::disk('local')->assertMissing($path);
    }

    public function test_is_idempotent_without_signature(): void
    {
        Storage::fake('local');

        $res = $this->deleteSignature();

        $res->assertOk()
            ->assertJsonPath('data.signature_url', null);
        $this->assertNull($this->user->fresh()->signature_path);
    }

    public function test_tolerates_pointer_whose_file_is_already_missing(): void
    {
        Storage::fake('local');
        $path = "signatures/{$this->user->id}.png";
        $this->user->update(['signature_path' => $path]);
        Storage::disk('local')->assertMissing($path);

        $res = $this->deleteSignature();

        $res->assertOk()->assertJsonPath('data.signature_url', null);
        $this->assertNull($this->user->fresh()->signature_path);
    }

    public function test_never_unlinks_a_path_that_escapes_the_disk_root(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('signatures/keep.png', 'keep');
        $this->user->update(['signature_path' => '../signatures/keep.png']);

        $res = $this->deleteSignature();

        $res->assertOk()->assertJsonPath('data.signature_url', null);
        $this->assertNull($this->user->fresh()->signature_path);
        Storage::disk('local')->assertExists('signatures/keep.png');
    }

    public function test_unauthenticated_401(): void
    {
        $this->deleteJson('/api/profile/signature')->assertUnauthorized();
    }
}
