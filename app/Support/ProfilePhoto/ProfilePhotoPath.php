<?php

namespace App\Support\ProfilePhoto;

use App\Support\Signature\SignaturePath;
use Illuminate\Support\Facades\Storage;

/**
 * Resolves profile photo paths on the private `local` disk. The stored path is
 * untrusted: a tampered row must not escape storage/app or expose a file
 * through a guessed public URL. Images are served only by the authorized
 * profile-photos.show endpoint.
 */
final class ProfilePhotoPath
{
    public static function contained(?string $relative): bool
    {
        return SignaturePath::contained($relative);
    }

    /**
     * True only for a contained path that resolves inside the requested
     * directory. Realpath prevents a symlink inside the directory from
     * pointing at an unrelated private file (ship review #30).
     */
    public static function scoped(?string $relative, string $directory): bool
    {
        if ($relative === null || ! SignaturePath::contained($relative)) {
            return false;
        }

        $prefix = rtrim($directory, '/').'/';
        if (! str_starts_with($relative, $prefix)) {
            return false;
        }

        $absolute = self::realPath($relative);

        return $absolute !== '' && is_file($absolute);
    }

    /**
     * Absolute path on the private disk, or '' for a missing/unsafe path.
     * Lexical containment is not enough: a symlink inside the photo directory
     * can resolve outside storage/app, so the real target is verified too.
     */
    public static function resolve(?string $relative): string
    {
        return self::realPath($relative);
    }

    public static function exists(?string $relative): bool
    {
        $absolute = self::realPath($relative);

        return $absolute !== '' && is_file($absolute);
    }

    private static function realPath(?string $relative): string
    {
        if (! SignaturePath::contained($relative)) {
            return '';
        }

        $root = realpath(Storage::disk('local')->path(''));
        $absolute = realpath(Storage::disk('local')->path($relative));

        if ($root === false || $absolute === false) {
            return '';
        }

        $root = rtrim($root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;

        return str_starts_with($absolute, $root) ? $absolute : '';
    }

    /**
     * Authorized URL for a stored photo, or null when the user has none. The
     * endpoint re-checks visibility on every request.
     */
    public static function urlFor(int $userId, ?string $relative): ?string
    {
        if ($relative === null || $relative === '') {
            return null;
        }

        return route('profile-photos.show', ['user' => $userId]);
    }
}
