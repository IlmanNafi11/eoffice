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

        $user = User::factory()->create([
            'photo_path' => 'profile-photos/77-photo.jpg',
            'signature_path' => 'signatures/77-signature.png',
        ]);
        Storage::disk('local')->put($user->photo_path, 'photo');
        Storage::disk('local')->put($user->signature_path, 'signature');

        $this->deleteJson('/api/admin/users/'.$user->id)->assertNoContent();

        $fresh = $user->fresh();
        $this->assertNull($fresh->photo_path);
        $this->assertNull($fresh->signature_path);
        $this->assertFalse(Storage::disk('local')->exists('profile-photos/77-photo.jpg'));
        $this->assertFalse(Storage::disk('local')->exists('signatures/77-signature.png'));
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
