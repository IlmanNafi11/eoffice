<?php

namespace App\Support\Signature;

use App\Support\Media\PrivateMediaPath;
use Illuminate\Support\Facades\Storage;

/**
 * Single home for resolving storage-relative signature paths to absolute
 * files. Signatures live on the private `local` disk (storage/app/signatures)
 * and are never web-served: callers either embed the bytes into a PDF or hand
 * the client an authorized URL from {@see self::urlFor()}.
 *
 * Every path that reaches {@see Storage::path()} is checked for containment:
 * the value stored in the database is treated as untrusted even though the
 * normal write paths never accept it from a request (ship review #3: a
 * tampered row containing `../` must not escape storage/app).
 */
class SignaturePath
{
    private const DIRECTORY = 'signatures';

    /**
     * True when the relative path stays inside the disk root: no `..`
     * segments, no absolute prefix, no backslashes (Windows separators on
     * a POSIX host would bypass naive prefix checks), and no URL-encoded or
     * null-byte payload (ship review #4: a row value like `%2e%2e%2f` or
     * `..%00.png` currently has no reachable caller that passes it to
     * Storage::path() un-decoded — this keeps it that way even if a future
     * endpoint forwards a request string).
     */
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
     * Absolute path on the private disk, or '' when the path is missing or
     * escapes the disk root. Callers decide whether the file must actually
     * exist; '' is already their "no file" signal.
     */
    public static function resolve(?string $relative): string
    {
        if (! self::contained($relative)) {
            return '';
        }

        return Storage::disk('local')->path($relative);
    }

    /**
     * True when a contained, storage-relative path exists on the disk.
     */
    public static function exists(?string $relative): bool
    {
        return self::contained($relative) && Storage::disk('local')->exists($relative);
    }

    /**
     * Authorized URL for a signature file, or null when the user has none.
     * The client must be authenticated; the endpoint re-checks visibility.
     */
    public static function urlFor(int $userId, ?string $relative): ?string
    {
        if ($relative === null || $relative === '') {
            return null;
        }

        return route('signatures.show', ['user' => $userId]);
    }

    /**
     * True when the relative path is contained AND resolves inside the
     * signature directory. A tampered row pointing into a sibling private
     * directory (`profile-photos/…`) must be quarantined as evidence, not
     * erased — the same rule {@see PrivateMediaPath::scoped()}
     * enforces for attendance/change evidence (ship review #40).
     */
    public static function scoped(?string $relative): bool
    {
        if ($relative === null || ! self::contained($relative)) {
            return false;
        }

        if (! str_starts_with($relative, self::DIRECTORY.'/')) {
            return false;
        }

        // A symlink inside signatures/ can resolve to a sibling private file:
        // deleting through it would destroy unrelated evidence (ship #31).
        $root = realpath(Storage::disk('local')->path(self::DIRECTORY));
        $absolute = realpath(Storage::disk('local')->path($relative));

        if ($root === false || $absolute === false) {
            return false;
        }

        return str_starts_with($absolute, rtrim($root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR);
    }
}
