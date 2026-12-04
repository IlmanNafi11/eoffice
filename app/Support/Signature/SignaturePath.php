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
    public const DIRECTORY = 'signatures';

    /**
     * The single extension set this directory accepts. Signature uploads are
     * normalized to PNG by ImageSignatureService, so every predicate and
     * regex over `signatures/` must use exactly this string — sharing it from
     * one constant keeps owned(), shapeOwned(), the prune regex and the
     * erasure classification from drifting apart (ship review #48).
     */
    public const EXTENSIONS = 'png';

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
     * Absolute path on the private disk, or '' when the path is unscoped.
     * Scoped, not merely contained: every consumer embeds these bytes into an
     * artifact (PDF) or streams them to a user, so a tampered row pointing
     * into a sibling private directory (`profile-photos/…`) must resolve to
     * '' exactly like the stream endpoint refuses it (ship review #41: the
     * read paths must not drift from the delete path's threat model).
     *
     * Realpath containment, not just the prefix check: an in-root symlink
     * whose target is a sibling private file must resolve to '' — the PDF
     * embedders and the stream endpoint must not read through it (ship
     * review #44 Low; the delete path has refused symlinks since #31). A
     * missing file still resolves to '' (callers keep doing their own
     * is_file), and the prefix predicate itself is
     * {@see PrivateMediaPath::inDirectory()} — one shared copy, not a fourth
     * inline reimplementation.
     */
    public static function resolve(?string $relative): string
    {
        if (! PrivateMediaPath::inDirectory($relative, self::DIRECTORY)) {
            return '';
        }

        $root = realpath(Storage::disk('local')->path(self::DIRECTORY));
        $absolute = realpath(Storage::disk('local')->path($relative));

        if ($root === false || $absolute === false) {
            return '';
        }

        $root = rtrim($root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;

        return str_starts_with($absolute, $root) ? $absolute : '';
    }

    /**
     * True when a scoped, storage-relative path exists on the disk. Scoped,
     * not merely contained: PDF export gates on this, and a tampered
     * sibling-directory pointer must read as "missing" everywhere, not only
     * at the stream endpoint (ship review #41: the read paths must not drift
     * from the delete path's threat model).
     */
    public static function exists(?string $relative): bool
    {
        return self::scoped($relative) && Storage::disk('local')->exists($relative);
    }

    /**
     * Authorized URL for a signature file, or null when the user has none.
     * The client must be authenticated; the endpoint re-checks visibility.
     *
     * The URL is versioned with the unique per-upload token (`?v={token}`):
     * the route itself is per-user and stable, so without the version the
     * string after a replace is identical and the frontend preview hook —
     * keyed on the URL string — never refetches, leaving a stale signature
     * on screen (ship review #46 R2). Same scheme as ProfilePhotoPath.
     */
    public static function urlFor(int $userId, ?string $relative): ?string
    {
        if ($relative === null || $relative === '') {
            return null;
        }

        return PrivateMediaPath::versionedUrl(route('signatures.show', ['user' => $userId]), $relative);
    }

    /**
     * True when the relative path is contained AND resolves inside the
     * signature directory. A tampered row pointing into a sibling private
     * directory (`profile-photos/…`) must be quarantined as evidence, not
     * erased. Delegates to the canonical {@see PrivateMediaPath::scoped()}
     * so this predicate cannot drift from the one guarding attendance and
     * change evidence (ship review #41: two copies of a security predicate
     * diverge on the next hardening pass).
     */
    public static function scoped(?string $relative): bool
    {
        return $relative !== null && PrivateMediaPath::scoped($relative, self::DIRECTORY);
    }

    /**
     * True when the path is scoped AND owned by the given user. Signature
     * files embed the owner id, so a tampered row naming another user's file
     * must never be erased by this user's delete — quarantine it as evidence
     * like any unscoped pointer (ship review #41).
     *
     * Both naming schemes are owned: the unique-per-upload
     * `signatures/{id}-{token}.png` and the legacy fixed
     * `signatures/{id}.png` written before v6.18.0. Accepting the legacy
     * shape is what lets an upload clean up the previous fixed-name file
     * instead of stranding it as an unprunable orphan (ship review #41).
     * The owner-id shape lives in {@see PrivateMediaPath::shapeOwned()} so
     * this predicate and the photo twin cannot drift (ship review #46).
     */
    public static function owned(int $userId, ?string $relative): bool
    {
        return self::scoped($relative)
            && PrivateMediaPath::shapeOwned($relative, self::DIRECTORY, $userId, self::EXTENSIONS);
    }

    /**
     * Shape-only ownership: contained, inside `signatures/`, and named after
     * the owner. No realpath and no existence check, so a dangling pointer
     * (bytes gone, name still the owner's) reads true and stays distinct
     * from a tampered pointer (ship review #46 O1).
     */
    public static function shapeOwned(int $userId, ?string $relative): bool
    {
        return PrivateMediaPath::shapeOwned($relative, self::DIRECTORY, $userId, self::EXTENSIONS);
    }

    /**
     * Absolute path for an owned signature, or '' when the pointer is
     * missing, unscoped, another user's, or the bytes are gone. PDF embedders
     * must gate on this, not on resolve() alone: resolve() only enforces
     * containment, so a tampered row naming another user's file inside
     * `signatures/` would inline that user's identity document into a PDF the
     * exporter can legitimately generate (ship review #48 — read parity with
     * the stream endpoints' owned() gate).
     */
    public static function resolveOwned(int $userId, ?string $relative): string
    {
        if (! self::owned($userId, $relative)) {
            return '';
        }

        return self::resolve($relative);
    }
}
