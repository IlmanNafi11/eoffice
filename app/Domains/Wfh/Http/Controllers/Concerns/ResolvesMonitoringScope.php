<?php

namespace App\Domains\Wfh\Http\Controllers\Concerns;

use App\Models\Team;
use App\Support\Constants\Roles;
use App\Support\Http\ApiResponse;
use App\Support\Organization\FieldLeadership;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Shared scope resolution for the monitoring endpoints (ship #23): admin
 * sees every active user; everyone else is locked to the field they head,
 * else their own team's field. One answer for the board and the reminder
 * endpoint so the two can never disagree about what an actor may see.
 */
trait ResolvesMonitoringScope
{
    /**
     * Resolve the monitoring scope for the actor behind $request.
     *
     * @param  bool  $withTeamFilter  Whether an explicit team_id narrows the
     *                                scope (the board). The reminder endpoint passes false: its audience is
     *                                guarded per user id, so a team filter would only shrink it silently.
     * @return array{0: string, 1: int|null, 2: int|null}|JsonResponse
     *                                                                 [date, teamId, fieldId], or the 403 response for an
     *                                                                 explicit team_id the actor may not open (cross-field,
     *                                                                 or a non-KB/KT actor passing any id at all).
     */
    private function resolveMonitoringScope(Request $request, bool $withTeamFilter = true): array|JsonResponse
    {
        // Untrusted input: raw strings used to hit date/team columns produced
        // 500s (22007/22P02) instead of a 422. `date_format:Y-m-d` (not the
        // loose `date` rule) keeps non-Y-m-d strings out of the date columns:
        // the remind endpoint inserts the raw string via `insert()`, which
        // bypasses the column cast (ship closeout B1).

        // No `exists:teams,id` (ship review #36): a 422 for an unknown team
        // vs the 403 below for a known-but-out-of-scope one is a team-existence
        // oracle for every `wfh.monitoring.view` holder, and the remind
        // endpoint discards team_id anyway. The scope check already rejects
        // unknown teams uniformly (Team::find → null → 403). `min:1` keeps
        // 0/negatives from falling into the falsy own-team branch; the upper
        // bound keeps a huge id from reaching Postgres as an out-of-range
        // int4 comparison (22003, 500 instead of 422) while leaving room for
        // real ids.
        $validated = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'team_id' => ['nullable', 'integer', 'min:1', 'max:2147483647'],
        ]);

        $user = $request->user();
        $date = $validated['date'] ?? now()->toDateString();
        $teamId = $withTeamFilter && isset($validated['team_id']) ? (int) $validated['team_id'] : null;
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

            // Fail closed (ship review #33 B1): two nulls are the admin
            // org-wide scope. `users.team_id` is nullable for every role, so
            // a teamless permission holder with no field headship must be
            // denied explicitly instead of silently inheriting admin scope —
            // the same deny-by-default rule DashboardScope documents.
            if ($actorFieldId === null && ! $user->ledTeams()->exists()) {
                return ApiResponse::fail('Akun Anda tidak terhubung ke tim atau bidang.', 403);
            }

            if ($teamId !== null) {
                // Explicit team filter. A kepala_tim may only open their own
                // first led team (the same team DashboardScope/remind use);
                // a kepala_bidang may open any team inside their field. The
                // role check (ship review #37, confirmed #38) is fail
                // closed: any other actor holding wfh.monitoring.view gets
                // 403 for EVERY explicit id, own team included — the
                // own-team board is the no-filter branch below.
                $access = $this->monitoringTeamAccess($request, $teamId);
                if ($access->denied !== null) {
                    return $access->denied;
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

        return [$date, $teamId, $fieldId];
    }

    /**
     * May the actor behind $request open $teamId explicitly?
     *
     * One rule for the board's `team_id` filter and the per-team detail
     * endpoint: admin → any id; kepala_bidang → a team inside the field
     * they head (STRICT `fields.head_id`, the same authorization answer
     * TeamReportScope gives — ship review #53: the old `ledFieldId` match
     * let a headless kepala_bidang read every team of their OWN team's
     * field); kepala_tim → their first led team only (`orderBy('id')`, the
     * same resolution DashboardScope/remind use); every other
     * `wfh.monitoring.view` holder → 403 for every explicit id, own team
     * included (the own-team board is the no-filter branch). The board
     * ignores an explicit filter for admin entirely (full-field board),
     * while the detail endpoint answers 403 for an unknown id even to
     * admin — the resource contract requires a real team row.
     *
     * Returns the resolved team on allow (the caller reuses it instead of
     * re-querying the same id), null-allow via return value is signalled by
     * the array shape; an unknown team id answers the same 403 as an
     * out-of-scope one — deliberately no `exists` rule and no route-model
     * binding, so the endpoint is not a team-existence oracle (ship review
     * #36). Validation stays with the caller.
     *
     */
    private function monitoringTeamAccess(Request $request, int $teamId): MonitoringAccess
    {
        $user = $request->user();

        // Existence comes BEFORE the role branches, admin included: an
        // unknown id used to answer 200 with a null team to an admin, which
        // broke the OpenAPI contract (`MonitoringTeamDetail.team.id/name`
        // are required and non-nullable) and rendered an empty header. The
        // answer stays the same uniform 403 for every actor, so the endpoint
        // is still not a team-existence oracle (ship review #36, #49 B2).
        $team = Team::find($teamId);
        if ($team === null) {
            return new MonitoringAccess(null, ApiResponse::fail('Tim tidak berada dalam cakupan monitoring Anda.', 403));
        }

        if ($user->hasRole(Roles::ADMIN)) {
            return new MonitoringAccess($team, null);
        }

        // Authorization semantics, not scope resolution: kepala_bidang must
        // HEAD the target team's field (strict `head_id`, no "my own team's
        // field" fallback); kepala_tim must lead the team itself. The
        // comparison is null-safe by construction: `value('id')` is null
        // for a leaderless actor and `null !== $teamId` fails closed. A
        // route segment "0" never reaches this branch (`Team::find(0)` is
        // already null → 403 above); the removed `(int)` cast was
        // defense-in-depth, not a live bypass (ship review #53 INFO).
        $allowed = match (true) {
            $user->hasRole(Roles::KEPALA_BIDANG) => FieldLeadership::isHeadOf($user, $team->field_id),
            $user->hasRole(Roles::KEPALA_TIM) => $user->ledTeams()->orderBy('id')->value('id') === $teamId,
            default => false,
        };

        return $allowed
            ? new MonitoringAccess($team, null)
            : new MonitoringAccess(null, ApiResponse::fail('Tim tidak berada dalam cakupan monitoring Anda.', 403));
    }
}
