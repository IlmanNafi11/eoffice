<?php

namespace Tests\Feature\Organization;

use App\Models\Field;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Ship review #43: the photo path is the asymmetric twin of the signature
 * path — the same per-user lock (`photo:{id}`) now serializes upload and
 * delete pointer commits, the pointer is read INSIDE the lock from a fresh
 * row, and a racing re-upload that recommits a pointer between the delete's
 * commit and its unlink keeps its bytes (same invariants as
 * SignatureDeletionTest/SignatureConcurrencyTest). Before this suite the
 * photo path had neither the lock nor the fresh-pointer double-check.
 */
class ProfilePhotoConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('db:seed', ['--class' => 'RolePermissionSeeder']);

        $field = Field::create(['name' => 'Bidang Foto']);
        $team = Team::create(['field_id' => $field->id, 'name' => 'Tim Foto']);
        $this->user = User::factory()->create(['team_id' => $team->id]);
    }

    public function test_delete_while_another_process_holds_the_lock_answers_409(): void
    {
        Cache::lock("photo:{$this->user->id}", 10)->acquire();

        $res = $this->actingAs(Sanctum::actingAs($this->user))
            ->deleteJson('/api/profile/photo');

        $res->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Sedang ada proses lain pada data Anda. Coba beberapa saat lagi.');
    }

    public function test_upload_while_another_process_holds_the_lock_answers_409(): void
    {
        // The decode runs OUTSIDE the lock, so a contended upload still
        // writes its (uniquely named) bytes before 409ing — but the pointer
        // must be untouched and the lock must be the same key the delete
        // contends on.
        Storage::fake('local');
        Cache::lock("photo:{$this->user->id}", 10)->acquire();

        $res = $this->actingAs(Sanctum::actingAs($this->user))
            ->postJson('/api/profile/photo', [
                'photo' => UploadedFile::fake()->image('foto.png', 32, 32),
            ]);

        $res->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Sedang ada proses lain pada data Anda. Coba beberapa saat lagi.');
        $this->assertNull($this->user->fresh()->photo_path);
        // The quota check and the byte store both run INSIDE the lock
        // (ship review #46 O5): a contended upload must 409 before ANY
        // bytes exist — no orphans for the daily prune to reclaim.
        $this->assertCount(0, Storage::disk('local')->allFiles('profile-photos'));
    }

    public function test_lock_is_released_after_a_successful_delete(): void
    {
        $this->actingAs(Sanctum::actingAs($this->user))
            ->deleteJson('/api/profile/photo')
            ->assertOk();

        $this->assertTrue(
            Cache::lock("photo:{$this->user->id}", 10)->acquire(),
            'the per-user photo lock must be free after the delete completes',
        );
    }

    public function test_delete_spares_the_file_when_a_racing_upload_recommits_a_pointer(): void
    {
        Storage::fake('local');
        $path = 'profile-photos/'.$this->user->id.'-live.png';
        Storage::disk('local')->put($path, 'photo-bytes');
        $this->user->update(['photo_path' => $path]);

        DB::shouldReceive('transaction')->once()->andReturnUsing(function () use ($path) {
            // After the delete's pointer commit, a racing upload commits a
            // fresh pointer. The invariant is the non-null check, not the
            // file name (same as SignatureDeletionTest).
            User::query()->whereKey($this->user->id)->update(['photo_path' => $path]);

            return true;
        });

        $this->actingAs(Sanctum::actingAs($this->user))
            ->deleteJson('/api/profile/photo')
            ->assertOk();

        Storage::disk('local')->assertExists($path);
    }

    public function test_upload_reads_the_old_pointer_inside_the_lock(): void
    {
        Storage::fake('local');

        $stale = 'profile-photos/'.$this->user->id.'-stale.png';
        $fresh = 'profile-photos/'.$this->user->id.'-fresh.png';
        Storage::disk('local')->put($stale, 'stale');
        Storage::disk('local')->put($fresh, 'fresh');
        $this->user->update(['photo_path' => $stale]);

        // Hydrate the acting user BEFORE the racing commit, exactly like a
        // request whose auth ran before the competing upload committed: the
        // in-memory model says $stale while the row already says $fresh.
        $staleModel = $this->user->fresh();
        $this->user->update(['photo_path' => $fresh]);
        Sanctum::actingAs($staleModel);

        $this->postJson('/api/profile/photo', [
            'photo' => UploadedFile::fake()->image('foto.png', 32, 32),
        ])->assertOk();

        // The fresh read unlinked the row's real old file, not the stale
        // in-memory snapshot.
        Storage::disk('local')->assertMissing($fresh);
        Storage::disk('local')->assertExists($stale);
    }
}
