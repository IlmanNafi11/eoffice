<?php

namespace Tests\Feature\Support;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Ship review #28 F-03: files stranded by a failed erasure or a manual row
 * edit must be reclaimable. The command only touches the private photo tree
 * and never deletes a file still referenced by users.photo_path.
 */
class ProfilePhotoPruneCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_deletes_orphans_and_keeps_referenced_photos(): void
    {
        $referenced = 'profile-photos/1-referenced.jpg';
        $orphan = 'profile-photos/2-orphan.png';
        $unexpected = 'profile-photos/archive/unexpected.txt';

        Storage::disk('local')->put($referenced, 'referenced-photo');
        Storage::disk('local')->put($orphan, 'orphan-photo');
        Storage::disk('local')->put($unexpected, 'unexpected');
        touch(Storage::disk('local')->path($referenced), time() - 120);
        touch(Storage::disk('local')->path($orphan), time() - 120);

        User::factory()->create(['photo_path' => $referenced]);

        $this->artisan('profile-photos:prune')
            ->expectsOutputToContain('1 berkas foto profil yatim dihapus')
            ->assertSuccessful();

        $this->assertTrue(Storage::disk('local')->exists($referenced));
        $this->assertFalse(Storage::disk('local')->exists($orphan));
        $this->assertTrue(Storage::disk('local')->exists($unexpected));
    }

    public function test_it_leaves_files_outside_the_photo_tree_untouched(): void
    {
        $bytes = 'a-signature';
        Storage::disk('local')->put('signatures/1-signature.png', $bytes);

        $this->artisan('profile-photos:prune')
            ->expectsOutputToContain('0 berkas foto profil yatim dihapus')
            ->assertSuccessful();

        $this->assertSame($bytes, Storage::disk('local')->get('signatures/1-signature.png'));
    }

    public function test_it_skips_orphans_written_inside_the_grace_window(): void
    {
        $fresh = 'profile-photos/3-fresh.png';
        Storage::disk('local')->put($fresh, 'fresh-upload');

        $this->artisan('profile-photos:prune')
            ->expectsOutputToContain('0 berkas foto profil yatim dihapus')
            ->assertSuccessful();

        $this->assertTrue(Storage::disk('local')->exists($fresh));

        touch(Storage::disk('local')->path($fresh), time() - 120);
        $this->artisan('profile-photos:prune')
            ->expectsOutputToContain('1 berkas foto profil yatim dihapus')
            ->assertSuccessful();
        $this->assertFalse(Storage::disk('local')->exists($fresh));
    }
}
