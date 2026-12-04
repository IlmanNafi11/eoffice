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

    public function test_it_skips_files_outside_the_upload_naming_scheme(): void
    {
        // Ship review #44: the ownership regex mirrors the one the delete
        // path now enforces. A file whose name does not embed an owner id
        // (`{id}-{token}.{ext}`) is unattributable and must never be
        // deleted by the prune — the old bare-prefix regex would have
        // deleted `profile-photos/legacy.png`.
        $unattributable = 'profile-photos/legacy.png';
        Storage::disk('local')->put($unattributable, 'legacy-bytes');
        touch(Storage::disk('local')->path($unattributable), time() - 120);

        $this->artisan('profile-photos:prune')
            ->expectsOutputToContain('0 berkas foto profil yatim dihapus')
            ->assertSuccessful();

        $this->assertTrue(Storage::disk('local')->exists($unattributable));
    }

    public function test_it_collects_an_unreferenced_legacy_fixed_name_photo_orphan(): void
    {
        // Ship review #47: the prune regex accepts the legacy bare shape
        // `{id}.{ext}` (ProfilePhotoPath::owned does too), so an orphaned
        // legacy photo must be reclaimed instead of stranded forever. The
        // signature twin already pins this; without it a regex regression
        // to token-only would keep the suite green.
        $legacy = 'profile-photos/7.png';
        Storage::disk('local')->put($legacy, 'legacy-bytes');
        touch(Storage::disk('local')->path($legacy), time() - 120);

        $this->artisan('profile-photos:prune')
            ->expectsOutputToContain('1 berkas foto profil yatim dihapus')
            ->assertSuccessful();

        $this->assertFalse(Storage::disk('local')->exists($legacy));
    }

    public function test_prune_reclaims_files_stranded_by_a_successful_replace(): void
    {
        // Ship review #46 M3: composition, not either side alone. A replace
        // rewrites the pointer and unlinks the row's old file — but when the
        // old-path unlink loses (e.g. a transient disk failure it only logs),
        // the file survives with no row referencing it. The prune must
        // reclaim exactly that, while the CURRENT pointer's file stays.
        Storage::disk('local')->put('profile-photos/55-old.png', 'old-bytes');
        Storage::disk('local')->put('profile-photos/55-current.png', 'current-bytes');
        touch(Storage::disk('local')->path('profile-photos/55-old.png'), time() - 120);
        touch(Storage::disk('local')->path('profile-photos/55-current.png'), time() - 120);
        User::factory()->create(['photo_path' => 'profile-photos/55-current.png']);

        $this->artisan('profile-photos:prune')
            ->expectsOutputToContain('1 berkas foto profil yatim dihapus')
            ->assertSuccessful();

        $this->assertFalse(Storage::disk('local')->exists('profile-photos/55-old.png'));
        $this->assertTrue(Storage::disk('local')->exists('profile-photos/55-current.png'));
    }
}
