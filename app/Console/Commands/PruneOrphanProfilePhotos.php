<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\Media\PrivateMediaPath;
use App\Support\ProfilePhoto\ProfilePhotoPath;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Removes private profile-photo files that no user row references.
 *
 * Only files matching the upload naming scheme are considered — the same
 * owner-id shape the delete path's {@see ProfilePhotoPath::owned()}
 * enforces — and files written in the last minute are skipped: uploads write
 * bytes before the DB transaction commits, so a concurrent prune must not
 * delete a pending photo (ship review #30 M2).
 */
class PruneOrphanProfilePhotos extends Command
{
    protected $signature = 'profile-photos:prune {--dry-run : Laporan berkas yatim tanpa menghapus}';

    protected $description = 'Delete unreferenced private profile photos';

    private const GRACE_SECONDS = 60;

    public function handle(): int
    {
        $disk = Storage::disk('local');
        $dryRun = (bool) $this->option('dry-run');
        $cutoff = time() - self::GRACE_SECONDS;

        $referenced = User::query()
            ->withTrashed()
            ->whereNotNull('photo_path')
            ->pluck('photo_path')
            ->flip();

        $candidates = [];
        foreach ($disk->allFiles('profile-photos') as $path) {
            if ($referenced->has($path)) {
                continue;
            }

            // The optional token group mirrors ProfilePhotoPath::owned(),
            // which accepts both the unique `{id}-{token}.{ext}` and a
            // legacy fixed `{id}.{ext}` name — via the shared full-path
            // pattern, so this regex cannot drift from the predicate.
            // Requiring the token would strand an owner-attributable legacy
            // file forever (ship review #46 O2). A file with no owner id at
            // all (e.g. `legacy.png`) stays unattributable and is never
            // deleted.
            if (! preg_match(PrivateMediaPath::ownedPathPattern(null, ProfilePhotoPath::DIRECTORY, ProfilePhotoPath::EXTENSIONS), $path)) {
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
                Log::warning('profile_photos.prune.unremovable_file', [
                    'path' => addcslashes($path, "\0..\37\\"),
                ]);

                continue;
            }

            $deleted++;
        }

        Log::info('profile_photos.prune.completed', ['deleted' => $deleted, 'dry_run' => $dryRun]);
        $verb = $dryRun ? 'akan dihapus' : 'dihapus';
        $this->info("{$deleted} berkas foto profil yatim {$verb}.");

        return Command::SUCCESS;
    }
}
