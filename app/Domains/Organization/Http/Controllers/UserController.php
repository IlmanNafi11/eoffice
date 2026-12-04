<?php

namespace App\Domains\Organization\Http\Controllers;

use App\Domains\Organization\Http\Requests\StoreUserRequest;
use App\Domains\Organization\Http\Requests\UpdateUserRequest;
use App\Domains\Organization\Http\Resources\PickerUserResource;
use App\Domains\Organization\Http\Resources\UserResource;
use App\Domains\Organization\Repositories\UserRepositoryInterface;
use App\Domains\Organization\Services\TeamMembershipService;
use App\Exceptions\ApiException;
use App\Models\Team;
use App\Models\User;
use App\Support\Constants\Roles;
use App\Support\Http\ApiResponse;
use App\Support\Http\Concerns\ClampsPerPage;
use App\Support\Http\Concerns\SortsLists;
use App\Support\Import\UserImport;
use App\Support\Media\PrivateMediaPath;
use App\Support\ProfilePhoto\ProfilePhotoPath;
use App\Support\Signature\SignaturePath;
use App\Support\Users\DefaultPassword;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;
use Maatwebsite\Excel\Validators\ValidationException;
use PhpOffice\PhpSpreadsheet\Reader\Exception as PhpSpreadsheetException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\Response;

class UserController extends Controller
{
    use AuthorizesRequests;
    use ClampsPerPage;
    use SortsLists;

    public function __construct(
        private UserRepositoryInterface $userRepository,
        private TeamMembershipService $membership,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize('user.manage');

        $request->validate([
            'sort' => ['nullable'],
            'direction' => ['nullable'],
        ]);

        ['sort' => $sort, 'direction' => $direction] = self::resolveSort($request, ['name'], 'name', 'asc');

        $users = $this->userRepository->paginateWithRelations(
            perPage: self::perPage($request),
            relations: ['team.field', 'team.leader', 'roles.permissions', 'permissions'],
            sort: $sort,
            direction: $direction,
        );

        return ApiResponse::paginated($users, UserResource::class);
    }

    /**
     * Read-only user list for dropdown pickers (e.g. evaluator selection in
     * the change-package form). No permission gate: everyone authenticated may
     * call it, but non-admins are scoped to their own bidang — matching the
     * evaluator rule, which only accepts active users from the creator's
     * field. Admins (and user.manage holders) may pass ?field_id=; the param is
     * ignored for scoped users. Admins also see team-less candidates (the
     * organization pages need them, e.g. a bidang head).
     */
    public function indexForField(Request $request): JsonResponse
    {
        $user = $request->user();

        $search = $request->filled('q') ? trim((string) $request->input('q')) : null;
        $limit = is_numeric($request->input('limit')) ? (int) $request->input('limit') : 100;

        if ($user->hasRole(Roles::ADMIN) || $user->can('user.manage')) {
            $fieldId = $request->filled('field_id') ? $request->integer('field_id') : null;

            // Team-less candidates are an organization-management capability:
            // the org pages need them (bidang head / team leader), the user
            // picker does not (ship review #26 R4).
            $requireTeam = ! $user->can('organization.manage');

            return ApiResponse::ok(
                PickerUserResource::collection(
                    $this->userRepository->listActiveForField(
                        $fieldId,
                        requireTeam: $requireTeam,
                        search: $search,
                        limit: $limit,
                    ),
                ),
            );
        }

        $user->loadMissing('team.field');
        $fieldId = $user->team?->field_id;

        if ($fieldId === null) {
            return ApiResponse::ok(PickerUserResource::collection(collect()));
        }

        return ApiResponse::ok(
            PickerUserResource::collection(
                $this->userRepository->listActiveForField($fieldId, search: $search, limit: $limit),
            ),
        );
    }

