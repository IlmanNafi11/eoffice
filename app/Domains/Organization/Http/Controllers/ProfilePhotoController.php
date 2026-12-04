<?php

namespace App\Domains\Organization\Http\Controllers;

use App\Models\User;
use App\Support\Http\ApiResponse;
use App\Support\Media\PrivateMediaPath;
use App\Support\ProfilePhoto\ProfilePhotoPath;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Symfony\Component\HttpFoundation\Response;

/**
 * Streams profile photos from the private disk. Access is deliberately
 * narrower than signatures: only the owner or a user.manage holder may read
 * a photo, because no approval flow depends on it.
 */
class ProfilePhotoController extends Controller
{
    public function show(Request $request, User $user): Response|JsonResponse
    {
        $actor = $request->user();

        if ($actor->id !== $user->id && ! $actor->can('user.manage')) {
            return ApiResponse::fail('Anda tidak memiliki akses ke foto profil ini.', 403);
        }

        // Owned, not merely scoped: a tampered row naming another user's
        // photo inside the same flat directory passes scoped() and would
        // stream that user's image to the row owner (ship review #45/#46;
        // delete/replace quarantine exactly this pointer, so the read path
        // gates on the same predicate set).
        if (! ProfilePhotoPath::owned($user->id, $user->photo_path)) {
            return ApiResponse::fail('Foto profil tidak ditemukan.', 404);
        }

        // resolveInDirectory re-realpaths independently of owned(): a delete
        // or prune committing between the two calls leaves '' here, which
        // BinaryFileResponse would turn into a 500. Fail closed to the same
        // 404 the pointer gate answers (ship review #48).
        $path = ProfilePhotoPath::resolveInDirectory($user->photo_path, 'profile-photos');

        if ($path === '') {
            return ApiResponse::fail('Foto profil tidak ditemukan.', 404);
        }

        // Declare the MIME from the bytes, not the (tamperable) extension.
        // An extension mismatch must fail closed rather than mislabel bytes.
        $mime = PrivateMediaPath::imageMimeFor($path);

        return response()
            ->file($path, [
                'Content-Type' => $mime,
                'Cache-Control' => 'no-store',
            ])
            ->setPrivate();
    }
}
