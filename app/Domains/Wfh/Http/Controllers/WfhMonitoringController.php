<?php

namespace App\Domains\Wfh\Http\Controllers;

use App\Domains\Wfh\Http\Controllers\Concerns\ResolvesMonitoringScope;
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
