<?php

namespace App\Domains\Organization\Http\Controllers;

use App\Models\User;
use App\Support\Constants\Roles;
use App\Support\Http\ApiResponse;
use App\Support\Media\PrivateMediaPath;
use App\Support\Signature\SignaturePath;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves e-signature images from the private disk. Signatures embed real
 * names/NIPs into documents, so they are never web-served statically: a
 * viewer must be authenticated, and a signature is only shown to its owner
 * (self or user.manage) or — inside an approval flow — to a kepala_* of the
 * same bidang.
 */
class SignatureController extends Controller
{
    public function show(Request $request, User $user): Response|JsonResponse
    {
        $actor = $request->user();

        $isSelf = $actor->id === $user->id;
        $isManager = $actor->can('user.manage');

        if (! $isSelf && ! $isManager) {
            $actor->loadMissing('team.field');
            $user->loadMissing('team.field');

            $actorField = $actor->team?->field?->id;
            $userField = $user->team?->field?->id;

            /*
             * Gate on a permission, not on a role name (ship review SEC-02):
             * role literals silently grant read access to any holder of
             * kepala_tim/kepala_bidang regardless of whether that user has any
             * approval duty. wfh.monitoring.view is the existing "may inspect
             * other people's report material" permission, held by exactly the
             * roles that need it; the role+field check stays as a second,
             * narrowing condition.
             */
            $sameFieldKepala = $actor->can('wfh.monitoring.view')
                && $actor->hasRole([Roles::KEPALA_TIM, Roles::KEPALA_BIDANG])
                && $actorField !== null
                && $actorField === $userField;

            if (! $sameFieldKepala) {
                return ApiResponse::fail('Anda tidak memiliki akses ke tanda tangan ini.', 403);
            }
        }

        // Owned, not merely scoped: a tampered row naming another user's
        // file inside the same directory (signatures/{other}-*.png) passes
        // scoped() and would stream that user's identity document to the
        // row owner (ship review #45/#46: the delete and replace paths
        // quarantine exactly this pointer, so the read path must gate on
        // the same predicate set). owned() accepts both the unique
        // `{id}-{token}.png` and legacy `{id}.png` shapes.
        if (! SignaturePath::owned($user->id, $user->signature_path)) {
            return ApiResponse::fail('Tanda tangan tidak ditemukan.', 404);
        }

        // Same reasoning as the attachment stream: BinaryFileResponse would
        // otherwise append "public" alongside our "no-store". The MIME is
        // declared from the bytes, not the (tamperable) extension — same
        // rule as the photo twin (ship review #46).
        //
        // resolve() re-realpaths independently of owned(): a delete or prune
        // committing between the two calls leaves '' here, which
        // BinaryFileResponse would turn into a 500. Fail closed to the same
        // 404 the pointer gate answers (ship review #48).
        $absolute = SignaturePath::resolve($user->signature_path);

        if ($absolute === '') {
            return ApiResponse::fail('Tanda tangan tidak ditemukan.', 404);
        }

        return response()
            ->file($absolute, [
                'Content-Type' => PrivateMediaPath::imageMimeFor($absolute),
                'Cache-Control' => 'no-store',
            ])
            ->setPrivate();
    }
}