    public function store(StoreUserRequest $request): JsonResponse
    {
        // Must match the route permission (user.create), not the broader
        // user.manage: a route-table edit must not silently widen the guard.
        $this->authorize('user.create');

        $data = $request->only(['name', 'nip', 'email', 'team_id', 'rank', 'position', 'phone']);
        $data['is_active'] = true;
        $data['must_change_password'] = true;

        // Inject default password from Setting if not provided
        if ($password = $request->input('password')) {
            $data['password'] = $password;
        } else {
            $data['password'] = DefaultPassword::forRoles($request->input('roles', []));
        }

        $user = $this->userRepository->create($data);

        $user->syncRoles($request->input('roles', []));

        if ($request->has('permissions')) {
            $user->syncPermissions($request->input('permissions', []));
        }

        return ApiResponse::created(
            new UserResource($user->load(['team.field', 'team.leader', 'roles.permissions', 'permissions'])),
            'User berhasil dibuat.',
        );
    }

    public function show(User $user): JsonResponse
    {
        $this->authorize('user.manage');

        $user->load(['team.field', 'team.leader', 'roles.permissions', 'permissions']);

        return ApiResponse::ok(new UserResource($user));
    }

    public function update(UpdateUserRequest $request, User $user): JsonResponse
    {
        $this->authorize('user.update');

        $data = $request->only(['name', 'nip', 'email', 'rank', 'position', 'phone']);

        // `boolean` accepts false/0/'0'/'false'; normalise once so the
        // offboarding guard below cannot be bypassed by a representation the
        // strict comparison would miss (ship review #27).
        if ($request->has('is_active')) {
            $data['is_active'] = $request->boolean('is_active');
        }

        // `team_id` present = the client sent a team decision; `false` = the
        // key was omitted, leave the membership alone.
        $teamId = $request->has('team_id') ? $request->input('team_id') : false;

        DB::transaction(function () use ($user, $data, $teamId): void {
            // Team moves go through the membership service so the leader ∈
            // member invariant holds on this path too: moving a leader out
            // demotes the team they led (ship review #26 R1).
            if ($teamId !== false) {
                if ($teamId !== null && (int) $teamId !== $user->team_id) {
                    $this->membership->assign((int) $teamId, [$user->id]);
                } elseif ($teamId === null && $user->team_id !== null) {
                    $this->membership->remove($user->team_id, $user->id);
                }
            }

            $this->userRepository->update($user->id, $data);

            // Offboarding control: deactivation revokes every issued token so
            // the account is cut off immediately, not at token expiry. A
            // deactivated leader is also demoted — an inactive account must
            // not keep leading an active team (ship review #26 R2).
            if (array_key_exists('is_active', $data) && $data['is_active'] === false) {
                $user->tokens()->delete();

                if ($user->team_id !== null) {
                    $team = Team::query()->whereKey($user->team_id)->first();

                    if ($team !== null && $team->leader_id === $user->id) {
                        $team->update(['leader_id' => null]);
                    }
                }
            }
        });

        $user->refresh();

        if ($request->has('roles')) {
            $user->syncRoles($request->input('roles', []));
        }

        if ($request->has('permissions')) {
            $user->syncPermissions($request->input('permissions', []));
        }

        return ApiResponse::ok(
            new UserResource($user->fresh(['team.field', 'team.leader', 'roles.permissions', 'permissions'])),
            'User berhasil diperbarui.',
        );
    }

    public function destroy(User $user): Response
    {
        $this->authorize('user.delete');

        DB::transaction(function () use ($user): void {
            $user->tokens()->delete();

            // Soft delete removes the user from the roster; a team they led
            // must not keep them as leader (ship review #26 R2).
            if ($user->team_id !== null) {
                $this->membership->remove($user->team_id, $user->id);
            }

            $user->delete();

            // Private media must not outlive the account. Clear the pointer
            // on the soft-deleted row after erasure so prune cannot keep an
            // undeletable file referenced forever (ship review #30 M1).
            // Tampered paths pointing into sibling directories are kept as
            // evidence: the file is logged but never erased, and the pointer
            // is left untouched for the operator to inspect.
            $this->erasePrivateMedia($user, 'photo_path', 'profile-photos');
            $this->erasePrivateMedia($user, 'signature_path', 'signatures');
        });

        return ApiResponse::deleted();
    }

