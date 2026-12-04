<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\Media\PrivateMediaPath;
use App\Support\Signature\SignaturePath;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Removes private signature files that no user row references.
 *
 * Signature names are unique per upload (`signatures/{id}-{token}.png`), so
 * an abandoned write — a crash between DB commit and old-file cleanup, or a
 * delete racing a re-upload — becomes a permanent orphan (ship review #41:
 * the fixed-name scheme was self-cleaning, the unique-name scheme is not).
 *
 * Both the current unique-name scheme and the legacy fixed name
 * (`signatures/{id}.png`, written before v6.18.0) are owner-attributable, so
 * a legacy file that no row (including trashed) references is an orphan by
 * definition and is collected too — otherwise a user's pre-v6.18.0 file the
 * next upload could not clean up would sit on disk forever.
 *
 * Files written in the last minute are skipped: uploads write bytes before
 * the DB transaction commits, so a concurrent prune must not delete a pending
 * signature (same rule as `profile-photos:prune`).
 */
class PruneOrphanSignatures extends Command
{
    protected $signature = 'signatures:prune {--dry-run : Laporan berkas yatim tanpa menghapus}';

    protected $description = 'Delete unreferenced private signature files';

    private const GRACE_SECONDS = 60;

    public function handle(): int
    {
        $disk = Storage::disk('local');
        $dryRun = (bool) $this->option('dry-run');
        $cutoff = time() - self::GRACE_SECONDS;

        // Trashed users still own their blob: a restore must not lose the
        // signature, and the row is the reference — same rule as photos.
        $referenced = User::query()
            ->withTrashed()
            ->whereNotNull('signature_path')
            ->pluck('signature_path')
            ->flip();

        $candidates = [];
        foreach ($disk->allFiles('signatures') as $path) {
            if ($referenced->has($path)) {
                continue;
            }

            // The token shape mirrors SignaturePath::owned(): `\d+` owner id
            // plus an optional `-{token}` suffix, via the shared full-path
            // pattern so this regex cannot drift from the predicate. The
            // token charset is left open (`[^/]+`) so Str::random() charset
            // changes never strand a file outside owned()'s universe.
            // contained() is the upper bound: anything it rejects is
            // unattributable and skipped.
            if (! SignaturePath::contained($path)
                || ! preg_match(PrivateMediaPath::ownedPathPattern(null, SignaturePath::DIRECTORY, SignaturePath::EXTENSIONS), $path)) {
                continue;
            }

            if ($disk->lastModified($path) > $cutoff) {
                continue;
            }

            $candidates[] = $path;
        }

        $deleted = 0;
        foreach ($candidates as $path) {
            if ($dryRun) {
                $deleted++;

                continue;
            }

            if (! $disk->delete($path)) {
                Log::warning('signatures.prune.unremovable_file', [
                    'path' => addcslashes($path, "\0..\37\\"),
                ]);

                continue;
            }

            $deleted++;
        }

        Log::info('signatures.prune.completed', ['deleted' => $deleted, 'dry_run' => $dryRun]);
        $verb = $dryRun ? 'akan dihapus' : 'dihapus';
        $this->info("{$deleted} berkas tanda tangan yatim {$verb}.");

        return Command::SUCCESS;
    }
}
