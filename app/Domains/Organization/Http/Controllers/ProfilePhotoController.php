<?php

namespace App\Domains\Organization\Http\Controllers;

use App\Models\User;
use App\Support\Http\ApiResponse;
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

        $path = ProfilePhotoPath::resolveInDirectory($user->photo_path, 'profile-photos');

        // Declare the MIME from the bytes, not the (tamperable) extension.
        // An extension mismatch must fail closed rather than mislabel bytes.
        $info = @getimagesize($path);
        $mime = is_array($info) && isset($info['mime'])
            ? match ($info['mime']) {
                'image/jpeg', 'image/png', 'image/webp' => $info['mime'],
                default => 'application/octet-stream',
            }
        : 'application/octet-stream';

        return response()
            ->file($path, [
                'Content-Type' => $mime,
                'Cache-Control' => 'no-store',
            ])
            ->setPrivate();
    }
}
