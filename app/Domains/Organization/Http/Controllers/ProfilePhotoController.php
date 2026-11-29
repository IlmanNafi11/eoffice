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

        if (! ProfilePhotoPath::exists($user->photo_path)) {
            return ApiResponse::fail('Foto profil tidak ditemukan.', 404);
        }

        $path = ProfilePhotoPath::resolve($user->photo_path);

        $mime = match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => 'application/octet-stream',
        };

        return response()
            ->file($path, [
                'Content-Type' => $mime,
                'Cache-Control' => 'no-store',
            ])
            ->setPrivate();
    }
}
