<?php

namespace Tests\Feature\Organization;

use App\Domains\Organization\Services\TeamMembershipService;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Unit-level feature tests for TeamMembershipService (plan Task 7).
 *
 * The invariant under test everywhere: a team's leader_id always points at a
 * user whose team_id is that team. assign/remove/detachAll must keep it true.
 */
class TeamMembershipServiceTest extends TestCase
{
    use RefreshDatabase;

    private TeamMembershipService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = $this->app->make(TeamMembershipService::class);
    }

    private function teamWithLeader(?User $leader = null): array
    {
        $team = Team::factory()->create();
        $leader ??= User::factory()->create(['team_id' => $team->id]);
        $team->update(['leader_id' => $leader->id]);

        return [$team, $leader];
    }

    public function test_assign_overwrites_team_id_and_clears_old_leadership(): void
    {
        [$oldTeam, $leader] = $this->teamWithLeader();
        [$targetTeam, $targetLeader] = $this->teamWithLeader();
        $member = User::factory()->create(['team_id' => $oldTeam->id]);

        $this->service->assign($targetTeam->id, [$leader->id, $member->id]);

        // Both users moved to the target team (overwrite, not skip).
        $this->assertSame($targetTeam->id, $leader->fresh()->team_id);
        $this->assertSame($targetTeam->id, $member->fresh()->team_id);

        // The moved leader no longer leads the old team; the target team's
        // own leader is untouched (only leaders who LEAVE are demoted).
        $this->assertNull($oldTeam->fresh()->leader_id);
        $this->assertSame($targetLeader->id, $targetTeam->fresh()->leader_id);
    }

    public function test_assign_accepts_teamless_users(): void
    {
        [$targetTeam] = $this->teamWithLeader();
        $teamless = User::factory()->create(['team_id' => null]);

        $this->service->assign($targetTeam->id, [$teamless->id]);

        $this->assertSame($targetTeam->id, $teamless->fresh()->team_id);
    }

    public function test_assign_keeps_leadership_when_the_leader_already_leads_the_target_team(): void
    {
        // Adding the target team's own leader to it again must not demote them.
        [$targetTeam, $leader] = $this->teamWithLeader();

        $this->service->assign($targetTeam->id, [$leader->id]);

        $this->assertSame($leader->id, $targetTeam->fresh()->leader_id);
        $this->assertSame($targetTeam->id, $leader->fresh()->team_id);
    }

    public function test_assign_ignores_ids_that_do_not_exist(): void
    {
        [$targetTeam, $targetLeader] = $this->teamWithLeader();

        $this->service->assign($targetTeam->id, [99999]);

        // Only the team's own leader remains; the bogus id changed nothing.
        $this->assertSame([$targetLeader->id], User::where('team_id', $targetTeam->id)->pluck('id')->all());
    }

    public function test_remove_clears_leadership_when_the_leader_leaves(): void
    {
        [$team, $leader] = $this->teamWithLeader();

        $this->service->remove($team->id, $leader->id);

        $this->assertNull($leader->fresh()->team_id);
        $this->assertNull($team->fresh()->leader_id);
    }

    public function test_remove_plain_member_leaves_leadership_alone(): void
    {
        [$team, $leader] = $this->teamWithLeader();
        $member = User::factory()->create(['team_id' => $team->id]);

        $this->service->remove($team->id, $member->id);

        $this->assertNull($member->fresh()->team_id);
        $this->assertSame($leader->id, $team->fresh()->leader_id);
    }

    public function test_remove_user_from_another_team_is_a_no_op(): void
    {
        [$team, $leader] = $this->teamWithLeader();
        $otherTeam = Team::factory()->create();
        $outsider = User::factory()->create(['team_id' => $otherTeam->id]);

        $this->service->remove($team->id, $outsider->id);

        $this->assertSame($otherTeam->id, $outsider->fresh()->team_id);
        $this->assertSame($leader->id, $team->fresh()->leader_id);
    }

    public function test_detach_all_empties_members_and_leadership(): void
    {
        [$team, $leader] = $this->teamWithLeader();
        User::factory()->create(['team_id' => $team->id]);

        $this->service->detachAll($team->id);

        $this->assertSame(0, User::where('team_id', $team->id)->count());
        $this->assertNull($leader->fresh()->team_id);
        $this->assertNull($team->fresh()->leader_id);
    }
}
