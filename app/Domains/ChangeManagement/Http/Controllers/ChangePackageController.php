<?php

namespace App\Domains\ChangeManagement\Http\Controllers;

use App\Domains\ChangeManagement\Http\Requests\ChangePackageRules;
use App\Domains\ChangeManagement\Http\Requests\DecideChangePackageRequest;
use App\Domains\ChangeManagement\Http\Requests\StoreChangePackageRequest;
use App\Domains\ChangeManagement\Http\Requests\SubmitChangePackageRequest;
use App\Domains\ChangeManagement\Http\Requests\UpdateChangePackageRequest;
use App\Domains\ChangeManagement\Http\Requests\UploadChangePackageAttachmentsRequest;
use App\Domains\ChangeManagement\Http\Resources\AttachmentResource;
use App\Domains\ChangeManagement\Http\Resources\ChangePackageResource;
use App\Domains\ChangeManagement\Repositories\ChangeManagementRepositoryInterface;
use App\Domains\ChangeManagement\Services\ChangePackageAttachmentGuard;
use App\Domains\ChangeManagement\Services\ChangePackageDecision;
use App\Domains\ChangeManagement\Services\DocNumberGenerator;
use App\Support\Http\ApiResponse;
use App\Support\Http\Concerns\ClampsPerPage;
use App\Support\Http\Concerns\SortsLists;
use App\Support\Media\PrivateMediaPath;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Symfony\Component\HttpFoundation\Response;

class ChangePackageController extends Controller
{
    public function __construct(
        private ChangeManagementRepositoryInterface $repo,
        private ChangePackageDecision $decisions,
        private DocNumberGenerator $docNumberGenerator,
        private ChangePackageAttachmentGuard $attachmentGuard,
    ) {}

    use AuthorizesRequests;
    use ClampsPerPage;
    use SortsLists;

    public function index(Request $request): JsonResponse
    {
        $this->authorize('change.initiation.view');

        $validated = $request->validate([
            'status' => ['nullable', 'string', 'in:draft,pending,approved,rejected'],
            'field_id' => ['nullable', 'integer', 'exists:fields,id'],
            // Silent-fallback sort (SPEC sort-by): whitelist in the resolver.
            'sort' => ['nullable', 'string'],
            'direction' => ['nullable', 'string'],
        ]);

        $page = $this->repo->paginatePackages(
            perPage: self::perPage($request),
            // resolveSort() wins over the raw validated params: unknown
            // columns/directions must fall back silently, never reach SQL.
            filters: self::resolveSort($request, ['status'], 'created_at', 'desc')
                + $validated,
            actor: $request->user(),
        );

        return ApiResponse::paginated($page, ChangePackageResource::class);
    }

    public function store(StoreChangePackageRequest $request): JsonResponse
    {
        $this->authorize('change.initiation.create');

        $docNumber = $this->docNumberGenerator->generate();

        $package = $this->repo->createPackage(
            initiation: array_merge(ChangePackageRules::initiationPayload($request), [
                'initiator_id' => $request->user()->id,
                'doc_number' => $docNumber,
                'initiation_date' => now()->toDateString(),
            ]),
            implementation: ChangePackageRules::implementationPayload($request),
            typeIds: ChangePackageRules::typeIdsPayload($request),
        );

        return ApiResponse::created(
            new ChangePackageResource($package),
            'Draft paket perubahan berhasil dibuat.',
        );
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $this->authorize('change.initiation.view');

        $package = $this->repo->packageVisibleTo($id, $request->user());

        if ($package) {
            return ApiResponse::ok(new ChangePackageResource($package));
        }

        // Null conflates 404 and 403; resolve which with a key-only existence
        // check (no 8-relation hydration just to disambiguate).
        if ($this->repo->packageExists($id)) {
            return ApiResponse::fail('Anda tidak memiliki akses ke paket ini.', 403);
        }

        return ApiResponse::fail('Paket perubahan tidak ditemukan.', 404);
    }

    public function update(UpdateChangePackageRequest $request, int $id): JsonResponse
    {
        $this->authorize('change.initiation.update');

        $package = $this->repo->findPackage($id);

        if (! $package) {
            return ApiResponse::fail('Paket perubahan tidak ditemukan.', 404);
        }

        if ($package->initiator_id !== $request->user()->id) {
            return ApiResponse::fail('Hanya inisiator yang dapat mengubah paket.', 403);
        }

        if ($package->status !== 'draft') {
            return ApiResponse::fail('Hanya paket draft yang dapat diubah.');
        }

        $updated = $this->repo->updatePackage(
            id: $id,
            initiation: ChangePackageRules::initiationPayload($request),
            implementation: ChangePackageRules::implementationPayload($request),
            typeIds: ChangePackageRules::typeIdsPayload($request),
        );

        return ApiResponse::ok(
            new ChangePackageResource($updated),
            'Paket perubahan berhasil diubah.',
        );
    }

    public function destroy(Request $request, int $id): Response
    {
        // Must match the route's permission (change.initiation.delete): checking
        // update here denied holders of delete and admitted holders of update.
        $this->authorize('change.initiation.delete');

        $package = $this->repo->findPackage($id);

        if (! $package) {
            return ApiResponse::fail('Paket perubahan tidak ditemukan.', 404);
        }

        if ($package->initiator_id !== $request->user()->id) {
            return ApiResponse::fail('Hanya inisiator yang dapat menghapus paket.', 403);
        }

        if ($package->status !== 'draft') {
            return ApiResponse::fail('Hanya paket draft yang dapat dihapus.');
        }

        $this->repo->deletePackage($id);

        return ApiResponse::deleted();
    }

