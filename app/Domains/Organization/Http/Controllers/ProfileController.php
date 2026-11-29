<?php

namespace App\Domains\Organization\Http\Controllers;

use App\Domains\Organization\Http\Requests\UpdateProfileRequest;
use App\Domains\Organization\Http\Requests\UploadProfilePhotoRequest;
use App\Domains\Organization\Http\Requests\UploadSignatureRequest;
use App\Domains\Organization\Http\Resources\UserResource;
use App\Support\Http\ApiResponse;
use App\Support\ProfilePhoto\ProfilePhotoPath;
use App\Support\ProfilePhoto\ProfilePhotoStore;
use App\Support\Signature\SignaturePath;
use App\Support\Signature\SignatureServiceInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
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
        $user = $request->user();
        $user->update($request->only(['phone', 'position', 'rank']));

        $fresh = $user->fresh(['team.field', 'team.leader', 'roles.permissions', 'permissions']);

        return ApiResponse::ok(new UserResource($fresh), 'Profil berhasil diperbarui.');
    }

    public function uploadSignature(UploadSignatureRequest $request): JsonResponse
    {
        $user = $request->user();
        $file = $request->file('signature');

        $path = $this->signatureService->normalize(
            $file->getRealPath(),
            $user->id,
        );

        $user->update(['signature_path' => $path]);

        return ApiResponse::ok([
            'signature_url' => SignaturePath::urlFor($user->id, $path),
        ], 'Tanda tangan berhasil diunggah.');
    }

    public function uploadPhoto(UploadProfilePhotoRequest $request): JsonResponse
    {
        $user = $request->user();
        $oldPath = $user->photo_path;

        $existing = collect(Storage::disk('local')->files('profile-photos'))
            ->filter(fn (string $path): bool => str_starts_with(
                basename($path),
                $user->id.'-',
            ));

        if ($existing->count() >= ProfilePhotoStore::MAX_FILES_PER_USER) {
            throw ValidationException::withMessages([
                'photo' => ['Batas foto profil per pengguna telah tercapai.'],
            ]);
        }

        $path = ProfilePhotoStore::store($request->file('photo'), $user->id);

        try {
            DB::transaction(fn () => $user->update(['photo_path' => $path]));
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($path);
            Log::warning('profile_photos.replace.failed', [
                'user_id' => $user->id,
                'path' => $path,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }

        if (ProfilePhotoPath::contained($oldPath) && str_starts_with($oldPath, 'profile-photos/')) {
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

        if (ProfilePhotoPath::contained($path) && str_starts_with($path, 'profile-photos/')) {
            Storage::disk('local')->delete($path);
        }

        try {
            DB::transaction(fn () => $user->update(['photo_path' => null]));
        } catch (\Throwable $e) {
            $user->update(['photo_path' => $path]);
            Log::warning('profile_photos.delete.failed', [
                'user_id' => $user->id,
                'path' => $path,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }

        return ApiResponse::ok(['photo_url' => null], 'Foto profil berhasil dihapus.');
    }
}
