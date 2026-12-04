<?php

namespace Tests\Feature\Organization;

use App\Models\Field;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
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
        Log::spy();

        $res = $this->deleteSignature();

        $res->assertOk()
            ->assertJsonPath('data.signature_url', null);
        $this->assertNull($this->user->fresh()->signature_path);
        // Ship review #43 Low: a delete with no pointer at all is a normal
        // no-op, not a tamper signal. A `skipped_tampered_path` warning here
        // would cry wolf on every idempotent delete and erode trust in the
        // tamper alert (deletePhoto already guards for null/empty).
        Log::shouldNotHaveReceived('warning');
    }

    public function test_tolerates_pointer_whose_file_is_already_missing(): void
    {
        // The #46 O1 split: the name is still the owner's but the bytes are
        // gone, so the delete must classify this as a benign dangling
        // pointer (info), NOT tamper evidence (warning). Collapsing the
        // branch back into skipped_tampered_path kept the suite green before
        // ship review #47 pinned the channel.
        Storage::fake('local');
        Log::spy();
        $path = "signatures/{$this->user->id}.png";
        $this->user->update(['signature_path' => $path]);
        Storage::disk('local')->assertMissing($path);

        $res = $this->deleteSignature();

        $res->assertOk()->assertJsonPath('data.signature_url', null);
        $this->assertNull($this->user->fresh()->signature_path);

        Log::shouldHaveReceived('info')
            ->withArgs(fn (string $message, array $context) => $message === 'signature.delete.dangling_pointer'
                && $context['user_id'] === $this->user->id);
        Log::shouldNotHaveReceived('warning');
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

    public function test_delete_logs_a_quarantined_tampered_pointer(): void
    {
        // A tampered row naming another user's file is evidence: the delete
        // must leave the bytes and log the quarantine (ship review #41 — the
        // pre-change branch silently skipped it with no log at all).
        Storage::fake('local');
        Log::spy();
        Storage::disk('local')->put('signatures/999-victim.png', 'other-user-bytes');
        $this->user->update(['signature_path' => 'signatures/999-victim.png']);

        $this->deleteSignature()->assertOk();

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context) => $message === 'signature.delete.skipped_tampered_path'
                && $context['user_id'] === $this->user->id
                && str_contains((string) $context['path'], '999-victim.png'));
    }

    public function test_upload_logs_a_quarantined_tampered_pointer_and_keeps_it(): void
    {
        // Mirror of the delete-side quarantine on the upload's old-file
        // cleanup: a tampered pointer must not be unlinked by the next
        // upload either.
        Storage::fake('local');
        Log::spy();
        $this->actingAs(Sanctum::actingAs($this->user));
        Storage::disk('local')->put('signatures/999-victim.png', 'other-user-bytes');
        $this->user->update(['signature_path' => 'signatures/999-victim.png']);

        $this->postJson('/api/profile/signature', [
            'signature' => UploadedFile::fake()->image('sig.png', 300, 100),
        ])->assertOk();

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context) => $message === 'signature.upload.skipped_tampered_path'
                && str_contains((string) $context['path'], '999-victim.png'));
        Storage::disk('local')->assertExists('signatures/999-victim.png');
    }

    public function test_upload_logs_a_dangling_pointer_as_info_not_warning(): void
    {
        // Ship review #48: the upload's old-file cleanup is the third
        // dangling branch; only signature.delete was pinned before. A name
        // that is still the owner's with no bytes is benign (info), not
        // tamper evidence (warning).
        Storage::fake('local');
        Log::spy();
        $this->actingAs(Sanctum::actingAs($this->user));
        $this->user->update(['signature_path' => "signatures/{$this->user->id}.png"]);
        Storage::disk('local')->assertMissing("signatures/{$this->user->id}.png");

        $this->postJson('/api/profile/signature', [
            'signature' => UploadedFile::fake()->image('sig.png', 300, 100),
        ])->assertOk();

        Log::shouldHaveReceived('info')
            ->withArgs(fn (string $message, array $context) => $message === 'signature.upload.dangling_pointer'
                && $context['user_id'] === $this->user->id);
        Log::shouldNotHaveReceived('warning');
    }

    public function test_upload_reads_the_old_pointer_inside_the_lock(): void
    {
        // The upload's old-file unlink must read the pointer AFTER acquiring
        // the per-user lock, from a FRESH row. Under the pre-change read of
        // the stale hydrated model, a racing upload that committed first is
        // invisible and the cleanup would unlink the WRONG bytes (ship
        // review #41).
        Storage::fake('local');

        $stale = "signatures/{$this->user->id}-stale.png";
        $fresh = "signatures/{$this->user->id}-fresh.png";
        Storage::disk('local')->put($stale, 'stale');
        Storage::disk('local')->put($fresh, 'fresh');
        $this->user->update(['signature_path' => $stale]);

        // Hydrate the acting user BEFORE the racing commit, exactly like a
        // request whose auth ran before the competing upload committed: the
        // in-memory model says $stale while the row already says $fresh.
        $staleModel = $this->user->fresh();
        $this->user->update(['signature_path' => $fresh]);
        Sanctum::actingAs($staleModel);

        $this->postJson('/api/profile/signature', [
            'signature' => UploadedFile::fake()->image('sig.png', 300, 100),
        ])->assertOk();

        // The fresh read unlinked the row's real old file, not the stale
        // in-memory snapshot.
        Storage::disk('local')->assertMissing($fresh);
        Storage::disk('local')->assertExists($stale);
    }

    public function test_delete_spares_the_file_when_a_racing_upload_recommits_a_pointer(): void
    {
        // The pointer double-check invariant: between the delete's commit
        // (pointer → null) and the unlink, a racing upload may commit a new
        // pointer. The delete must then NOT unlink the old file — it is live
        // again. The pre-change unconditional unlink erases it.
        Storage::fake('local');
        $path = $this->setUserSignature($this->user)->signature_path;

        DB::shouldReceive('transaction')->once()->andReturnUsing(function () use ($path) {
            // After the delete's pointer commit, a racing upload commits a
            // fresh pointer. The invariant is the non-null check, not the
            // file name.
            User::query()->whereKey($this->user->id)->update(['signature_path' => $path]);

            return true;
        });

        $this->deleteSignature()->assertOk();

        Storage::disk('local')->assertExists($path);
    }

    public function test_password_change_gate_answers_403_on_delete(): void
    {
        // Same group middleware as upload; the contract documents 403 on
        // DELETE too (ship review #41).
        Storage::fake('local');
        $this->user->update(['must_change_password' => true]);

        $res = $this->deleteSignature();

        $res->assertStatus(403)
            ->assertJsonPath('message', 'Password harus diubah sebelum mengakses fitur ini.');
        $this->assertNull($this->user->fresh()->signature_path);
    }
}
