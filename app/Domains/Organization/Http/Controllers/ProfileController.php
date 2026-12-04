<?php

namespace App\Domains\Organization\Http\Controllers;

use App\Domains\Organization\Http\Requests\UpdateProfileRequest;
use App\Domains\Organization\Http\Requests\UploadProfilePhotoRequest;
use App\Domains\Organization\Http\Requests\UploadSignatureRequest;
use App\Domains\Organization\Http\Resources\UserResource;
use App\Exceptions\ApiException;
use App\Support\Http\ApiResponse;
use App\Support\Media\PrivateMediaPath;
use App\Support\ProfilePhoto\ProfilePhotoPath;
use App\Support\ProfilePhoto\ProfilePhotoStore;
use App\Support\Signature\SignaturePath;
use App\Support\Signature\SignatureServiceInterface;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class ProfileController extends Controller
{
    /**
     * Per-user media locks. Two regimes share this TTL:
     *
     * - Signature: the critical section is pointer read→commit→unlink only
     *   (milliseconds). The GD decode + trim loop in `normalize()` runs
     *   OUTSIDE the lock on purpose (ship review #43).
     * - Photo: the section also runs the quota scan, the byte store and the
     *   bounded decode (preDecodeGuard caps declared pixels at ~16 MP), so its
     *   wall clock is dominated by one narrow resize, not by a pointer swap
     *   (ship review #46 O5). Never describe this lock as pointer-only.
     *
     * 30s is a safety net for the pathological case in both regimes.
     * Single-node assumption: CACHE_DRIVER=file keeps the lock on local disk,
     * serializing per app node. Unique filenames keep the bytes race-safe
     * across nodes; only the pointer commit ordering degrades there. Move to a
     * shared cache store before any multi-node deployment (ship review #36
     * lesson).
     */
    private const LOCK_TTL_SECONDS = 30;

    private const LOCK_BLOCK_SECONDS = 3;

    private const SIGNATURE_LOCK = 'signature:';

    private const PHOTO_LOCK = 'photo:';

    public function __construct(
        private SignatureServiceInterface $signatureService,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $user = $request->user()->load(['team.field', 'team.leader', 'roles.permissions', 'permissions']);

        return ApiResponse::ok(new UserResource($user));
    }

    public function update(UpdateProfileRequest $request): JsonResponse
    {
        // Jabatan (position) adalah admin-only sejak v6.18.0. Tolak secara
        // eksplisit (termasuk `null`) supaya stale client tahu kontraknya
        // berubah, bukan diabaikan diam-diam.
        if ($request->exists('position')) {
            throw new ApiException('Jabatan diatur oleh admin dan tidak dapat diubah mandiri.', 422);
        }

        $user = $request->user();
        $user->update($request->only(['phone', 'rank']));

        $fresh = $user->fresh(['team.field', 'team.leader', 'roles.permissions', 'permissions']);

        return ApiResponse::ok(new UserResource($fresh), 'Profil berhasil diperbarui.');
    }

    public function uploadSignature(UploadSignatureRequest $request): JsonResponse
    {
        $user = $request->user();
        $file = $request->file('signature');

        // Decode OUTSIDE the lock (ship review #43): normalize() is the
        // CPU-heavy part (GD decode + O(W×H) trim loop, bounded in MEMORY
        // by PdfImage::maxDecodedPixels() but not in wall-clock time), and
        // holding the lock through it expired mid-critical-section under
        // load — voiding the pointer serialization the lock exists for.
        // Unique filenames make the bytes race-safe, so only the pointer
        // read→commit→old-file-cleanup needs the lock, and that section is
        // now milliseconds — a user's own rapid-fire uploads and deletes
        // mostly stop 409ing (block(3) was the client waiting on a decode).
        $path = $this->signatureService->normalize(
            $file->getRealPath(),
            $user->id,
        );

        try {
            return Cache::lock(self::SIGNATURE_LOCK.$user->id, self::LOCK_TTL_SECONDS)
                ->block(self::LOCK_BLOCK_SECONDS, function () use ($user, $path) {
                    // Read the pointer INSIDE the lock from a FRESH row: `$user`
                    // was hydrated before acquiring the lock, so a racing upload
                    // or delete that committed first would otherwise be invisible
                    // and the cleanup below would unlink its newer bytes.
                    $oldPath = $user->fresh()?->signature_path;

                    try {
                        DB::transaction(fn () => $user->update(['signature_path' => $path]));
                    } catch (\Throwable $e) {
                        Storage::disk('local')->delete($path);
                        Log::warning('signature.upload.failed', [
                            'user_id' => $user->id,
                            'path' => addcslashes($path, "\0..\37\\"),
                            'error' => $e->getMessage(),
                        ]);

                        throw $e;
                    }

                    if ($oldPath === null || $oldPath === '') {
                        // Nothing was ever set — no log, no I/O.
                    } elseif (SignaturePath::owned($user->id, $oldPath)) {
                        if (! Storage::disk('local')->delete($oldPath)) {
                            Log::warning('signature.upload.old_file_unremovable', [
                                'user_id' => $user->id,
                                'path' => addcslashes($oldPath, "\0..\37\\"),
                            ]);
                        }
                    } elseif (SignaturePath::shapeOwned($user->id, $oldPath) && ! PrivateMediaPath::fileExists($oldPath)) {
                        // The name is still the owner's but the bytes are
                        // gone (interrupted write, operator cleanup): a
                        // benign dangling pointer, not tamper evidence
                        // (ship review #46 O1).
                        Log::info('signature.upload.dangling_pointer', [
                            'user_id' => $user->id,
                            'path' => addcslashes($oldPath, "\0..\37\\"),
                        ]);
                    } else {
                        // A tampered row pointing into a sibling private
                        // directory or at another user's file is quarantined
                        // as evidence and logged (same rule as deletePhoto
                        // and UserController::erasePrivateMedia, ship
                        // review #41).
                        Log::warning('signature.upload.skipped_tampered_path', [
                            'user_id' => $user->id,
                            'path' => addcslashes($oldPath, "\0..\37\\"),
                        ]);
                    }

                    return ApiResponse::ok([
                        'signature_url' => SignaturePath::urlFor($user->id, $path),
                    ], 'Tanda tangan berhasil diunggah.');
                });
        } catch (LockTimeoutException $e) {
            // The bytes were written before the lock (decode ran outside it);
            // a contended upload must not strand them for the daily prune.
            Storage::disk('local')->delete($path);

            throw $e;
        }
    }

    public function uploadPhoto(UploadProfilePhotoRequest $request): JsonResponse
    {
        $user = $request->user();

        // Same per-user lock as deletePhoto (ship review #43: the photo path
        // is the twin of the signature path). UNLIKE the signature path, the
        // byte store deliberately runs INSIDE the lock (ship review #46 O5):
        // the quota check and the write must both be serialized with the
        // pointer commit, so a contended upload 409s before any bytes exist.
        // The locked section is therefore not pointer-only — its wall clock
        // includes one bounded decode (preDecodeGuard caps declared pixels
        // to ~16 MP, far under a 30s decode on target hardware), and the
        // TTL is a safety net for the pathological case, same as the
        // signature path's 30s budget.
        try {
            return Cache::lock(self::PHOTO_LOCK.$user->id, self::LOCK_TTL_SECONDS)
                ->block(self::LOCK_BLOCK_SECONDS, function () use ($user, $request) {
                    // Stop counting at the cap. The directory listing itself
                    // is O(all photos) — the early exit only bounds the
                    // counter scan (ship #30 L; per-user subdirectories would
                    // be the real fix once this directory grows).
                    $count = 0;
                    // Count BOTH owner shapes the prune and owned() accept:
                    // unique `{id}-{token}.{ext}` and legacy `{id}.{ext}`,
                    // via the shared pattern. Counting only the prefixed form
                    // let a user with legacy files exceed the cap (ship
                    // review #47); an inline regex here could drift from the
                    // predicate again (ship review #48).
                    $pattern = PrivateMediaPath::ownedPathPattern($user->id, ProfilePhotoPath::DIRECTORY, ProfilePhotoPath::EXTENSIONS);
                    foreach (Storage::disk('local')->files('profile-photos') as $file) {
                        if (preg_match($pattern, $file) && ++$count >= ProfilePhotoStore::MAX_FILES_PER_USER) {
                            throw ValidationException::withMessages([
                                'photo' => ['Batas foto profil per pengguna telah tercapai.'],
                            ]);
                        }
                    }

                    $path = ProfilePhotoStore::store($request->file('photo'), $user->id);

                    // Read the pointer INSIDE the lock from a FRESH row: the
                    // hydrated model may be stale behind a racing commit, and
                    // the cleanup below must unlink the row's real old file.
                    $oldPath = $user->fresh()?->photo_path;

                    try {
                        DB::transaction(fn () => $user->update(['photo_path' => $path]));
                    } catch (\Throwable $e) {
                        Storage::disk('local')->delete($path);
                        Log::warning('profile_photos.replace.failed', [
                            'user_id' => $user->id,
                            'path' => addcslashes($path, "\0..\37\\"),
                            'error' => $e->getMessage(),
                        ]);

                        throw $e;
                    }

                    if ($oldPath === null || $oldPath === '') {
                        // Nothing was ever set — no log, no I/O.
                    } elseif (ProfilePhotoPath::owned($user->id, $oldPath)) {
                        if (! Storage::disk('local')->delete($oldPath)) {
                            Log::warning('profile_photos.replace.unremovable_file', [
                                'user_id' => $user->id,
                                'path' => addcslashes((string) $oldPath, "\0..\37\\"),
                            ]);
                        }
                    } elseif (ProfilePhotoPath::shapeOwned($user->id, $oldPath) && ! PrivateMediaPath::fileExists($oldPath)) {
                        // The name is still the owner's but the bytes are
                        // gone: a benign dangling pointer, not tamper
                        // evidence (ship review #46 O1).
                        Log::info('profile_photos.replace.dangling_pointer', [
                            'user_id' => $user->id,
                            'path' => addcslashes($oldPath, "\0..\37\\"),
                        ]);
                    } else {
                        // A tampered row pointing outside the owner's photo
                        // files (unscoped or another user's) is quarantined
                        // as evidence and logged (same rule as
                        // deletePhoto/erasePrivateMedia, ship review #44).
                        Log::warning('profile_photos.replace.skipped_tampered_path', [
                            'user_id' => $user->id,
                            'path' => addcslashes($oldPath, "\0..\37\\"),
                        ]);
                    }

                    return ApiResponse::ok([
                        'photo_url' => ProfilePhotoPath::urlFor($user->id, $path),
                    ], 'Foto profil berhasil diunggah.');
                });
        } catch (LockTimeoutException $e) {
            // The quota check and the byte store both run INSIDE the lock
            // now, so a contended upload 409s before any bytes exist —
            // there is nothing to clean up (ship review #46 O5).
            throw $e;
        }
    }

    public function deletePhoto(Request $request): JsonResponse
    {
        $user = $request->user();

        return Cache::lock(self::PHOTO_LOCK.$user->id, self::LOCK_TTL_SECONDS)
            ->block(self::LOCK_BLOCK_SECONDS, function () use ($user) {
                // Read the pointer INSIDE the lock: a pointer read before the
                // lock could be replaced by a racing upload's commit, and the
                // delete would then null the fresh pointer (ship review #43,
                // same invariant as deleteSignature).
                $path = $user->fresh()?->photo_path;

                // Commit the pointer change first: a DB failure must leave
                // the file intact, otherwise a restored pointer references
                // deleted bytes (ship review #30 B2).
                try {
                    DB::transaction(fn () => $user->update(['photo_path' => null]));
                } catch (\Throwable $e) {
                    Log::warning('profile_photos.delete.failed', [
                        'user_id' => $user->id,
                        'path' => addcslashes((string) $path, "\0..\37\\"),
                        'error' => $e->getMessage(),
                    ]);

                    throw $e;
                }

                if ($user->fresh()?->photo_path !== null) {
                    // A racing re-upload re-committed a pointer between the
                    // delete's commit and this check: its bytes are live
                    // again, so the old file must stay (pointer double-check
                    // invariant).
                } elseif ($path === null || $path === '') {
                    // Nothing was ever set (idempotent delete) — no log, no I/O.
                } elseif (ProfilePhotoPath::owned($user->id, $path)) {
                    if (! Storage::disk('local')->delete($path)) {
                        Log::warning('profile_photos.delete.unremovable_file', [
                            'user_id' => $user->id,
                            'path' => addcslashes($path, "\0..\37\\"),
                        ]);
                    }
                } elseif (ProfilePhotoPath::shapeOwned($user->id, $path) && ! PrivateMediaPath::fileExists($path)) {
                    // The name is still the owner's but the bytes are gone
                    // (interrupted write, operator cleanup): a benign
                    // dangling pointer, not tamper evidence (ship review
                    // #46 O1).
                    Log::info('profile_photos.delete.dangling_pointer', [
                        'user_id' => $user->id,
                        'path' => addcslashes($path, "\0..\37\\"),
                    ]);
                } else {
                    // A tampered row pointing outside the owner's photo
                    // files (unscoped or another user's) is quarantined as
                    // evidence and logged (same rule as
                    // UserController::erasePrivateMedia, ship review #44).
                    Log::warning('profile_photos.delete.skipped_tampered_path', [
                        'user_id' => $user->id,
                        'path' => addcslashes($path, "\0..\37\\"),
                    ]);
                }

                return ApiResponse::ok(['photo_url' => null], 'Foto profil berhasil dihapus.');
            });
    }

    public function deleteSignature(Request $request): JsonResponse
    {
        $user = $request->user();

        // Unique per-upload filenames (ImageSignatureService) make the
        // delete's unlink unable to erase bytes a re-upload just wrote —
        // names never collide, so the byte race is structurally impossible.
        // The per-user lock serializes the pointer commits (delete nulls,
        // upload commits) so the delete's stale-pointer check below cannot
        // interleave with an upload's commit (ship review #40/#41).
        return Cache::lock(self::SIGNATURE_LOCK.$user->id, self::LOCK_TTL_SECONDS)
            ->block(self::LOCK_BLOCK_SECONDS, function () use ($user) {
                // Read the pointer INSIDE the lock: a pointer read before the
                // lock could be replaced by a racing upload's commit, and the
                // delete would then null the fresh pointer (ship review #41).
                $path = $user->fresh()?->signature_path;

                // Commit the pointer change first: a DB failure must leave the
                // file intact, otherwise a restored pointer references deleted
                // bytes (same ordering as deletePhoto).
                try {
                    DB::transaction(fn () => $user->update(['signature_path' => null]));
                } catch (\Throwable $e) {
                    Log::warning('signature.delete.failed', [
                        'user_id' => $user->id,
                        'path' => addcslashes((string) $path, "\0..\37\\"),
                        'error' => $e->getMessage(),
                    ]);

                    throw $e;
                }

                // Scoped AND owned: a tampered row pointing into a sibling
                // private directory or at another user's file is quarantined as
                // evidence and logged (the bytes survive the next daily prune
                // only if they match the signature naming scheme — see
                // PruneOrphanSignatures). Null/empty is a normal no-op, never a
                // tamper signal (same guard as deletePhoto, ship review #41).
                if ($user->fresh()?->signature_path !== null) {
                    // A racing re-upload re-committed a pointer between the
                    // delete's commit and this check: its bytes are live again,
                    // so the old file must stay (pointer double-check invariant).
                } elseif ($path === null || $path === '') {
                    // Nothing was ever set (idempotent delete) — no log, no I/O.
                } elseif (SignaturePath::owned($user->id, $path)) {
                    if (! Storage::disk('local')->delete($path)) {
                        Log::warning('signature.delete.unremovable_file', [
                            'user_id' => $user->id,
                            'path' => addcslashes($path, "\0..\37\\"),
                        ]);
                    }
                } elseif (SignaturePath::shapeOwned($user->id, $path) && ! PrivateMediaPath::fileExists($path)) {
                    // The name is still the owner's but the bytes are gone
                    // (interrupted write, operator cleanup): a benign
                    // dangling pointer, not tamper evidence (ship review
                    // #46 O1).
                    Log::info('signature.delete.dangling_pointer', [
                        'user_id' => $user->id,
                        'path' => addcslashes($path, "\0..\37\\"),
                    ]);
                } else {
                    Log::warning('signature.delete.skipped_tampered_path', [
                        'user_id' => $user->id,
                        'path' => addcslashes($path, "\0..\37\\"),
                    ]);
                }

                return ApiResponse::ok(['signature_url' => null], 'Tanda tangan berhasil dihapus.');
            });
    }
}
