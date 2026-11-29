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
use Illuminate\Support\Facades\Storage;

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

        $path = ProfilePhotoStore::store($request->file('photo'), $user->id);
        $user->update(['photo_path' => $path]);

        if ($oldPath !== null && ProfilePhotoPath::contained($oldPath)) {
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

        if ($path !== null && ProfilePhotoPath::contained($path)) {
            Storage::disk('local')->delete($path);
        }

        $user->update(['photo_path' => null]);

        return ApiResponse::ok(['photo_url' => null], 'Foto profil berhasil dihapus.');
    }
}
