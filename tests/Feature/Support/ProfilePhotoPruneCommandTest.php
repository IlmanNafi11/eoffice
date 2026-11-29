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
        $nested = 'profile-photos/archive/3-orphan.webp';

        Storage::disk('local')->put($referenced, 'referenced-photo');
        Storage::disk('local')->put($orphan, 'orphan-photo');
        Storage::disk('local')->put($nested, 'nested-orphan');

        User::factory()->create(['photo_path' => $referenced]);

        $this->artisan('profile-photos:prune')
            ->expectsOutputToContain('2 berkas foto profil yatim dihapus')
            ->assertSuccessful();

        $this->assertTrue(Storage::disk('local')->exists($referenced));
        $this->assertFalse(Storage::disk('local')->exists($orphan));
        $this->assertFalse(Storage::disk('local')->exists($nested));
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
}
