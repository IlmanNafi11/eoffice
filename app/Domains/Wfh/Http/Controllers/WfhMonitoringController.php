<?php

namespace App\Domains\Wfh\Http\Controllers;

use App\Domains\Wfh\Http\Controllers\Concerns\ResolvesMonitoringScope;
use App\Domains\Wfh\Http\Resources\MonitoringTeamDetailResource;
use App\Domains\Wfh\Repositories\WfhRepositoryInterface;
use App\Support\Http\ApiResponse;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

class WfhMonitoringController extends Controller
{
    use AuthorizesRequests;
    use ResolvesMonitoringScope;

    public function __construct(
        private WfhRepositoryInterface $wfhRepository,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize('wfh.monitoring.view');

        // Same scope resolution as the reminder endpoint: one answer for the
        // board and for who may be reminded.
        $resolved = $this->resolveMonitoringScope($request);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }
        [$date, $teamId, $fieldId] = $resolved;

        $noReport = $this->wfhRepository->getUsersWithoutReport($date, $teamId, $fieldId);
        $overview = $this->wfhRepository->getMonitoringOverview($date, $teamId, $fieldId);

        return ApiResponse::ok([
            'date' => $date,
            'team_id' => $teamId,
            'field_id' => $fieldId,
            // No `not_checked_in` array: the board renders only the count in
            // `stats.not_checked_in` (ship review #39 code Medium). Shipping
            // the roster cost an extra unbounded user query plus a
            // PII-adjacent name+team list per load that the single client
            // ignored — the same residual-PII class `a7f83e4` removed.
            'no_report' => $noReport,
            'teams' => $overview['teams'],
            'stats' => $overview['stats'],
            'trend' => $overview['trend'],
            'trend_delta' => $overview['trend_delta'],
            // Single source of truth: the attention list IS no_report.
            'attention_total' => count($noReport),
        ]);
    }

    public function showTeam(Request $request, int $team): JsonResponse
    {
        $this->authorize('wfh.monitoring.view');

        // One visibility rule for board filter and detail endpoint: the
        // extracted trait helper answers 403 for unknown and out-of-scope
        // ids alike (no team-existence oracle, ship review #36) and hands
        // back the resolved team, which the repository reuses instead of
        // re-querying the same id (ship review #52 B4).
        [$resolvedTeam, $denied] = $this->monitoringTeamAccess($request, $team);
        if ($denied !== null) {
            return $denied;
        }

        $date = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']])['date']
            ?? now()->toDateString();

        return ApiResponse::ok(
            new MonitoringTeamDetailResource(
                $this->wfhRepository->getTeamMonitoringDetail($resolvedTeam, $date),
            ),
        );
    }
}
