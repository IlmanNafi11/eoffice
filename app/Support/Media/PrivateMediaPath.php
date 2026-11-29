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

        if (Storage::disk('local')->exists($relative)) {
            return Storage::disk('local')->path($relative);
        }

        if (Storage::disk('public')->exists($relative)) {
            return Storage::disk('public')->path($relative);
        }

        return '';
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
        if (! SignaturePath::contained($relative)
            || ! str_starts_with($relative, rtrim($directory, '/').'/')) {
            return false;
        }

        // A symlink inside the directory can resolve to a sibling private
        // file: reading or deleting through it must not touch unrelated
        // evidence (ship review #31). For a legacy row whose bytes still live
        // on the public disk, the private-side path does not exist yet — the
        // untrusted part of the path is already checked by contained(), so
        // such a path is safe before it is copied into the private disk.
        $rootPath = Storage::disk('local')->path(rtrim($directory, '/'));
        if (! is_dir($rootPath)) {
            mkdir($rootPath, 0777, true);
        }
        $root = realpath($rootPath);

        $absolute = realpath(Storage::disk('local')->path($relative));
        if ($absolute === false) {
            return ! self::pathEscapesRoot($relative, $root, $directory);
        }

        return str_starts_with($absolute, rtrim($root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR);
    }

    private static function pathEscapesRoot(string $relative, string $root, string $directory): bool
    {
        $relativePrefix = rtrim($directory, '/').DIRECTORY_SEPARATOR;
        $cursor = $root;
        foreach (explode('/', substr($relative, strlen($relativePrefix))) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return true;
            }
            $cursor .= DIRECTORY_SEPARATOR.$segment;
            if (is_link($cursor)) {
                return true;
            }
        }

        return false;
    }
}
