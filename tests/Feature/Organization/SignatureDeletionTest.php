<?php

namespace Tests\Feature\Organization;

use App\Models\Field;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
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

    public function test_never_unlinks_another_users_signature_file(): void
    {
        // A tampered row naming a file owned by a different user must be
        // quarantined like any other unscoped pointer: the delete endpoint
        // may only erase the actor's own signature files.
        Storage::fake('local');
        Storage::disk('local')->put('signatures/999-victim.png', 'other-user-bytes');
        $this->user->update(['signature_path' => 'signatures/999-victim.png']);

        $res = $this->deleteSignature();

        $res->assertOk()->assertJsonPath('data.signature_url', null);
        $this->assertNull($this->user->fresh()->signature_path);
        Storage::disk('local')->assertExists('signatures/999-victim.png');
    }

    public function test_unauthenticated_401(): void
    {
        $this->deleteJson('/api/profile/signature')->assertUnauthorized();
    }

    public function test_never_unlinks_a_path_that_points_into_a_sibling_directory(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('profile-photos/keep.png', 'other-user-evidence');
        $this->user->update(['signature_path' => 'profile-photos/keep.png']);

        $res = $this->deleteSignature();

        $res->assertOk()->assertJsonPath('data.signature_url', null);
        $this->assertNull($this->user->fresh()->signature_path);
        Storage::disk('local')->assertExists('profile-photos/keep.png');
    }

    public function test_failed_pointer_commit_keeps_the_file_and_pointer(): void
    {
        Storage::fake('local');
        $this->setUserSignature($this->user);
        $path = $this->user->fresh()->signature_path;
        DB::shouldReceive('transaction')->once()->andThrow(new \RuntimeException('db unavailable'));

        try {
            $this->deleteSignature();
            $this->fail('The injected DB failure must surface.');
        } catch (\RuntimeException) {
            // Expected: the injected failure surfaces as a 500.
        }

        $this->assertSame($path, $this->user->fresh()->signature_path);
        Storage::disk('local')->assertExists($path);
    }

    public function test_failed_pointer_commit_removes_the_new_file_and_keeps_the_old(): void
    {
        Storage::fake('local');
        $old = "signatures/{$this->user->id}-old.png";
        Storage::disk('local')->put($old, 'old-bytes');
        $this->user->update(['signature_path' => $old]);
        DB::shouldReceive('transaction')->once()->andThrow(new \RuntimeException('db unavailable'));

        $this->actingAs(Sanctum::actingAs($this->user));

        try {
            $this->postJson('/api/profile/signature', [
                'signature' => UploadedFile::fake()->image('sig.png', 300, 100),
            ]);
            $this->fail('The injected DB failure must surface.');
        } catch (\RuntimeException) {
            // Expected: the injected failure surfaces as a 500.
        }

        $this->assertSame($old, $this->user->fresh()->signature_path);
        Storage::disk('local')->assertExists($old);
        $this->assertSame([$old], Storage::disk('local')->files('signatures'));
    }

    public function test_upload_writes_a_unique_path_and_removes_the_previous_file(): void
    {
        Storage::fake('local');
        $this->actingAs(Sanctum::actingAs($this->user));

        // Two consecutive uploads: the second path must differ from the first
        // (unique-per-upload naming). Under the pre-change fixed-name scheme
        // (`signatures/{id}.png`) both paths are identical, so this fails.
        $this->postJson('/api/profile/signature', [
            'signature' => UploadedFile::fake()->image('sig.png', 300, 100),
        ])->assertOk();
        $first = $this->user->fresh()->signature_path;
        Storage::disk('local')->assertExists($first);

        $this->postJson('/api/profile/signature', [
            'signature' => UploadedFile::fake()->image('sig.png', 300, 100),
        ])->assertOk();
        $second = $this->user->fresh()->signature_path;

        $this->assertNotSame($first, $second);
        Storage::disk('local')->assertExists($second);
        Storage::disk('local')->assertMissing($first);
        // No orphan: the upload dir holds exactly the live pointer target.
        $this->assertSame([$second], Storage::disk('local')->files('signatures'));
    }

    public function test_upload_replaces_a_legacy_fixed_name_pointer_without_orphaning_it(): void
    {
        // A user whose row still points at the pre-v6.18.0 fixed name
        // `signatures/{id}.png` must have that file cleaned up by their next
        // upload — `owned()` accepts the legacy shape, so the upload's
        // old-file unlink reaches it (ship review #41: the previous owned()
        // rejected it, stranding the legacy file permanently).
        Storage::fake('local');
        $this->actingAs(Sanctum::actingAs($this->user));
        $legacy = "signatures/{$this->user->id}.png";
        $legacy = "signatures/{$this->user->id}.png";
        Storage::disk('local')->put($legacy, 'legacy-bytes');
        $this->user->update(['signature_path' => $legacy]);

        $this->postJson('/api/profile/signature', [
            'signature' => UploadedFile::fake()->image('sig.png', 300, 100),
        ])->assertOk();

        $new = $this->user->fresh()->signature_path;
        $this->assertNotSame($legacy, $new);
        Storage::disk('local')->assertExists($new);
        Storage::disk('local')->assertMissing($legacy);
        $this->assertSame([$new], Storage::disk('local')->files('signatures'));
    }

    public function test_upload_never_unlinks_another_users_legacy_file(): void
    {
        Storage::fake('local');
        $this->actingAs(Sanctum::actingAs($this->user));
        Storage::disk('local')->put('signatures/999.png', 'other-user-legacy');
        $this->user->update(['signature_path' => 'signatures/999.png']);

        $this->postJson('/api/profile/signature', [
            'signature' => UploadedFile::fake()->image('sig.png', 300, 100),
        ])->assertOk();

        Storage::disk('local')->assertExists('signatures/999.png');
    }
}
