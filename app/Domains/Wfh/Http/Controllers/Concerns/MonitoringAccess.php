<?php

namespace App\Domains\Wfh\Http\Controllers\Concerns;

use App\Models\Team;
use Illuminate\Http\JsonResponse;

/**
 * The answer of `ResolvesMonitoringScope::monitoringTeamAccess()`.
 *
 * Named slots instead of a positional tuple (`array{0: Team, 1: null}`):
 * which slot is null encodes allow/deny, and reading `$access->denied`
 * at the call site says that directly. Exactly one of the two is set.
 */
final class MonitoringAccess
{
    public function __construct(
        /** The resolved team row on allow — callers reuse it instead of re-querying. */
        public readonly ?Team $team,
        /** The 403 response on deny, null on allow. */
        public readonly ?JsonResponse $denied,
    ) {}
}
