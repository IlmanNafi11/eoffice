<?php

namespace App\Domains\Organization\Http\Controllers;

use App\Domains\Organization\Http\Requests\UpdateProfileRequest;
use App\Domains\Organization\Http\Requests\UploadProfilePhotoRequest;
use App\Domains\Organization\Http\Requests\UploadSignatureRequest;
use App\Domains\Organization\Http\Resources\UserResource;
use App\Exceptions\ApiException;
use App\Support\Http\ApiResponse;
use App\Support\ProfilePhoto\ProfilePhotoPath;
use App\Support\ProfilePhoto\ProfilePhotoStore;
use App\Support\Signature\SignaturePath;
use App\Support\Signature\SignatureServiceInterface;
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

        // Same per-user lock as deleteSignature: the delete's unlink must not
        // race this pointer commit. Unique filenames (ImageSignatureService)
        // already make the bytes race-safe; the lock keeps the pointer and
        // the old-file cleanup serialized. TTL 30s comfortably exceeds
        // normalize()'s bounded decode runtime (the 16M-px budget from
        // PdfImage::maxDecodedPixels() caps any single decode), and expiry
        // degrades gracefully anyway — unique names keep the bytes safe;
        // worst case is pointer last-write-wins plus an orphan the daily
        // prune collects. block(3) is the client waiting, not the lock
        // lifetime (ship review #41: 5s was shorter than a slow decode).
        //
        // Single-node assumption: with CACHE_DRIVER=file the lock lives on
        // local disk, so it serializes per app node only. Unique filenames
        // keep the bytes race-safe even across nodes; only the pointer
        // commit ordering degrades. Move to a shared cache store before any
        // multi-node deployment (same lesson as ship review #36's Postgres
        // claim swap).
        return Cache::lock("signature:{$user->id}", 30)->block(3, function () use ($user, $file) {
            $path = $this->signatureService->normalize(
                $file->getRealPath(),
                $user->id,
            );

            // Read the pointer INSIDE the lock from a FRESH row: `$user` was
            // hydrated before acquiring the lock, so a racing upload that
            // committed first would otherwise be invisible and the delete
            // below would unlink its newer bytes (same rule as deleteSignature).
            $oldPath = $user->fresh()->signature_path;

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

            if ($oldPath !== null && ! SignaturePath::owned($user->id, $oldPath)) {
                // A tampered row pointing into a sibling private directory
                // or at another user's file is quarantined as evidence and
                // logged, never erased (same rule as deletePhoto and
                // UserController::erasePrivateMedia, ship review #41).
                Log::warning('signature.upload.skipped_tampered_path', [
                    'user_id' => $user->id,
                    'path' => addcslashes($oldPath, "\0..\37\\"),
                ]);
            } elseif (SignaturePath::owned($user->id, $oldPath) && ! Storage::disk('local')->delete($oldPath)) {
                Log::warning('signature.upload.old_file_unremovable', [
                    'user_id' => $user->id,
                    'path' => addcslashes($oldPath, "\0..\37\\"),
                ]);
            }

            return ApiResponse::ok([
                'signature_url' => SignaturePath::urlFor($user->id, $path),
            ], 'Tanda tangan berhasil diunggah.');
        });
    }

    public function uploadPhoto(UploadProfilePhotoRequest $request): JsonResponse
    {
        $user = $request->user();
        $oldPath = $user->photo_path;

        // Count only this user's files, stopping at the cap. The early exit
        // keeps the scan bounded as the shared directory grows (ship #30 L).
        $count = 0;
        $prefix = $user->id.'-';
        foreach (Storage::disk('local')->files('profile-photos') as $file) {
            if (str_starts_with(basename($file), $prefix) && ++$count >= ProfilePhotoStore::MAX_FILES_PER_USER) {
                throw ValidationException::withMessages([
                    'photo' => ['Batas foto profil per pengguna telah tercapai.'],
                ]);
            }
        }

        $path = ProfilePhotoStore::store($request->file('photo'), $user->id);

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

        if (ProfilePhotoPath::scoped($oldPath, 'profile-photos')) {
            Storage::disk('local')->delete($oldPath);
        }

        return ApiResponse::ok([
            'photo_url' => ProfilePhotoPath::urlFor($user->id, $path),
        ], 'Foto profil berhasil diunggah.');
    }

    public function deletePhoto(Request $request): JsonResponse
    {
        $user = $request->user();
        $path = $user->photo_path;

        // Commit the pointer change first: a DB failure must leave the file
        // intact, otherwise a restored pointer references deleted bytes
        // (ship review #30 B2). The file is removed only after the commit.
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

        if (ProfilePhotoPath::scoped($path, 'profile-photos')) {
            if (! Storage::disk('local')->delete($path)) {
                Log::warning('profile_photos.delete.unremovable_file', [
                    'user_id' => $user->id,
                    'path' => addcslashes($path, "\0..\37\\"),
                ]);
            }
        } elseif ($path !== null && $path !== '') {
            // A tampered row pointing outside the photo directory is
            // quarantined as evidence and logged, never erased (same rule as
            // UserController::erasePrivateMedia, ship review #41).
            Log::warning('profile_photos.delete.skipped_tampered_path', [
                'user_id' => $user->id,
                'path' => addcslashes($path, "\0..\37\\"),
            ]);
        }

        return ApiResponse::ok(['photo_url' => null], 'Foto profil berhasil dihapus.');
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
        return Cache::lock("signature:{$user->id}", 30)->block(3, function () use ($user) {
            // Read the pointer INSIDE the lock: a pointer read before the
            // lock could be replaced by a racing upload's commit, and the
            // delete would then null the fresh pointer (ship review #41).
            $path = $user->fresh()->signature_path;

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
            // evidence and logged, never erased (same rule as
            // deletePhoto/erasePrivateMedia, ship review #41).
            if ($user->fresh()->signature_path !== null) {
                // A racing re-upload re-committed a pointer between the
                // delete's commit and this check: its bytes are live again,
                // so the old file must stay (pointer double-check invariant).
            } elseif (! SignaturePath::owned($user->id, $path)) {
                Log::warning('signature.delete.skipped_tampered_path', [
                    'user_id' => $user->id,
                    'path' => addcslashes((string) $path, "\0..\37\\"),
                ]);
            } elseif (! Storage::disk('local')->delete($path)) {
                Log::warning('signature.delete.unremovable_file', [
                    'user_id' => $user->id,
                    'path' => addcslashes((string) $path, "\0..\37\\"),
                ]);
            }

            return ApiResponse::ok(['signature_url' => null], 'Tanda tangan berhasil dihapus.');
        });
    }
}
