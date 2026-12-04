<?php

namespace Tests\Feature\Support;

use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Ship review #41: unique per-upload signature names no longer self-clean,
 * so an abandoned write (crash between DB commit and old-file unlink, or a
 * delete racing a re-upload) leaves a permanent orphan. The command only
 * touches the private signature tree and never deletes a file still
 * referenced by users.signature_path — mirroring `profile-photos:prune`.
 */
class SignaturePruneCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_deletes_orphans_and_keeps_referenced_signatures(): void
    {
        $referenced = 'signatures/1-referenced.png';
        $orphan = 'signatures/2-orphan.png';
        $unexpected = 'signatures/archive/unexpected.txt';

        Storage::disk('local')->put($referenced, 'referenced-signature');
        Storage::disk('local')->put($orphan, 'orphan-signature');
        Storage::disk('local')->put($unexpected, 'unexpected');
        touch(Storage::disk('local')->path($referenced), time() - 120);
        touch(Storage::disk('local')->path($orphan), time() - 120);

        User::factory()->create(['signature_path' => $referenced]);

        $this->artisan('signatures:prune')
            ->expectsOutputToContain('1 berkas tanda tangan yatim dihapus')
            ->assertSuccessful();

        $this->assertTrue(Storage::disk('local')->exists($referenced));
        $this->assertFalse(Storage::disk('local')->exists($orphan));
        $this->assertTrue(Storage::disk('local')->exists($unexpected));
    }

    public function test_it_collects_an_unreferenced_legacy_fixed_name_orphan(): void
    {
        // The legacy `signatures/{id}.png` scheme is owner-attributable, so a
        // legacy file no row references is an orphan by definition and must
        // be collected (ship review #41: skipping it stranded every
        // pre-v6.18.0 file the next upload could not clean up).
        $legacyOrphan = 'signatures/3.png';
        $legacyReferenced = 'signatures/4.png';

        Storage::disk('local')->put($legacyOrphan, 'legacy-orphan');
        Storage::disk('local')->put($legacyReferenced, 'legacy-referenced');
        touch(Storage::disk('local')->path($legacyOrphan), time() - 120);
        touch(Storage::disk('local')->path($legacyReferenced), time() - 120);

        User::factory()->create(['signature_path' => $legacyReferenced]);

        $this->artisan('signatures:prune')
            ->expectsOutputToContain('1 berkas tanda tangan yatim dihapus')
            ->assertSuccessful();

        $this->assertFalse(Storage::disk('local')->exists($legacyOrphan));
        $this->assertTrue(Storage::disk('local')->exists($legacyReferenced));
    }

    public function test_it_leaves_files_outside_the_signature_tree_untouched(): void
    {
        $bytes = 'a-photo';
        Storage::disk('local')->put('profile-photos/1-keep.png', $bytes);

        $this->artisan('signatures:prune')
            ->expectsOutputToContain('0 berkas tanda tangan yatim dihapus')
            ->assertSuccessful();

        $this->assertSame($bytes, Storage::disk('local')->get('profile-photos/1-keep.png'));
    }

    public function test_it_skips_orphans_written_inside_the_grace_window(): void
    {
        $fresh = 'signatures/3-fresh.png';
        Storage::disk('local')->put($fresh, 'fresh-upload');

        $this->artisan('signatures:prune')
            ->expectsOutputToContain('0 berkas tanda tangan yatim dihapus')
            ->assertSuccessful();

        $this->assertTrue(Storage::disk('local')->exists($fresh));

        touch(Storage::disk('local')->path($fresh), time() - 120);
        $this->artisan('signatures:prune')
            ->expectsOutputToContain('1 berkas tanda tangan yatim dihapus')
            ->assertSuccessful();
        $this->assertFalse(Storage::disk('local')->exists($fresh));
    }

    public function test_it_keeps_files_referenced_by_trashed_users(): void
    {
        $trashed = 'signatures/4-trashed.png';
        Storage::disk('local')->put($trashed, 'soft-deleted-owner');
        touch(Storage::disk('local')->path($trashed), time() - 120);

        User::factory()->create(['signature_path' => $trashed])->delete();

        $this->artisan('signatures:prune')
            ->expectsOutputToContain('0 berkas tanda tangan yatim dihapus')
            ->assertSuccessful();

        $this->assertTrue(Storage::disk('local')->exists($trashed));
    }

    public function test_it_skips_files_contained_rejects_or_names(): void
    {
        // Edge cases around the candidate regex (ship review #41): a token
        // with a percent-encoded segment is rejected by contained() even
        // though the bare regex would accept it; a nested directory file is
        // not in the prunable universe at all.
        $encoded = 'signatures/7-%2e%2e.png';
        $nested = 'signatures/archive/8-x.png';
        $dot = 'signatures/9-.png';

        foreach ([$encoded, $nested, $dot] as $p) {
            Storage::disk('local')->put($p, 'bytes');
            touch(Storage::disk('local')->path($p), time() - 120);
        }

        $this->artisan('signatures:prune')
            ->expectsOutputToContain('0 berkas tanda tangan yatim dihapus')
            ->assertSuccessful();

        foreach ([$encoded, $nested, $dot] as $p) {
            $this->assertTrue(Storage::disk('local')->exists($p));
        }
    }

    public function test_it_deletes_an_orphan_whose_token_uses_non_alnum_characters(): void
    {
        // Ship review #43 R3: commit 6590ae2 widened the prune regex token
        // charset from [A-Za-z0-9]+ to [^/]+ so it stays aligned with
        // SignaturePath::owned(). The skip-fixtures above are rejected by
        // BOTH regexes, so a revert would go unnoticed — this aged orphan
        // must be DELETED (fails on the old charset, passes on the new one).
        $orphan = 'signatures/7-a_b.png';
        Storage::disk('local')->put($orphan, 'orphan');
        touch(Storage::disk('local')->path($orphan), time() - 120);

        $this->artisan('signatures:prune')
            ->expectsOutputToContain('1 berkas tanda tangan yatim dihapus')
            ->assertSuccessful();

        $this->assertFalse(Storage::disk('local')->exists($orphan));
    }

    public function test_dry_run_reports_without_deleting(): void
    {
        $orphan = 'signatures/5-orphan.png';
        Storage::disk('local')->put($orphan, 'orphan');
        touch(Storage::disk('local')->path($orphan), time() - 120);

        $this->artisan('signatures:prune', ['--dry-run' => true])
            ->expectsOutputToContain('1 berkas tanda tangan yatim akan dihapus')
            ->assertSuccessful();

        $this->assertTrue(Storage::disk('local')->exists($orphan));
    }

    public function test_prune_command_runs_daily(): void
    {
        $events = $this->app->make(Schedule::class)->events();

        $prune = array_values(array_filter(
            $events,
            fn ($event): bool => str_contains($event->command, 'signatures:prune'),
        ));

        $this->assertCount(1, $prune);
        $this->assertSame('0 0 * * *', $prune[0]->expression);
    }
}
