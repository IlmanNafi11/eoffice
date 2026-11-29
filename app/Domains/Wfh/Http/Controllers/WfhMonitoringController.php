<?php

namespace App\Domains\Wfh\Http\Controllers;

use App\Domains\Wfh\Repositories\WfhRepositoryInterface;
use App\Models\Team;
use App\Support\Constants\Roles;
use App\Support\Http\ApiResponse;
use App\Support\Organization\FieldLeadership;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

class WfhMonitoringController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private WfhRepositoryInterface $wfhRepository,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize('wfh.monitoring.view');

        // Untrusted input: raw strings used to hit date/team columns produced
        // 500s (22007/22P02) instead of a 422.
        $validated = $request->validate([
            'date' => ['nullable', 'date'],
            'team_id' => ['nullable', 'integer'],
        ]);

        $user = $request->user();
        $date = $validated['date'] ?? now()->toDateString();
        $teamId = isset($validated['team_id']) ? (int) $validated['team_id'] : null;
        $fieldId = null;

        // Admin sees all (no filters)
        if ($user->hasRole(Roles::ADMIN)) {
            $teamId = null;
            $fieldId = null;
        } else {
            // Shared resolver (ship #23): the field they head, else their
            // own team's field — one answer across dashboard, monitoring and
            // the team-report scope.
            $actorFieldId = FieldLeadership::ledFieldId($user);

            if ($teamId !== null) {
                // Validate team belongs to actor's field (prevent cross-field leak)
                $team = Team::find($teamId);
                if (! $team || ! $actorFieldId || $team->field_id !== $actorFieldId) {
                    return ApiResponse::fail('Tim tidak berada dalam bidang Anda.', 403);
                }
            } elseif (FieldLeadership::isHeadOf($user, $actorFieldId)) {
                // Field head without explicit team_id → entire field
                $fieldId = $actorFieldId;
            } else {
                // Non-head without explicit team_id → own team / led team.
                // `orderBy('id')` matches DashboardScope::for — a multi-team
                // leader must resolve to the SAME team on both screens.
                $teamId = $user->ledTeams()->orderBy('id')->value('id') ?? $user->team_id;
            }
        }

        $notCheckedIn = $this->wfhRepository->getUsersWithoutAttendance($date, $teamId, $fieldId);
        $noReport = $this->wfhRepository->getUsersWithoutReport($date, $teamId, $fieldId);
        $overview = $this->wfhRepository->getMonitoringOverview($date, $teamId, $fieldId);

        return ApiResponse::ok([
            'date' => $date,
            'team_id' => $teamId,
            'field_id' => $fieldId,
            'not_checked_in' => $notCheckedIn,
            'no_report' => $noReport,
            'teams' => $overview['teams'],
            'stats' => $overview['stats'],
            'trend' => $overview['trend'],
            'trend_delta' => $overview['trend_delta'],
            // Single source of truth: the attention list IS no_report.
            'attention_total' => count($noReport),
        ]);
    }
}
