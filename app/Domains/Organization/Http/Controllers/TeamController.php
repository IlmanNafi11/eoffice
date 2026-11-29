<?php

namespace App\Domains\Organization\Http\Controllers;

use App\Domains\Organization\Http\Requests\StoreTeamMembersRequest;
use App\Domains\Organization\Http\Requests\StoreTeamRequest;
use App\Domains\Organization\Http\Requests\UpdateTeamRequest;
use App\Domains\Organization\Http\Resources\TeamDetailResource;
use App\Domains\Organization\Http\Resources\TeamMemberResource;
use App\Domains\Organization\Http\Resources\TeamResource;
use App\Domains\Organization\Repositories\TeamRepositoryInterface;
use App\Domains\Organization\Services\TeamMembershipService;
use App\Exceptions\ApiException;
use App\Models\Field;
use App\Models\Team;
use App\Models\User;
use App\Support\Constants\Roles;
use App\Support\Http\ApiResponse;
use App\Support\Http\Concerns\SortsLists;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class TeamController extends Controller
{
    use AuthorizesRequests;
    use SortsLists;

    /** Columns the team/member lists may be ordered by (SPEC sort-by). */
    private const SORTABLE_COLUMNS = ['name'];

    public function __construct(
        private TeamRepositoryInterface $teamRepository,
        private TeamMembershipService $membership,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        // Admin and RBAC managers see every field's teams; the `field_id`
        // param is honored only for them.
        if ($user->hasRole(Roles::ADMIN) || $user->can('user.manage')) {
            $fieldId = $request->filled('field_id') ? $request->integer('field_id') : null;

            return ApiResponse::ok(
                TeamResource::collection($this->teamRepository->listForField($fieldId)),
            );
        }

        // Everyone else (staf, kepala_tim, kepala_bidang) is scoped to their
        // own bidang; any `field_id` param is ignored.
        $user->loadMissing('team.field');
        $fieldId = $user->team?->field_id;

        if ($fieldId === null) {
            return ApiResponse::ok(TeamResource::collection(new Collection));
        }

        return ApiResponse::ok(
            TeamResource::collection($this->teamRepository->listForField($fieldId)),
        );
    }

    // ----- Admin CRUD (permission:organization.manage) -----

    public function adminIndex(Request $request): JsonResponse
    {
        $this->authorize('organization.manage');

        ['sort' => $sort, 'direction' => $direction] = self::safeOrder(
            self::resolveSort($request, self::SORTABLE_COLUMNS, 'name', 'asc'),
            self::SORTABLE_COLUMNS,
            'name',
            'asc',
        );

        $teams = Team::query()
            ->with('leader')
            ->withCount('members')
            ->orderBy($sort, $direction)
            ->orderBy('id')
            ->get();

        return ApiResponse::ok(TeamResource::collection($teams));
    }

    public function adminStore(StoreTeamRequest $request): JsonResponse
    {
        $this->authorize('organization.manage');

        $team = DB::transaction(function () use ($request): Team {
            // field_id always binds server-side to the singleton field; the
            // request cannot choose it. A missing fields row is a deployment
            // problem, not a validation one: 404 like FieldController, not a
            // FK 500.
            $fieldId = Field::query()->value('id');

            if ($fieldId === null) {
                throw new ApiException('Bidang tidak ditemukan.', 404);
            }

            $team = Team::create([
                'field_id' => $fieldId,
                'name' => $request->input('name'),
            ]);

            if (($leaderId = $request->integer('leader_id')) > 0) {
                $this->membership->assign($team->id, [$leaderId]);
                $team->update(['leader_id' => $leaderId]);
            }

            return $team;
        });

        return ApiResponse::created(
            new TeamResource($this->loadDetail($team)),
            'Tim berhasil dibuat.',
        );
    }

    /**
     * Detail view: leader, member count and the member list in one round
     * trip so the detail page needs a single fetch.
     */
    public function adminShow(Team $team, Request $request): JsonResponse
    {
        $this->authorize('organization.manage');

        ['sort' => $sort, 'direction' => $direction] = self::safeOrder(
            self::resolveSort($request, self::SORTABLE_COLUMNS, 'name', 'asc'),
            self::SORTABLE_COLUMNS,
            'name',
            'asc',
        );

        $team->load([
            'leader',
            'members' => fn ($query) => $query
                ->select(['id', 'name', 'nip', 'position', 'team_id'])
                ->orderBy($sort, $direction)
                ->orderBy('id'),
        ]);
        $team->loadCount('members');

        return ApiResponse::ok(new TeamDetailResource($team));
    }

    public function adminUpdate(UpdateTeamRequest $request, Team $team): JsonResponse
    {
        $this->authorize('organization.manage');

        $team = DB::transaction(function () use ($request, $team): Team {
            // Only write when the name actually changes: a no-op save still
            // bumps `updated_at` and makes the audit trail noisy.
            if ($team->name !== $request->input('name')) {
                $team->update(['name' => $request->input('name')]);
            }

            $leaderId = $request->input('leader_id');

            if ($request->has('leader_id')
                && $leaderId === null
                && $team->leader_id !== null) {
                // An explicit `leader_id: null` releases the leader without
                // touching their membership (ship review #27 R7).
                $team->update(['leader_id' => null]);
            } elseif ($leaderId !== null && (int) $leaderId !== $team->leader_id) {
                // Moving the new leader in also demotes the old team they
                // led; that restores the leader∈member invariant.
                $this->membership->assign($team->id, [(int) $leaderId]);
                $team->update(['leader_id' => (int) $leaderId]);
            }

            return $team;
        });

        return ApiResponse::ok(
            new TeamResource($this->loadDetail($team)),
            'Tim berhasil diperbarui.',
        );
    }

    public function adminDestroy(Team $team): Response
    {
        $this->authorize('organization.manage');

        // Soft delete: wfh_team_reports.team_id is cascadeOnDelete(), which
        // never fires for a soft delete — but a hard delete would destroy the
        // team's archived reports. detachAll() releases members explicitly.
        // One transaction: a failure between detach and delete must not leave
        // members released while the team is still alive (ship review #26).
        DB::transaction(function () use ($team): void {
            $this->membership->detachAll($team->id);
            $team->delete();
        });

        return ApiResponse::deleted();
    }

    // ----- Membership (permission:organization.manage) -----

    public function membersIndex(Request $request, Team $team): JsonResponse
    {
        $this->authorize('organization.manage');

        ['sort' => $sort, 'direction' => $direction] = self::safeOrder(
            self::resolveSort($request, self::SORTABLE_COLUMNS, 'name', 'asc'),
            self::SORTABLE_COLUMNS,
            'name',
            'asc',
        );

        return ApiResponse::ok($this->memberRows($team, $sort, $direction));
    }

    /** Bulk add/move: overwrites each user's team_id from any prior team. */
    public function membersStore(StoreTeamMembersRequest $request, Team $team): JsonResponse
    {
        $this->authorize('organization.manage');

        $this->membership->assign($team->id, $request->input('user_ids'));

        return ApiResponse::ok($this->memberRows($team), 'Anggota tim berhasil diperbarui.');
    }

    public function membersDestroy(Team $team, User $user): Response
    {
        $this->authorize('organization.manage');

        $this->membership->remove($team->id, $user->id);

        return ApiResponse::deleted();
    }

    /** Member rows with the leadership flag resolved up front, not from the route. */
    private function memberRows(Team $team, string $sort = 'name', string $direction = 'asc'): AnonymousResourceCollection
    {
        $leaderId = $team->leader_id;

        // Same defense in depth as the repositories: memberRows has one caller
        // that passes safe defaults, but the pair is re-checked here so a future
        // caller cannot order by an arbitrary column.
        ['sort' => $sort, 'direction' => $direction] = self::safeOrder(
            ['sort' => $sort, 'direction' => $direction],
            self::SORTABLE_COLUMNS,
            'name',
            'asc',
        );

        return TeamMemberResource::collection(
            User::query()
                ->select(['id', 'name', 'nip', 'position', 'team_id'])
                ->where('team_id', $team->id)
                ->orderBy($sort, $direction)
                ->orderBy('id')
                ->get()
                ->map(fn (User $user) => new TeamMemberResource($user, $leaderId)),
        );
    }

    private function loadDetail(Team $team): Team
    {
        return $team->newQuery()->with('leader')->withCount('members')->findOrFail($team->id);
    }
}
