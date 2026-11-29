<?php

namespace App\Support\ProfilePhoto;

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
        if ($relative === null || $relative === '') {
            return false;
        }

        if (str_contains($relative, '\\') || str_starts_with($relative, '/')) {
            return false;
        }

        if (str_contains($relative, "\0") || preg_match('/%(?:2e|2f|5c|00)/i', $relative)) {
            return false;
        }

        return ! in_array('..', explode('/', $relative), true);
    }

    /**
     * Absolute path on the private disk, or '' for a missing/unsafe path.
     */
    public static function resolve(?string $relative): string
    {
        if (! self::contained($relative)) {
            return '';
        }

        return Storage::disk('local')->path($relative);
    }

    public static function exists(?string $relative): bool
    {
        return self::contained($relative) && Storage::disk('local')->exists($relative);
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
