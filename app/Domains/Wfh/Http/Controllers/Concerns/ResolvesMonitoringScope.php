<?php

namespace App\Domains\Wfh\Http\Controllers\Concerns;

use App\Models\Team;
use App\Models\User;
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
                $team = Team::find($teamId);
                $allowed = $team !== null
                    && $actorFieldId !== null
                    && $team->field_id === $actorFieldId
                    && match (true) {
                        $user->hasRole(Roles::KEPALA_BIDANG) => true,
                        $user->hasRole(Roles::KEPALA_TIM) => (int) $user->ledTeams()->orderBy('id')->value('id') === $teamId,
                        default => false,
                    };

                if (! $allowed) {
                    return ApiResponse::fail('Tim tidak berada dalam cakupan monitoring Anda.', 403);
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
     * Whether $user falls inside an already-resolved monitoring scope.
     * Mirrors EloquentWfhRepository::applyMonitoringScope (team match, else
     * field match, admin sees all) as a single primitive so the rejection
     * reason and the eligibility query cannot drift apart (ship review #34).
     */
    protected static function userInMonitoringScope(User $user, ?int $teamId, ?int $fieldId): bool
    {
        if ($teamId !== null) {
            return $user->team_id === $teamId;
        }

        if ($fieldId !== null) {
            return $user->team?->field_id === $fieldId;
        }

        return true;
    }
}
