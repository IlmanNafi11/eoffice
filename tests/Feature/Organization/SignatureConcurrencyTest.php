<?php

namespace Tests\Feature\Organization;

use App\Models\Field;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The per-user `signature:{id}` lock serializes delete and upload pointer
 * commits (ship review #40). Contract pinned here: a concurrent holder
 * longer than the 3s block window answers 409 with a retry hint on BOTH
 * endpoints — a slow peer must not surface as a 500 server fault. The
 * wait-then-complete semantics themselves are Laravel's `Lock::block()`;
 * what this suite owns is the mapping and the fact that both endpoints
 * really contend on the same key.
 */
class SignatureConcurrencyTest extends TestCase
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

    public function test_delete_while_another_process_holds_the_lock_answers_409(): void
    {
        Cache::lock("signature:{$this->user->id}", 10)->acquire();

        $res = $this->actingAs(Sanctum::actingAs($this->user))
            ->deleteJson('/api/profile/signature');

        $res->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Sedang ada proses lain pada data Anda. Coba beberapa saat lagi.');
    }

    public function test_upload_while_another_process_holds_the_lock_answers_409(): void
    {
        // Same key as the delete path: proves upload contends on the shared
        // per-user lock instead of bypassing it.
        Storage::fake('local');
        Cache::lock("signature:{$this->user->id}", 10)->acquire();

        $res = $this->actingAs(Sanctum::actingAs($this->user))
            ->postJson('/api/profile/signature', [
                'signature' => UploadedFile::fake()->image('sig.png', 300, 100),
            ]);

        $res->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Sedang ada proses lain pada data Anda. Coba beberapa saat lagi.');
    }

    public function test_a_409_upload_leaves_the_pointer_and_disk_untouched(): void
    {
        // The decode/normalize runs BEFORE the lock (ship review #43 B1), so a
        // contended upload has already written its uniquely named bytes when
        // the lock times out. A 409 must clean them up: no pointer commit, no
        // stranded file a later prune would have to collect.
        Storage::fake('local');
        Cache::lock("signature:{$this->user->id}", 10)->acquire();

        $this->actingAs(Sanctum::actingAs($this->user))
            ->postJson('/api/profile/signature', [
                'signature' => UploadedFile::fake()->image('sig.png', 300, 100),
            ])
            ->assertStatus(409);

        $this->assertNull($this->user->fresh()->signature_path);
        $this->assertSame([], Storage::disk('local')->files('signatures'));
    }

    public function test_lock_is_released_after_a_successful_delete(): void
    {
        // A completed request must not leave the per-user lock owned, or the
        // next upload would spuriously 409 until the 30s TTL expires.
        $this->actingAs(Sanctum::actingAs($this->user))
            ->deleteJson('/api/profile/signature')
            ->assertOk();

        $this->assertTrue(
            Cache::lock("signature:{$this->user->id}", 10)->acquire(),
            'the per-user lock must be free after the delete completes',
        );
    }
}