    public function submit(SubmitChangePackageRequest $request, int $id): JsonResponse
    {
        $this->authorize('change.initiation.submit');

        $package = $this->repo->findPackage($id);

        if (! $package) {
            return ApiResponse::fail('Paket perubahan tidak ditemukan.', 404);
        }

        if ($package->initiator_id !== $request->user()->id) {
            return ApiResponse::fail('Hanya inisiator yang dapat mensubmit paket.', 403);
        }

        if ($package->status !== 'draft') {
            return ApiResponse::fail('Hanya paket draft yang dapat disubmit.');
        }

        // Persist the submit payload (staf fills all business fields) before transition.
        $this->repo->updatePackage(
            id: $id,
            initiation: ChangePackageRules::initiationPayload($request),
            implementation: ChangePackageRules::implementationPayload($request),
            typeIds: ChangePackageRules::typeIdsPayload($request),
        );

        $this->repo->transitionPackage($id, 'pending', [
            'initiator_signed_at' => now(),
        ], []);

        return ApiResponse::ok(
            new ChangePackageResource($this->repo->findPackage($id)),
            'Paket berhasil disubmit untuk persetujuan.',
        );
    }

    public function approve(DecideChangePackageRequest $request, int $id): JsonResponse
    {
        $this->authorize('change.initiation.approve');

        $package = $this->repo->findPackage($id);

        if (! $package) {
            return ApiResponse::fail('Paket perubahan tidak ditemukan.', 404);
        }

        return ApiResponse::ok(
            new ChangePackageResource(
                $this->decisions->decide($package, $request->user(), approve: true),
            ),
            'Paket perubahan berhasil disetujui.',
        );
    }

    public function reject(DecideChangePackageRequest $request, int $id): JsonResponse
    {
        $this->authorize('change.initiation.reject');

        $package = $this->repo->findPackage($id);

        if (! $package) {
            return ApiResponse::fail('Paket perubahan tidak ditemukan.', 404);
        }

        return ApiResponse::ok(
            new ChangePackageResource(
                $this->decisions->decide($package, $request->user(), approve: false),
            ),
            'Paket perubahan ditolak.',
        );
    }

    public function uploadAttachments(UploadChangePackageAttachmentsRequest $request, int $id): JsonResponse
    {
        $this->authorize('change.implementation.update');

        $package = $this->repo->findPackage($id);

        if (! $package) {
            return ApiResponse::fail('Paket perubahan tidak ditemukan.', 404);
        }

        $this->attachmentGuard->assertMayMutate($package, $request->user(), 'mengunggah');

        // The FormRequest caps ONE request at 10 files; the spec cap is on the
        // implementation's total, so successive batches must not bypass it.
        $incoming = $request->file('files', []);
        $this->attachmentGuard->assertUploadFitsCap($package, count($incoming));

        $paths = [];
        foreach ($incoming as $file) {
            // Private disk: evidence must not be reachable as /storage/... (S2).
            $paths[] = $file->store('change-attachments', 'local');
        }

        $this->repo->addAttachments($package->implementation->id, $paths);

        $attachments = $package->implementation->fresh('attachments')->attachments;

        return ApiResponse::ok(
            AttachmentResource::collection($attachments),
            'Lampiran berhasil diunggah.',
        );
    }

    /**
     * Stream a change-package attachment through an authorized endpoint.
     * Evidence is internal (ship review S2): re-check package visibility here.
     */
    public function downloadAttachment(Request $request, int $id, int $attachmentId): Response|JsonResponse
    {
        // Matches the route permission; packageVisibleTo() then narrows to the
        // actor's own field/ownership.
        $this->authorize('change.initiation.view');

        $package = $this->repo->packageVisibleTo($id, $request->user());

        if (! $package) {
            return ApiResponse::fail('Paket perubahan tidak ditemukan.', 404);
        }

        $attachment = $package->implementation?->attachments()
            ->where('id', $attachmentId)
            ->first();

        if (! $attachment) {
            return ApiResponse::fail('Lampiran tidak ditemukan.', 404);
        }

        $full = PrivateMediaPath::resolveAny($attachment->path);

        if (! is_file($full)) {
            return ApiResponse::fail('Berkas lampiran tidak ditemukan.', 404);
        }

        /*
         * BinaryFileResponse defaults to public and appends its own
         * Cache-Control, which produced the contradictory "no-store, public".
         * Evidence is caller-specific: mark it private explicitly.
         */
        return response()
            ->file($full, ['Cache-Control' => 'no-store'])
            ->setPrivate();
    }

    /**
     * Draft-only attachment removal. Guard order matches uploadAttachments:
     * authorize → 404 package → 403 initiator → 422 draft → 404 attachment.
     */
    public function deleteAttachment(Request $request, int $id, int $attachmentId): Response
    {
        $this->authorize('change.implementation.update');

        $package = $this->repo->findPackage($id);

        if (! $package) {
            return ApiResponse::fail('Paket perubahan tidak ditemukan.', 404);
        }

        $this->attachmentGuard->deleteDraftAttachment($package, $request->user(), $attachmentId);

        return ApiResponse::deleted();
    }
}
