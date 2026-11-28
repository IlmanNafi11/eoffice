<?php

namespace App\Domains\Organization\Services;

use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Single source of the membership rules (plan Task 7).
 *
 * Invariant kept true by every method: a team's `leader_id` always points at a
 * user whose `users.team_id` is that team. Leaving or being removed from a team
 * therefore demotes you; joining does not promote you.
 *
 * The FK on `wfh_team_reports.team_id` uses `cascadeOnDelete()`, which never
 * fires for a soft delete — that is why `detachAll()` releases members
 * explicitly instead of relying on the database.
 */
class TeamMembershipService
{
    /**
     * Bulk move: overwrite `users.team_id` for every id (moving from any team
     * or from no team). Teams whose leader just left are demoted.
     *
     * @param  array<int, int>  $userIds
     */
    public function assign(int $teamId, array $userIds): void
    {
        $ids = array_values(array_unique(array_map('intval', $userIds)));

        if ($ids === []) {
            return;
        }

        DB::transaction(function () use ($teamId, $ids): void {
            // Only leaders that are actually leaving lose their role — a leader
            // already in the target team keeps leading it.
            Team::query()
                ->whereIn('leader_id', $ids)
                ->whereKeyNot($teamId)
                ->update(['leader_id' => null]);

            User::query()
                ->whereIn('id', $ids)
                ->update(['team_id' => $teamId]);
        });
    }

    /** Remove one member; demote them when they led this team. */
    public function remove(int $teamId, int $userId): void
    {
        DB::transaction(function () use ($teamId, $userId): void {
            Team::query()
                ->whereKey($teamId)
                ->where('leader_id', $userId)
                ->update(['leader_id' => null]);

            User::query()
                ->whereKey($userId)
                ->where('team_id', $teamId)
                ->update(['team_id' => null]);
        });
    }

    /** Release every member of a team being deleted, along with its leader. */
    public function detachAll(int $teamId): void
    {
        DB::transaction(function () use ($teamId): void {
            Team::query()->whereKey($teamId)->update(['leader_id' => null]);

            User::query()
                ->where('team_id', $teamId)
                ->update(['team_id' => null]);
        });
    }
}
