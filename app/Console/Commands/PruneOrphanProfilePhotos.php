<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Removes private profile-photo files that no user row references.
 *
 * A soft delete or a storage failure can leave bytes behind (ship review #28
 * F-03). Only files under the private `profile-photos/` tree are considered,
 * and any path still present in `users.photo_path` survives — including rows
 * that were soft-deleted, so an operator can still restore an account.
 */
class PruneOrphanProfilePhotos extends Command
{
    protected $signature = 'profile-photos:prune';

    protected $description = 'Delete unreferenced private profile photos';

    public function handle(): int
    {
        $disk = Storage::disk('local');

        $referenced = User::query()
            ->withTrashed()
            ->whereNotNull('photo_path')
            ->pluck('photo_path')
            ->flip();

        $deleted = 0;

        foreach ($disk->allFiles('profile-photos') as $path) {
            if ($referenced->has($path)) {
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

        Log::info('profile_photos.prune.completed', ['deleted' => $deleted]);
        $this->info("{$deleted} berkas foto profil yatim dihapus.");

        return Command::SUCCESS;
    }
}