    /**
     * Delete one private file referenced by a user row. Owned, not merely
     * scoped: deletion DESTROYS bytes, so a tampered row naming another
     * user's file inside the same directory must be quarantined like a
     * sibling-directory pointer (ship review #46: parity with the
     * self-service delete/replace paths). A dangling pointer — the name is
     * still the owner's, the bytes are gone — is a benign no-op, not a
     * tamper signal (ship review #46 O1).
     */
    private function erasePrivateMedia(User $user, string $attribute, string $directory): void
    {
        $path = $user->{$attribute};

        if (! is_string($path) || $path === '') {
            return;
        }

        // The extension set must mirror the directory's naming scheme, not a
        // photo-shaped union (ship review #47): SignaturePath::owned() is
        // png-only because the signature store only writes .png, so a
        // `signatures/{id}.jpg` pointer is tamper evidence, not a dangling
        // one. The sets come from the owned() twins' own constants so all
        // three cannot drift (ship review #48).
        $owned = $directory === 'signatures'
            ? SignaturePath::owned($user->id, $path)
            : ProfilePhotoPath::owned($user->id, $path);

        $shapes = $directory === 'signatures'
            ? SignaturePath::EXTENSIONS
            : ProfilePhotoPath::EXTENSIONS;

        if (! $owned) {
            if (! PrivateMediaPath::shapeOwned($path, $directory, $user->id, $shapes)
                || PrivateMediaPath::fileExists($path)) {
                Log::warning('user.delete.skipped_tampered_path', [
                    'user_id' => $user->id,
                    'field' => $attribute,
                    'path' => addcslashes($path, "\0..\37\\"),
                ]);
            } else {
                Log::info('user.delete.dangling_pointer', [
                    'user_id' => $user->id,
                    'field' => $attribute,
                    'path' => addcslashes($path, "\0..\37\\"),
                ]);
            }

            return;
        }

        $deleted = Storage::disk('local')->delete($path);
        if (! $deleted) {
            Log::warning('user.delete.unremovable_file', [
                'user_id' => $user->id,
                'field' => $attribute,
                'path' => addcslashes($path, "\0..\37\\"),
            ]);
        }

        // Clear the pointer even when unlink failed so prune can reclaim the
        // now-orphaned bytes (ship review #30 M1).
        User::withoutGlobalScopes()->whereKey($user->id)->update([$attribute => null]);
    }

    public function import(Request $request): JsonResponse
    {
        $this->authorize('user.import');

        $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx,xls,csv', 'max:10240'],
        ]);

        $import = new UserImport;

        try {
            Excel::import($import, $request->file('file'));
        } catch (ValidationException $e) {
            // Row-level validation (bad role names, malformed emails) is
            // client-fixable: 422 with the import guidance message.
            Log::error('User import failed', ['exception' => $e]);

            throw new ApiException('Import gagal. Silakan periksa format file.', 422);
        } catch (PhpSpreadsheetException $e) {
            // The file could not be parsed as a spreadsheet: client-fixable.
            Log::error('User import failed', ['exception' => $e]);

            throw new ApiException('Import gagal. Silakan periksa format file.', 422);
        }
        // Anything else (DB, IO, ...) escapes to the Handler → 500 generic.

        // Assign roles from imported role column (batched user + role lookup,
        // one pivot INSERT per role group instead of per user — ship review #3).
        if ($import->roleAssignments !== []) {
            $users = User::whereIn('email', array_keys($import->roleAssignments))
                ->get(['id', 'email'])
                ->keyBy('email');

            $rolesByName = Role::query()
                ->whereIn('name', array_unique(array_values($import->roleAssignments)))
                ->get(['id', 'name', 'guard_name'])
                ->keyBy('name');

            $morphType = (new User)->getMorphClass();
            $pivot = config('permission.column_names.model_morph_key');

            $rows = [];
            foreach ($import->roleAssignments as $email => $roleName) {
                $user = $users->get($email);
                $role = $rolesByName->get($roleName);
                if ($user && $role) {
                    $rows[] = [
                        'role_id' => $role->id,
                        'model_type' => $morphType,
                        $pivot => $user->getKey(),
                    ];
                }
            }

            if ($rows !== []) {
                DB::table('model_has_roles')->insertOrIgnore($rows);

                // Direct pivot writes bypass spatie's cache invalidation, so
                // drop the cached roles/permissions map explicitly.
                app(PermissionRegistrar::class)->forgetCachedPermissions();
            }
        }

        return ApiResponse::ok($import->results, 'Import selesai.');
    }
}
