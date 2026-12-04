<?php

namespace App\Support\Media;

use App\Support\Signature\SignaturePath;
use Illuminate\Support\Facades\Storage;

/**
 * Attendance photos and change-package evidence are private: they show a
 * person's face and, for change packages, internal operational detail. They
 * live on the private `local` disk and are never web-served — a caller either
 * embeds the bytes into a PDF or receives an authorized URL that re-checks
 * visibility on every request.
 *
 * This mirrors {@see SignaturePath} deliberately: the
 * three evidence types must not drift apart, because the failure mode of the
 * drift is silent public exposure (ship review: both were previously stored on
 * the `public` disk, so `/storage/attendances/...` and
 * `/storage/change-attachments/...` were downloadable without authentication).
 *
 * Every path that reaches {@see Storage::path()} is checked for containment
 * ({@see SignaturePath::contained()}): the value stored in the database is
 * treated as untrusted even though the normal write paths never accept it
 * from a request.
 */
class PrivateMediaPath
{
    /**
     * Absolute path on the private disk, or '' when the path is missing or
     * escapes the disk root. Callers decide whether the file must actually
     * exist; '' is already their "no file" signal.
     */
    public static function resolve(?string $relative): string
    {
        if (! SignaturePath::contained($relative)) {
            return '';
        }

        return Storage::disk('local')->path($relative);
    }

    /**
     * True when the relative path is contained AND names the given directory
     * by prefix. Shape-only: it performs no filesystem I/O and says nothing
     * about existence or symlinks — callers that destroy bytes add
     * {@see self::scoped()} on top (realpath containment), and callers that
     * only need a "may not exist yet" absolute path use it as the sole gate
     * before {@see Storage::path()}. One copy of the prefix predicate, so
     * the resolvers cannot drift from each other on the next hardening pass.
     */
    public static function inDirectory(?string $relative, string $directory): bool
    {
        return $relative !== null
            && SignaturePath::contained($relative)
            && str_starts_with($relative, rtrim($directory, '/').'/');
    }

    /**
     * True when a relative path is SHAPE-attributable to the given user
     * inside the given directory: contained, prefixed by the directory, and
     * named `{userId}` or `{userId}-{token}.{ext}` — the same owner-id shape
     * every upload path writes. Shape-only: it performs no filesystem I/O
     * and says nothing about existence or symlinks, so it can never confuse
     * a missing file with a tampered one.
     *
     * The single source for owner attribution across media kinds (ship
     * review #46): SignaturePath::owned() and ProfilePhotoPath::owned()
     * delegate here instead of keeping sibling regexes, so the shape
     * cannot drift from the naming scheme the stores write.
     */
    public static function shapeOwned(
        ?string $relative,
        string $directory,
        int $userId,
        string $extensions,
    ): bool {
        if (! self::inDirectory($relative, $directory)) {
            return false;
        }

        return preg_match(self::ownedPathPattern($userId, $directory, $extensions), $relative) === 1;
    }

    /**
     * The anchored FULL-PATH pattern for an owner-attributable file inside a
     * directory: `{directory}/{userId}` or `{directory}/{userId}-{token}.
     * {ext}`. `$userId === null` matches any owner (`\d+`) — the variant
     * prune commands use, since a prune scans every user's files at once.
     *
     * The single source for the owner-id shape across predicates and
     * directory scans: {@see self::shapeOwned()}, the photo quota count and
     * both prune commands match against this, so none of them can drift from
     * the naming scheme the stores write (ship review #48). Anchoring the
     * directory prefix into the pattern (instead of matching a basename
     * after a prefix check) keeps nested subdirectories OUT of the prunable
     * universe, exactly like the inline regexes this replaced.
     */
    public static function ownedPathPattern(?int $userId, string $directory, string $extensions): string
    {
        $base = preg_quote(rtrim($directory, '/'), '#');
        $owner = $userId === null ? '\d+' : preg_quote((string) $userId, '#');

        return '#^'.$base."/{$owner}(-[^/]+)?\\.({$extensions})$#";
    }

    /**
     * True when the contained relative path has bytes on the private disk.
     * Callers that must distinguish "the file is gone" (interrupted write,
     * operator cleanup — a benign dangling pointer) from "the row names a
     * file outside the owner's namespace" (tamper evidence) use this so the
     * two conditions no longer collapse into one tamper warning (ship
     * review #46 O1).
     */
    public static function fileExists(?string $relative): bool
    {
        return $relative !== null && $relative !== ''
            && SignaturePath::contained($relative)
            && Storage::disk('local')->exists($relative);
    }

    /**
     * Append the unique per-upload token as a cache-busting version query
     * (`?v={token}`). Media routes are per-user and stable, so without a
     * version the URL string after a replace is identical and the frontend
     * preview hook — keyed on that string — never refetches (ship review
     * #46 R2). Derived from the filename, not `updated_at`, so it needs no
     * query and no clock.
     */
    public static function versionedUrl(string $url, string $relative): string
    {
        $basename = pathinfo($relative, PATHINFO_FILENAME);

        // `1-abc123` → `abc123`; a legacy fixed-name file (`1`) has no token
        // and falls back to the basename itself.
        $version = str_contains($basename, '-')
            ? (string) substr($basename, strrpos($basename, '-') + 1)
            : $basename;

        return $url.'?v='.rawurlencode($version);
    }

