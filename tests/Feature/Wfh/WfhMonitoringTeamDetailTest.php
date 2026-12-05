<?php

namespace Tests\Feature\Wfh;

use App\Domains\Wfh\Models\WfhReport;
use App\Models\Field;
use App\Models\Setting;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class WfhMonitoringTeamDetailTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('db:seed', ['--class' => 'RolePermissionSeeder']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_admin_gets_team_member_detail(): void
    {
        $team = Team::factory()->create(['name' => 'Tim Aplikasi']);
        $member = User::factory()->create(['team_id' => $team->id, 'nip' => '198805012020011003']);
        $other = User::factory()->create(['team_id' => $team->id, 'name' => 'Budi Santoso']);

        $report = WfhReport::factory()->status('approved')->create([
            'user_id' => $member->id,
            'report_date' => now()->toDateString(),
        ]);
        $this->addAttendance($report, 'pagi');
        $this->addAttendance($report, 'siang');
        $report->activities()->create(['activity' => 'Kerja lapangan', 'sort_order' => 0]);

        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);

        $response = $this->getJson("/api/admin/wfh/monitoring/teams/{$team->id}?date=".now()->toDateString())
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertSame($team->id, $response->json('data.team.id'));
        $this->assertSame('Tim Aplikasi', $response->json('data.team.name'));
        $this->assertSame(2, $response->json('data.team.member_count'));
        $this->assertSame(now()->toDateString(), $response->json('data.date'));

        // Name-ordered: "Budi Santoso" before the factory default name.
        $members = $response->json('data.members');
        $this->assertCount(2, $members);
        $names = array_column($members, 'name');
        $this->assertSame($names, collect($names)->sort()->values()->all());

        $reportRow = collect($members)->firstWhere('id', $member->id);
        $this->assertNotNull($reportRow);
        $this->assertSame($member->nip, $reportRow['nip']);
        $this->assertSame('approved', $reportRow['report_status']);
        $this->assertSame(['pagi', 'siang'], $reportRow['sessions']);
        $this->assertSame(1, $reportRow['activity_count']);

        $emptyRow = collect($members)->firstWhere('id', $other->id);
        $this->assertSame(null, $emptyRow['report_status']);
        $this->assertSame([], $emptyRow['sessions']);
        $this->assertSame(0, $emptyRow['activity_count']);
    }

    public function test_detail_uses_same_visibility_matrix_as_board(): void
    {
        // The detail endpoint must answer exactly like the board (Task 1
        // matrix in WfhMonitoringTest): same first-led-team rule for kepala
        // tim, same cross-field 403, same fail-closed answer for a plain
        // permission holder, and the same uniform 403 for an unknown id.
        $fieldA = Field::factory()->create(['name' => 'Bidang A']);
        $teamA1 = Team::factory()->create(['field_id' => $fieldA->id, 'name' => 'Tim A1']);
        $teamA2 = Team::factory()->create(['field_id' => $fieldA->id, 'name' => 'Tim A2']);
        $fieldB = Field::factory()->create(['name' => 'Bidang B']);
        $teamB1 = Team::factory()->create(['field_id' => $fieldB->id, 'name' => 'Tim B1']);

        $kepalaBidang = User::factory()->create(['team_id' => $teamA1->id]);
        $kepalaBidang->assignRole('kepala_bidang');
        $fieldA->update(['head_id' => $kepalaBidang->id]);

        $kepalaTim = User::factory()->create(['team_id' => $teamA1->id]);
        $kepalaTim->assignRole('kepala_tim');
        $teamA1->update(['leader_id' => $kepalaTim->id]);
        $teamA2->update(['leader_id' => $kepalaTim->id]);

        $staf = User::factory()->create(['team_id' => $teamA1->id]);
        $staf->assignRole('staf');
        $staf->givePermissionTo('wfh.monitoring.view');

        Sanctum::actingAs($kepalaBidang);
        $this->getJson("/api/admin/wfh/monitoring/teams/{$teamA1->id}")->assertOk();
        $this->getJson("/api/admin/wfh/monitoring/teams/{$teamB1->id}")->assertForbidden();
        $this->getJson('/api/admin/wfh/monitoring/teams/999999')->assertForbidden();

        Sanctum::actingAs($kepalaTim);
        $this->getJson("/api/admin/wfh/monitoring/teams/{$teamA1->id}")->assertOk();
        $this->getJson("/api/admin/wfh/monitoring/teams/{$teamA2->id}")->assertForbidden();
        $this->getJson('/api/admin/wfh/monitoring/teams/999999')->assertForbidden();

        Sanctum::actingAs($staf);
        $this->getJson("/api/admin/wfh/monitoring/teams/{$teamA1->id}")->assertForbidden();
        $this->getJson('/api/admin/wfh/monitoring/teams/999999')->assertForbidden();
    }

    /**
     * Ship review #53 (security LOW): `monitoringTeamAccess` used the
     * SCOPE-RESOLUTION field (`ledFieldId`, with its "own team's field"
     * fallback) for the kepala_bidang AUTHORIZATION branch, so a
     * kepala_bidang WITHOUT any field headship — a mis-provisioned role —
     * could open every team of the field their own team sits in. The
     * strict `head_id` rule (TeamReportScope's answer) must apply instead:
     * own team included, every explicit id is 403.
     */
    public function test_headless_kepala_bidang_is_denied_every_explicit_id(): void
    {
        $fieldA = Field::factory()->create();
        $teamA1 = Team::factory()->create(['field_id' => $fieldA->id]);
        $teamA2 = Team::factory()->create(['field_id' => $fieldA->id]);

        $headlessKepalaBidang = User::factory()->create(['team_id' => $teamA1->id]);
        $headlessKepalaBidang->assignRole('kepala_bidang');
        $headlessKepalaBidang->givePermissionTo('wfh.monitoring.view');

        Sanctum::actingAs($headlessKepalaBidang);
        $this->getJson("/api/admin/wfh/monitoring/teams/{$teamA2->id}")->assertForbidden();
        $this->getJson("/api/admin/wfh/monitoring/teams/{$teamA1->id}")->assertForbidden();
        $this->getJson('/api/admin/wfh/monitoring/teams/999999')->assertForbidden();
    }

    /**
     * A kepala_tim who ALSO heads a field must keep working through the
     * kepala_tim branch: strict `head_id` on kepala_bidang must not let the
     * headship widen a kepala_tim's scope beyond their first led team.
     */
    public function test_kepala_tim_with_field_headship_still_limited_to_first_led_team(): void
    {
        $fieldA = Field::factory()->create();
        $teamA1 = Team::factory()->create(['field_id' => $fieldA->id]);
        $teamA2 = Team::factory()->create(['field_id' => $fieldA->id]);

        $kepalaTim = User::factory()->create(['team_id' => $teamA1->id]);
        $kepalaTim->assignRole('kepala_tim');
        $teamA1->update(['leader_id' => $kepalaTim->id]);
        $fieldA->update(['head_id' => $kepalaTim->id]);
        $kepalaTim->givePermissionTo('wfh.monitoring.view');

        Sanctum::actingAs($kepalaTim);
        $this->getJson("/api/admin/wfh/monitoring/teams/{$teamA1->id}")->assertOk();
        $this->getJson("/api/admin/wfh/monitoring/teams/{$teamA2->id}")->assertForbidden();
    }

    public function test_detail_lists_members_of_team_without_any_report(): void
    {
        // The "belum lapor" heartland must not dead-end: a team with zero
        // reports still lists every active member with null report_status.
        $team = Team::factory()->create();
        $member = User::factory()->create(['team_id' => $team->id]);

        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);

        $response = $this->getJson("/api/admin/wfh/monitoring/teams/{$team->id}")->assertOk();

        $members = $response->json('data.members');
        $this->assertCount(1, $members);
        $this->assertSame($member->id, $members[0]['id']);
        $this->assertSame($member->name, $members[0]['name']);
        $this->assertSame(null, $members[0]['report_status']);
        $this->assertSame([], $members[0]['sessions']);
        $this->assertSame(0, $members[0]['activity_count']);
    }

    public function test_admin_unknown_team_id_answers_same_uniform_403(): void
    {
        // Admin bypasses the scope rules, so an unknown id used to answer 200
        // with `team.id: null`, breaking the OpenAPI contract (required,
        // non-nullable) and the detail page's header. Unknown ids answer the
        // SAME 403 every other actor gets — no existence oracle, no null team.
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);

        $this->getJson('/api/admin/wfh/monitoring/teams/999999')
            ->assertForbidden()
            ->assertJsonPath('success', false);
    }

    public function test_detail_keeps_a_rejected_only_member_visible(): void
    {
        // Half of the PDF-parity claim: a member whose only non-draft report
        // is rejected keeps that row and surfaces status `rejected` — the
        // member is NOT dropped to "belum lapor".
        $team = Team::factory()->create();
        $member = User::factory()->create(['team_id' => $team->id]);

        WfhReport::factory()->status('rejected')->create([
            'user_id' => $member->id,
            'report_date' => now()->toDateString(),
        ]);

        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);

        $members = collect($this->getJson("/api/admin/wfh/monitoring/teams/{$team->id}")
            ->assertOk()
            ->json('data.members'));

        $this->assertSame('rejected', $members->firstWhere('id', $member->id)['report_status']);
    }

    /**
     * The partial unique index only constrains LIVE reports
     * (draft/pending/approved), so a member may carry SEVERAL rejected
     * rows for the same date. The selection rule breaks that tie by
     * `updated_at` descending (both rejected → same "not live" bucket);
     * this pins that branch. Without it, the newest rejection would be
     * chosen by insert order and an older rejected report could shadow
     * the one the supervisor just reviewed.
     */
    public function test_detail_prefers_the_newest_of_two_rejected_reports(): void
    {
        $team = Team::factory()->create();
        $member = User::factory()->create(['team_id' => $team->id]);

        $older = WfhReport::factory()->status('rejected')->create([
            'user_id' => $member->id,
            'report_date' => now()->toDateString(),
        ]);
        $older->forceFill(['updated_at' => now()->subDay()])->saveQuietly();

        $newer = WfhReport::factory()->status('rejected')->create([
            'user_id' => $member->id,
            'report_date' => now()->toDateString(),
        ]);
        $newer->forceFill(['updated_at' => now()])->saveQuietly();

        // Identity is observable through the row: only the newer rejection
        // carries an attendance marker.
        $this->addAttendance($newer, 'pagi');

        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);

        $response = $this->getJson("/api/admin/wfh/monitoring/teams/{$team->id}")
            ->assertOk();

        $row = collect($response->json('data.members'))->firstWhere('id', $member->id);
        $this->assertSame('rejected', $row['report_status']);
        $this->assertSame(['pagi'], $row['sessions']);
    }

    public function test_detail_excludes_inactive_members(): void
    {
        $team = Team::factory()->create();
        $active = User::factory()->create(['team_id' => $team->id]);
        $inactive = User::factory()->create(['team_id' => $team->id, 'is_active' => false]);

        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);

        $response = $this->getJson("/api/admin/wfh/monitoring/teams/{$team->id}")->assertOk();

        $ids = array_column($response->json('data.members'), 'id');
        $this->assertContains($active->id, $ids);
        $this->assertNotContains($inactive->id, $ids);
        $this->assertSame(1, $response->json('data.team.member_count'));

    }

    public function test_detail_ignores_draft_and_prefers_live_over_rejected(): void
    {

        $team = Team::factory()->create(['name' => 'Tim Seleksi']);
        $draftOnly = User::factory()->create(['team_id' => $team->id, 'name' => 'Cici Draft']);
        $liveWinner = User::factory()->create(['team_id' => $team->id, 'name' => 'Andi Live']);

        // Draft only → not selected (author-private, never surfaces).
        WfhReport::factory()->status('draft')->create([
            'user_id' => $draftOnly->id,
            'report_date' => now()->toDateString(),
        ]);

        // Rejected first, live later → the live one wins the selection.
        WfhReport::factory()->status('rejected')->create([
            'user_id' => $liveWinner->id,
            'report_date' => now()->toDateString(),
        ]);
        WfhReport::factory()->status('pending')->create([
            'user_id' => $liveWinner->id,
            'report_date' => now()->toDateString(),
        ]);

        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);

        $members = collect($this->getJson("/api/admin/wfh/monitoring/teams/{$team->id}")
            ->assertOk()
            ->json('data.members'));

        $this->assertSame(null, $members->firstWhere('id', $draftOnly->id)['report_status']);
        $this->assertSame('pending', $members->firstWhere('id', $liveWinner->id)['report_status']);
    }

    public function test_detail_rejects_invalid_date(): void
    {
        $team = Team::factory()->create();
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);

        $this->getJson("/api/admin/wfh/monitoring/teams/{$team->id}?date=not-a-date")
            ->assertStatus(422)
            ->assertJsonValidationErrors('date');
    }

    public function test_unauthenticated_401(): void
    {
        $this->getJson('/api/admin/wfh/monitoring/teams/1')->assertStatus(401);
    }

    /**
     * Ship review #53 G4: an authenticated actor WITHOUT
     * `wfh.monitoring.view` must get the same uniform 403 for every
     * explicit id — own team's id and a nonexistent one alike (no
     * existence probing through a permission error). Note: this pins the
     * permission CONTRACT, not the middleware layer specifically — route
     * middleware, the controller's `authorize()`, and the access rule all
     * answer the same 403 (defense-in-depth, as the sibling test below
     * documents).
     */
    public function test_actor_without_permission_answers_403_before_controller(): void
    {
        $team = Team::factory()->create();
        $actor = User::factory()->create(['team_id' => $team->id]);
        $actor->assignRole('staf');
        Sanctum::actingAs($actor);

        $this->getJson("/api/admin/wfh/monitoring/teams/{$team->id}")->assertForbidden();
        $this->getJson('/api/admin/wfh/monitoring/teams/999999')->assertForbidden();
    }

    /**
     * Ship review #49 B7: the route constrains `{team}` to digits. A
     * non-numeric id never reaches the controller (which types the parameter
     * `int`), so it answers the framework's 404 — not a 500 TypeError.
     */
    public function test_non_numeric_team_id_answers_404_from_route_constraint(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);

        $this->getJson('/api/admin/wfh/monitoring/teams/not-a-number')->assertNotFound();
    }

    /**
     * Ship review #50 B7 (overflow): the route pattern `[0-9]+` is
     * unbounded, so a 20-digit segment passes the router but overflows the
     * controller's `int $team` parameter → 500 TypeError. Bound the pattern
     * at 10 digits (64-bit int range) and pin the 404 for anything longer.
     */
    public function test_overflowing_team_id_answers_404_not_500(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);

        $this->getJson('/api/admin/wfh/monitoring/teams/99999999999999999999')
            ->assertNotFound();
    }

    /**
     * The calendar validation contract (verified empirically, ship #50):
     * Laravel's `date_format:Y-m-d` already rejects impossible calendar
     * dates — `2026-02-30` is invalid because strtotime() normalizes it to
     * a March date that does not match the requested format. Pin it so a
     * future refactor to `date` or regex cannot silently reintroduce the
     * rollover acceptance.
     */
    public function test_detail_rejects_calendar_impossible_date(): void
    {
        $team = Team::factory()->create();
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);

        $this->getJson("/api/admin/wfh/monitoring/teams/{$team->id}?date=2026-02-30")
            ->assertStatus(422)
            ->assertJsonValidationErrors('date');
    }

    /**
     * Error-contract precedence: access (403) must win over validation
     * (422) — a permission holder outside the scope probing with a
     * malformed date learns only "unauthorized", not that the request
     * reached the validator. The actor HOLDS `wfh.monitoring.view` (the
     * route middleware and authorize() both pass) and the team id names a
     * real, resolvable team outside the actor's scope — so the ONLY gate
     * that can produce the 403 is `monitoringTeamAccess()` inside
     * showTeam(). A bare staf without the permission would be answered by
     * the middleware before the controller runs, and swapping the ordering
     * inside showTeam() would stay green (ship review #51 B1: the actor
     * was exactly that bare staf).
     */
    public function test_403_precedes_date_validation(): void
    {
        $fieldA = Field::factory()->create();
        $teamA1 = Team::factory()->create(['field_id' => $fieldA->id]);
        $teamA2 = Team::factory()->create(['field_id' => $fieldA->id]);

        $kepalaTim = User::factory()->create(['team_id' => $teamA1->id]);
        $kepalaTim->assignRole('kepala_tim');
        $teamA1->update(['leader_id' => $kepalaTim->id]);
        $kepalaTim->givePermissionTo('wfh.monitoring.view');
        Sanctum::actingAs($kepalaTim);

        // Resolvable team, wrong scope: 403 from the access check, not the
        // middleware and not the validator.
        $this->getJson("/api/admin/wfh/monitoring/teams/{$teamA2->id}?date=not-a-date")
            ->assertStatus(403);
    }

    /**
     * Mirror case: the SAME permission-holding actor opening an IN-SCOPE
     * team with the same malformed date reaches the validator and answers
     * 422 — pinning that the 403 above is scope-driven ordering, not a
     * blanket date rejection.
     */
    public function test_422_for_in_scope_team_with_malformed_date(): void
    {
        $fieldA = Field::factory()->create();
        $teamA1 = Team::factory()->create(['field_id' => $fieldA->id]);

        $kepalaTim = User::factory()->create(['team_id' => $teamA1->id]);
        $kepalaTim->assignRole('kepala_tim');
        $teamA1->update(['leader_id' => $kepalaTim->id]);
        $kepalaTim->givePermissionTo('wfh.monitoring.view');
        Sanctum::actingAs($kepalaTim);

        $this->getJson("/api/admin/wfh/monitoring/teams/{$teamA1->id}?date=not-a-date")
            ->assertStatus(422)
            ->assertJsonValidationErrors('date');
    }

    /**
     * The default-date path the client exercises when the board opens the
     * detail page from a bare link: an omitted `?date=` must resolve to
     * `now()` in the APP timezone (Asia/Jakarta) — pinned with
     * `setTestNow` so a future default change (e.g. a UTC seam) cannot
     * silently shift which day the endpoint answers (ship review #52
     * recommended).
     *
     * The instant is 00:30 WIB, i.e. 17:30 UTC on the PREVIOUS day: with
     * `23:30` (16:30 UTC) both timezones report the same calendar date, so
     * the pin stayed green under `now()->utc()` (ship review #53 F1).
     */
    public function test_detail_defaults_date_to_now_in_app_timezone(): void
    {
        Carbon::setTestNow('2026-12-06 00:30:00');
        $team = Team::factory()->create();
        $member = User::factory()->create(['team_id' => $team->id]);

        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);

        $response = $this->getJson("/api/admin/wfh/monitoring/teams/{$team->id}")->assertOk();

        $this->assertSame('2026-12-06', $response->json('data.date'));
        // The members listed are for THAT resolved date, not a stale one.
        $this->assertSame([$member->id], array_column($response->json('data.members'), 'id'));
    }

    /**
     * The session chips must follow the configured session order
     * (pagi→siang→sore), not the insert order of the attendance rows, and
     * the unique index guarantee must hold even if a stray duplicate
     * slipped in (ship review #52: `pluck()->filter()` returned insert
     * order and a dupes pair would collide the React key).
     */
    public function test_detail_sessions_ordered_by_configured_session_order(): void
    {
        $team = Team::factory()->create();
        $member = User::factory()->create(['team_id' => $team->id]);

        $report = WfhReport::factory()->status('approved')->create([
            'user_id' => $member->id,
            'report_date' => now()->toDateString(),
        ]);
        // Insert in REVERSE order: the row order must not leak into the
        // rendered chips.
        $this->addAttendance($report, 'sore');
        $this->addAttendance($report, 'pagi');
        $this->addAttendance($report, 'siang');

        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);

        $response = $this->getJson("/api/admin/wfh/monitoring/teams/{$team->id}?date=".now()->toDateString())
            ->assertOk();

        $members = $response->json('data.members');
        $this->assertSame(['pagi', 'siang', 'sore'], $members[0]['sessions']);
    }

    /**
     * A session value the configured `wfh_sessions` list no longer contains
     * (rows written before the setting was narrowed) is a historical row,
     * not an active session: it must NOT surface as a chip. The earlier
     * version of this test expected it to sort LAST — rendering a disabled
     * session contradicts the chip contract (chips = configured universe)
     * and the empty-list pin: with `wfh_sessions: []` a "sort last" rule
     * would still render every legacy row. Insert order must still not
     * leak for the sessions that DO render.
     */
    public function test_detail_unconfigured_session_is_not_rendered(): void
    {
        Setting::set('wfh_sessions', ['pagi', 'siang']);

        $team = Team::factory()->create();
        $member = User::factory()->create(['team_id' => $team->id]);

        $report = WfhReport::factory()->status('approved')->create([
            'user_id' => $member->id,
            'report_date' => now()->toDateString(),
        ]);
        // Insert the legacy row FIRST: it must not surface at all.
        $this->addAttendance($report, 'sore');
        $this->addAttendance($report, 'siang');

        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);

        $response = $this->getJson("/api/admin/wfh/monitoring/teams/{$team->id}?date=".now()->toDateString())
            ->assertOk();

        $this->assertSame(['siang'], $response->json('data.members.0.sessions'));
    }

    /**
     * Ship review #53 F3: `getTeamMonitoringDetail(Team $team, ...)` takes
     * the row `monitoringTeamAccess` already resolved — re-querying
     * `Team::find` inside the repository would be a second identical SELECT
     * per request, and no other test would notice. Pinned by query log:
     * exactly ONE `teams` read may run per detail request.
     */
    public function test_detail_resolves_team_with_a_single_select(): void
    {
        $team = Team::factory()->create();
        $member = User::factory()->create(['team_id' => $team->id]);

        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);

        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->getJson("/api/admin/wfh/monitoring/teams/{$team->id}?date=".now()->toDateString())
            ->assertOk();

        $teamSelects = collect(DB::getQueryLog())
            ->filter(fn (array $entry) => str_contains($entry['query'], 'from "teams"')
                || str_contains($entry['query'], 'from `teams`'));

        $this->assertCount(1, $teamSelects, 'Exactly one teams SELECT per detail request.');
    }

    /**
     * Companion to the single-`teams`-SELECT pin: `activity_count` reads
     * `activities` for EVERY report row. A removed eager load would turn
     * that into one lazy SELECT per member (N+1), which the `teams` count
     * above cannot see. Pinned by query log: the whole detail request may
     * read `wfh_report_activities` at most once, however many members
     * carry reports.
     */
    public function test_detail_loads_activities_in_one_query(): void
    {
        $team = Team::factory()->create();
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);

        // Three members with live reports: the N+1 needs more than one row
        // to show itself.
        foreach (range(1, 3) as $i) {
            $member = User::factory()->create(['team_id' => $team->id]);
            $report = WfhReport::factory()->status('approved')->create([
                'user_id' => $member->id,
                'report_date' => now()->toDateString(),
            ]);
            $report->activities()->create(['activity' => "Kegiatan {$i}", 'sort_order' => 0]);
        }

        DB::enableQueryLog();
        DB::flushQueryLog();
        $response = $this->getJson("/api/admin/wfh/monitoring/teams/{$team->id}?date=".now()->toDateString())
            ->assertOk();

        $activitySelects = collect(DB::getQueryLog())
            ->filter(fn (array $entry) => str_contains($entry['query'], 'from "wfh_report_activities"')
                || str_contains($entry['query'], 'from `wfh_report_activities`'));

        $this->assertCount(1, $activitySelects, 'Activities must load in one query, not per member.');
        $this->assertSame([1, 1, 1], array_column($response->json('data.members'), 'activity_count'));
    }

    /**
     * Ship review #53 R1: the FE gate now requires permission AND role, so
     * a role-holder whose `wfh.monitoring.view` was revoked (a real
     * scenario — RoleController::updatePermissions) must be denied
     * server-side too, not only lose the link client-side. A bare `staf`
     * actor cannot pin this half: the gate under test is the permission,
     * not the role. The permission is revoked from the ROLE
     * (RoleController::updatePermissions → syncPermissions) — a
     * user-level revokePermissionTo is a no-op for role-inherited
     * permissions.
     */
    public function test_role_holder_with_revoked_permission_is_denied(): void
    {
        $team = Team::factory()->create();
        $kepalaTim = User::factory()->create(['team_id' => $team->id]);
        $kepalaTim->assignRole('kepala_tim');
        $team->update(['leader_id' => $kepalaTim->id]);

        $role = Role::findByName('kepala_tim');
        $role->revokePermissionTo('wfh.monitoring.view');

        Sanctum::actingAs($kepalaTim);

        // Their own led team: in scope for the ROLE, denied for the
        // revoked PERMISSION — the same 403 the FE no longer advertises.
        $this->getJson("/api/admin/wfh/monitoring/teams/{$team->id}")->assertForbidden();
        $this->getJson('/api/admin/wfh/monitoring/teams/999999')->assertForbidden();

        // Restore: the Spatie role-permission state outlives
        // RefreshDatabase (cached tables are shared), so a mutated role
        // would poison every later test in the suite.
        $role->givePermissionTo('wfh.monitoring.view');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * Ship review #53 R3: `session-config` must read the configured
     * setting, not just the default — the attendance form renders from
     * this response.
     */
    public function test_narrowed_session_setting_narrows_session_config(): void
    {
        Setting::set('wfh_sessions', ['pagi']);

        $user = User::factory()->create();
        $user->assignRole('staf');
        Sanctum::actingAs($user);

        $this->getJson('/api/wfh/session-config')
            ->assertOk()
            ->assertJsonPath('data.sessions', ['pagi']);
    }

    /**
     * A soft-deleted team is not a real team row any more: the detail
     * takes the same uniform 403 as an unknown id for EVERY actor,
     * kepala_bidang included. `Team::createOrRestore` recycles ids, so a
     * trashed row must never answer 200 on the way to being reused — the
     * field head would otherwise see whatever the trashed team held.
     */
    public function test_soft_deleted_team_answers_the_uniform_403(): void
    {
        $field = Field::factory()->create();
        $team = Team::factory()->create(['field_id' => $field->id]);
        $member = User::factory()->create(['team_id' => $team->id]);

        $kepalaBidang = User::factory()->create();
        $kepalaBidang->assignRole('kepala_bidang');
        $field->update(['head_id' => $kepalaBidang->id]);

        $report = WfhReport::factory()->status('approved')->create([
            'user_id' => $member->id,
            'report_date' => now()->toDateString(),
        ]);
        $this->addAttendance($report, 'pagi');

        $team->delete();

        Sanctum::actingAs($kepalaBidang);
        $this->getJson("/api/admin/wfh/monitoring/teams/{$team->id}")
            ->assertForbidden();

        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);
        $this->getJson("/api/admin/wfh/monitoring/teams/{$team->id}")
            ->assertForbidden();
    }

    /**
     * The settings guard accepts an EMPTY `wfh_sessions` list (= no active
     * sessions). Every narrowing test above uses a non-empty subset; this
     * pins the degenerate case at the detail surface: session ordering
     * degrades to "everything last" and NO session chip is rendered —
     * including a legacy attendance row written before the setting was
     * emptied, which must not surface on its own.
     */
    public function test_detail_with_empty_session_setting_renders_no_session_chips(): void
    {
        Setting::set('wfh_sessions', []);

        $team = Team::factory()->create();
        $member = User::factory()->create(['team_id' => $team->id]);
        $report = WfhReport::factory()->status('approved')->create([
            'user_id' => $member->id,
            'report_date' => now()->toDateString(),
        ]);
        $this->addAttendance($report, 'pagi');

        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);

        $this->getJson("/api/admin/wfh/monitoring/teams/{$team->id}?date=".now()->toDateString())
            ->assertOk()
            ->assertJsonPath('data.members.0.sessions', []);
    }

    /**
     * The 403 tests above pin the CONTRACT (middleware, `authorize()` and
     * the access rule all answer 403 — removing any ONE stays green).
     * This pins the route-table half of that contract by introspection:
     * the detail route MUST keep `permission:wfh.monitoring.view`
     * registered, so a route-table edit cannot silently re-route the
     * check into the controller alone (RouteControllerGuardParityTest
     * guards the mutating routes; this is the read-route counterpart for
     * the detail endpoint).
     */
    public function test_detail_route_registers_the_monitoring_permission_middleware(): void
    {
        $route = collect(Route::getRoutes()->getRoutes())
            ->first(fn ($route) => str_contains($route->uri(), 'admin/wfh/monitoring/teams/{team}'));

        $this->assertNotNull($route, 'The team-detail route must stay registered.');

        $names = collect($route->gatherMiddleware())
            ->map(fn ($middleware) => is_string($middleware) ? $middleware : (string) $middleware);

        $this->assertContains('permission:wfh.monitoring.view', $names->all());
    }

    private function addAttendance(WfhReport $report, string $session): void
    {
        $report->attendances()->create([
            'user_id' => $report->user_id,
            'date' => $report->report_date->format('Y-m-d'),
            'session' => $session,
            'photo_path' => 'attendances/fake/test.jpg',
            'check_in_at' => now(),
        ]);
    }
}
