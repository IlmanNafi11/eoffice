<?php

namespace Tests\Feature\Support;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Ship review #30: deleted accounts must not retain private image bytes. */
class Ship30RetentionTest extends TestCase
{
    use RefreshDatabase;

    public function test_successful_erasure_clears_the_pointer_on_the_soft_deleted_row(): void
    {
        $this->artisan('db:seed', ['--class' => 'RolePermissionSeeder']);
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);

        $user = User::factory()->create();
        // Owner-shaped filenames: erasePrivateMedia gates on owned(), so a
        // fixture name embedding a foreign id (77) would be treated as
        // tampered evidence and must NOT be erased (ship review #46).
        $photo = 'profile-photos/'.$user->id.'-photo.jpg';
        $signature = 'signatures/'.$user->id.'-signature.png';
        $user->update(['photo_path' => $photo, 'signature_path' => $signature]);

        Storage::disk('local')->put($photo, 'photo');
        Storage::disk('local')->put($signature, 'signature');

        $this->deleteJson('/api/admin/users/'.$user->id)->assertNoContent();

        $fresh = $user->fresh();
        $this->assertNull($fresh->photo_path);
        $this->assertNull($fresh->signature_path);
        $this->assertFalse(Storage::disk('local')->exists($photo));
        $this->assertFalse(Storage::disk('local')->exists($signature));
    }

    public function test_prune_ignores_unexpected_files_and_supports_dry_run(): void
    {
        Storage::disk('local')->put('profile-photos/archive/unexpected.txt', 'unexpected');
        Storage::disk('local')->put('profile-photos/9-orphan.png', 'orphan');
        touch(Storage::disk('local')->path('profile-photos/archive/unexpected.txt'), time() - 120);
        touch(Storage::disk('local')->path('profile-photos/9-orphan.png'), time() - 120);

        $this->artisan('profile-photos:prune', ['--dry-run' => true])
            ->expectsOutputToContain('1 berkas foto profil yatim akan dihapus')
            ->assertSuccessful();

        $this->assertTrue(Storage::disk('local')->exists('profile-photos/9-orphan.png'));

        $this->artisan('profile-photos:prune')
            ->expectsOutputToContain('1 berkas foto profil yatim dihapus')
            ->assertSuccessful();

        $this->assertTrue(Storage::disk('local')->exists('profile-photos/archive/unexpected.txt'));
        $this->assertFalse(Storage::disk('local')->exists('profile-photos/9-orphan.png'));
    }
}
