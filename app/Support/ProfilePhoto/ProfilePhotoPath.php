<?php

namespace App\Support\ProfilePhoto;

use App\Support\Media\PrivateMediaPath;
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
    public const DIRECTORY = 'profile-photos';

    /**
     * The single extension set this directory accepts (what
     * ProfilePhotoStore can write). Every predicate and regex over
     * `profile-photos/` must use exactly this string, so owned(),
     * shapeOwned(), the quota scan, the prune regex and the erasure
     * classification cannot drift apart (ship review #48).
     */
    public const EXTENSIONS = 'png|jpe?g|webp';

    public static function contained(?string $relative): bool
    {
        return SignaturePath::contained($relative);
    }

    /**
     * True only for a contained path that resolves inside the requested
     * directory. Realpath prevents a symlink from pointing at an unrelated
     * private file, including a sibling directory under the same disk root
     * (ship reviews #30 and #31). Delegates the prefix check to the shared
     * {@see PrivateMediaPath::inDirectory()} predicate so this copy cannot
     * drift from the one guarding signatures and evidence (ship review #44).
     */
    public static function scoped(?string $relative, string $directory): bool
    {
        if (! PrivateMediaPath::inDirectory($relative, $directory)) {
            return false;
        }

        return self::resolveInDirectory($relative, $directory) !== '';
    }

    /**
     * Absolute path on the private disk, or '' for a missing/unsafe path.
     * Use resolveInDirectory() when the target must stay in a subdirectory;
     * this only enforces the disk root.
     */
    public static function resolve(?string $relative): string
    {
        return self::realPath($relative);
    }

    /**
     * True when the path is scoped AND owned by the given user. Photo
     * filenames embed the owner id (`profile-photos/{id}-{token}.{ext}`,
     * written by ProfilePhotoStore since the private-disk cutover), so a
     * tampered row naming another user's file must never be erased by this
     * user's delete or replace — quarantine it as evidence like any unscoped
     * pointer (ship review #44, mirroring SignaturePath::owned()).
     *
     * The owner-id shape lives in {@see PrivateMediaPath::shapeOwned()} so
     * this predicate and its signature twin cannot drift (ship review #46).
     * The token charset is left open (`[^/]+`), mirroring the signature
     * scheme and the prune regex: Str::random() charsets may change, and
     * ownership must not depend on them.
     */
    public static function owned(int $userId, ?string $relative): bool
    {
        return self::scoped($relative, self::DIRECTORY)
            && PrivateMediaPath::shapeOwned($relative, self::DIRECTORY, $userId, self::EXTENSIONS);
    }

    /**
     * Shape-only ownership: contained, inside `profile-photos/`, and named
     * after the owner. No realpath and no existence check, so a dangling
     * pointer (bytes gone, name still the owner's) reads true and stays
     * distinct from a tampered pointer (ship review #46 O1).
     */
    public static function shapeOwned(int $userId, ?string $relative): bool
    {
        return PrivateMediaPath::shapeOwned($relative, self::DIRECTORY, $userId, self::EXTENSIONS);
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
     * Absolute path resolved inside the requested directory, or '' when the
     * target escapes it (including an in-root symlink to a sibling directory).
     */
    public static function resolveInDirectory(?string $relative, string $directory): string
    {
        $absolute = self::realPath($relative);
        if ($absolute === '') {
            return '';
        }

        $directoryRoot = realpath(Storage::disk('local')->path(rtrim($directory, '/')));
        if ($directoryRoot === false) {
            return '';
        }

        $directoryRoot = rtrim($directoryRoot, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;

        return str_starts_with($absolute, $directoryRoot) ? $absolute : '';
    }

    /**
     * Authorized URL for a stored photo, or null when the user has none. The
     * endpoint re-checks visibility on every request.
     *
     * Versioned with the unique per-upload token — see
     * {@see PrivateMediaPath::versionedUrl()} for why a stable per-user URL
     * alone leaves the frontend preview stale after a replace (ship review
     * #46 R2).
     */
    public static function urlFor(int $userId, ?string $relative): ?string
    {
        if ($relative === null || $relative === '') {
            return null;
        }

        return PrivateMediaPath::versionedUrl(route('profile-photos.show', ['user' => $userId]), $relative);
    }
}