    /**
     * Content-Type declared from the actual bytes, never from the
     * (tamperable) extension: an extension mismatch must fail closed to
     * application/octet-stream rather than mislabel the payload.
     * Shared by every media stream endpoint so the twins cannot disagree
     * on labeling (ship review #46: the signature stream hardcoded
     * image/png while its photo twin derived it from the bytes).
     */
    public static function imageMimeFor(string $absolutePath): string
    {
        $info = @getimagesize($absolutePath);

        return is_array($info) && isset($info['mime'])
            && in_array($info['mime'], ['image/jpeg', 'image/png', 'image/webp'], true)
            ? $info['mime']
            : 'application/octet-stream';
    }

    /**
     * Absolute path for a row written before the private-disk cutover.
     *
     * The private disk is authoritative; the public disk is consulted only so
     * PDFs keep rendering between deploying this code and running
     * `media:migrate-private`. Returns '' when neither has the file, which
     * callers already treat as "no evidence".
     */
    public static function resolveAny(?string $relative): string
    {
        if (! SignaturePath::contained($relative)) {
            return '';
        }

        foreach (['local', 'public'] as $disk) {
            // Realpath containment, not just the prefix check: an in-root
            // symlink whose target is a sibling private file must resolve to
            // '' — PDF embedders and the stream endpoint must not read
            // through it (ship review #44 Low; the delete path has refused
            // symlinks since #31). A missing file reads '' like "no
            // evidence", keeping the legacy public-disk fallback intact.
            $root = realpath(Storage::disk($disk)->path(''));
            $absolute = realpath(Storage::disk($disk)->path($relative));

            if ($root === false || $absolute === false) {
                continue;
            }

            $root = rtrim($root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;

            if (str_starts_with($absolute, $root)) {
                return $absolute;
            }
        }

        return '';
    }

    /**
     * Absolute path of an EXISTING file, private disk first, public disk as
     * the legacy fallback. Unlike {@see self::resolveAny()} this guarantees
     * the file actually exists at the returned location: use it whenever the
     * caller reads or rewrites bytes in place, so a stale row that names a
     * file only the public disk has never points the write at an empty
     * private-disk path (ship review #33: `media:resize-attendance` read the
     * legacy public bytes but resized into a private path that was never
     * written, because `Storage::disk('local')->put()` under `throw => false`
     * silently no-ops when the parent directory is missing).
     */
    public static function resolveExistingAny(?string $relative): string
    {
        $resolved = self::resolveAny($relative);

        return $resolved !== '' && is_file($resolved) ? $resolved : '';
    }

    /**
     * True when the file exists on either disk (see {@see self::resolveAny()}).
     */
    public static function existsAny(?string $relative): bool
    {
        if (! SignaturePath::contained($relative)) {
            return false;
        }

        return Storage::disk('local')->exists($relative)
            || Storage::disk('public')->exists($relative);
    }

    /**
     * True when a contained, storage-relative path exists on the private disk.
     */
    public static function exists(?string $relative): bool
    {
        return SignaturePath::contained($relative) && Storage::disk('local')->exists($relative);
    }

    /**
     * Authorized URL for an attendance photo, or null when none is stored.
     * The client must be authenticated; the endpoint re-checks visibility.
     */
    public static function attendanceUrl(int $reportId, int $attendanceId, ?string $relative): ?string
    {
        if ($relative === null || $relative === '') {
            return null;
        }

        return route('attendances.photo', [
            'report' => $reportId,
            'attendance' => $attendanceId,
        ]);
    }

    /**
     * True when the relative path is contained AND scoped to the given
     * directory, after realpath resolution. Deleting uses this, not bare
     * containment: a delete DESTROYS bytes, so a tampered row value or a
     * symlink pointing at a sibling directory must not be actionable.
     */
    public static function scoped(string $relative, string $directory): bool
    {
        if (! self::inDirectory($relative, $directory)) {
            return false;
        }

        // A symlink inside the directory can resolve to a sibling private
        // file: deleting through it would destroy unrelated evidence (ship
        // review #31). Verify the resolved target stays in the directory.
        $root = realpath(Storage::disk('local')->path(rtrim($directory, '/')));
        $absolute = realpath(Storage::disk('local')->path($relative));

        if ($root === false || $absolute === false) {
            return false;
        }

        return str_starts_with($absolute, rtrim($root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR);
    }

    /**
     * True when the path is contained, names the directory by prefix, and —
     * once resolved on the disk that actually holds it — still sits inside
     * that directory. Use when REWRITING an existing file in place.
     * {@see self::scoped()} additionally refuses anything not on the private
     * disk; a legacy row whose bytes live only on the public disk fails that
     * check and must still be readable and resizable (ship review #33).
     */
    public static function scopedExistingAny(string $relative, string $directory): bool
    {
        if (! self::inDirectory($relative, $directory)) {
            return false;
        }

        $resolved = realpath(self::resolveExistingAny($relative));
        if ($resolved === false) {
            return false;
        }

        foreach (['local', 'public'] as $disk) {
            $root = realpath(Storage::disk($disk)->path(rtrim($directory, '/')));

            if ($root !== false
                && str_starts_with($resolved, rtrim($root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR)) {
                return true;
            }
        }

        return false;
    }
}
