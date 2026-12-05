<?php

namespace Tests\Feature\Wfh;

use App\Domains\Wfh\Models\WfhAttendance;
use App\Domains\Wfh\Models\WfhReport;
use App\Models\Field;
use App\Models\Setting;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WfhMonitoringTest extends TestCase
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

    public function test_admin_can_view_monitoring_for_all_teams(): void
    {
        $field = Field::factory()->create();
        $team = Team::factory()->create(['field_id' => $field->id]);
        $admin = User::factory()->create(['team_id' => $team->id]);
        $admin->assignRole('admin');

        Sanctum::actingAs($admin);

        $this->getJson('/api/admin/wfh/monitoring')
            ->assertStatus(200)
            ->assertJsonStructure(['success', 'data' => ['date', 'team_id', 'no_report', 'teams', 'stats', 'trend', 'trend_delta', 'attention_total']])
            // Ship review #39: the unused `not_checked_in` roster is gone —
            // only the count survives in stats. Pin the removal so a
            // re-added unbounded array fails here.
            ->assertJsonMissingPath('data.not_checked_in');
    }

    public function test_monitoring_lists_carry_identity_only(): void
    {
        // Ship review #35 Medium → #36 closeout: the board identifies people
        // as non-compliant, so the response must stay identity-only. This is
        // the runtime guard for the OpenAPI 6.17.5 narrowing — a refactor
        // that re-adds a column (or selects `*`) fails here, not in prod.
        $field = Field::factory()->create();
        $team = Team::factory()->create(['field_id' => $field->id]);
        $admin = User::factory()->create(['team_id' => $team->id]);
        $admin->assignRole('admin');
        $user = User::factory()->create([
            'team_id' => $team->id,
            'nip' => '198805012020011003',
            'email' => 'budi@kominfo.go.id',
            'phone' => '082156789012',
        ]);

        Sanctum::actingAs($admin);

        $response = $this->getJson('/api/admin/wfh/monitoring')->assertOk();

        // Ship review #39: `not_checked_in` is no longer in the payload, so
        // `no_report` is the only identity list left to guard.
        $row = collect($response->json('data.no_report'))
            ->first(fn (array $item) => $item['id'] === $user->id);
        $this->assertNotNull($row, 'The non-compliant user must be listed under no_report.');
        $this->assertSame($user->name, $row['name']);
        foreach (['nip', 'email', 'phone', 'is_active', 'signature_path', 'photo_path'] as $piiField) {
            $this->assertArrayNotHasKey($piiField, $row, "PII column {$piiField} leaked back into the no_report payload.");
        }
    }

    public function test_team_id_validation_rejects_malformed_values_without_an_existence_oracle(): void
    {
        // Ship review #36 (test-engineer gap + security L1): malformed
        // team_id values must be 422 — 0/negative (the falsy own-team
        // branch) and a value beyond bigint that used to reach Postgres as
        // a 500 (22003 out of range). A well-formed UNKNOWN id must NOT be
        // distinguishable from an out-of-scope one (that 422-vs-403 split
        // was the existence oracle): both answer 403 for a non-admin, and
        // an admin simply ignores the filter.
        $field = Field::factory()->create();
        $team = Team::factory()->create(['field_id' => $field->id]);
        $otherTeam = Team::factory()->create(['field_id' => Field::factory()->create()->id]);
        $admin = User::factory()->create(['team_id' => $team->id]);
        $admin->assignRole('admin');
        $kepalaBidang = User::factory()->create(['team_id' => $team->id]);
        $kepalaBidang->assignRole('kepala_bidang');

        Sanctum::actingAs($admin);
        foreach ([0, -1, PHP_INT_MAX] as $teamId) {
            $this->getJson("/api/admin/wfh/monitoring?team_id={$teamId}")
                ->assertStatus(422)
                ->assertJsonValidationErrors('team_id');
        }
        // Unknown team is indistinguishable from out-of-scope: admin ignores
        // the filter entirely, so both ids answer 200 with the org-wide board.
        $this->getJson("/api/admin/wfh/monitoring?team_id={$otherTeam->id}")->assertOk();
        $this->getJson('/api/admin/wfh/monitoring?team_id=999999')->assertOk();

        Sanctum::actingAs($kepalaBidang);
        $this->getJson("/api/admin/wfh/monitoring?team_id={$otherTeam->id}")->assertForbidden();
        $this->getJson('/api/admin/wfh/monitoring?team_id=999999')->assertForbidden();

        // Same uniformity for kepala_tim (ship review #37 M-3): an unknown
        // id must answer exactly like an out-of-scope one, so the oracle
        // cannot come back through the KT branch alone.
        $kepalaTim = User::factory()->create(['team_id' => $team->id]);
        $kepalaTim->assignRole('kepala_tim');
        Sanctum::actingAs($kepalaTim);
        $this->getJson('/api/admin/wfh/monitoring?team_id=999999')->assertForbidden();
    }

    public function test_staf_with_permission_cannot_filter_another_team_in_their_field(): void
    {
        // Ship review #37 (security Low): the explicit team_id branch checked
        // field membership only, so a staf holding wfh.monitoring.view could
        // open any in-field team's board — beyond the docblock's "KT opens
        // own team, KB opens any team in field". Ship review #38: the gate is
        // fail closed for any other actor — 403 for every explicit id, own
        // team included; the own-team board is the no-filter path.
        $field = Field::factory()->create();
        $ownTeam = Team::factory()->create(['field_id' => $field->id, 'name' => 'Tim A']);
        $sibling = Team::factory()->create(['field_id' => $field->id, 'name' => 'Tim B']);
        $staf = User::factory()->create(['team_id' => $ownTeam->id]);
        $staf->assignRole('staf');
        $staf->givePermissionTo('wfh.monitoring.view');

        Sanctum::actingAs($staf);

        $this->getJson("/api/admin/wfh/monitoring?team_id={$sibling->id}")
            ->assertForbidden();
        $this->getJson("/api/admin/wfh/monitoring?team_id={$ownTeam->id}")
            ->assertForbidden();
    }

    public function test_staf_without_explicit_filter_sees_own_team_board(): void
    {
        // Ship review #38 (test-engineer Low): the role gate answers 403 for
        // every explicit team_id from a non-KB/KT actor, while the NO-filter
        // path still answers 200 with their own-team scope. Pin the positive
        // half of that asymmetry so the fallback branch cannot silently
        // break while its negative half (the test above) stays green.
        $field = Field::factory()->create();
        $ownTeam = Team::factory()->create(['field_id' => $field->id]);
        $staf = User::factory()->create(['team_id' => $ownTeam->id]);
        $staf->assignRole('staf');
        $staf->givePermissionTo('wfh.monitoring.view');

        Sanctum::actingAs($staf);

        $this->getJson('/api/admin/wfh/monitoring')
            ->assertOk()
            ->assertJsonPath('data.team_id', $ownTeam->id);
    }

    public function test_kepala_bidang_can_view_monitoring(): void
    {
        // RED: previously crashed with "Call to undefined method User::ledTeams()"
        // because WfhMonitoringController calls $user->ledTeams() for non-admin users
        // and the User model didn't define the relation.
        $field = Field::factory()->create();
        $team = Team::factory()->create(['field_id' => $field->id]);
        $kb = User::factory()->create(['team_id' => $team->id]);
        $kb->assignRole('kepala_bidang');
        $field->update(['head_id' => $kb->id]);

        Sanctum::actingAs($kb);

        $this->getJson('/api/admin/wfh/monitoring')
            ->assertStatus(200)
            ->assertJsonPath('success', true);
    }

    public function test_kepala_bidang_sees_entire_field(): void
    {
        $field = Field::factory()->create();
        $teamA = Team::factory()->create(['field_id' => $field->id, 'name' => 'Tim A']);
        $teamB = Team::factory()->create(['field_id' => $field->id, 'name' => 'Tim B']);

        $kb = User::factory()->create(['team_id' => $teamA->id]);
        $kb->assignRole('kepala_bidang');
        $field->update(['head_id' => $kb->id]);

        Sanctum::actingAs($kb);

        $response = $this->getJson('/api/admin/wfh/monitoring')
            ->assertStatus(200)
            ->assertJsonPath('success', true);

        // Field scope → team_id should be null (entire field, not one team)
        $this->assertNull($response->json('data.team_id'),
            'KB field head harus lihat seluruh bidang (team_id=null)');
    }

    public function test_kepala_tim_still_sees_only_own_team(): void
    {
        $field = Field::factory()->create();
        $teamA = Team::factory()->create(['field_id' => $field->id, 'name' => 'Tim A']);
        $teamB = Team::factory()->create(['field_id' => $field->id, 'name' => 'Tim B']);

        $kt = User::factory()->create(['team_id' => $teamA->id]);
        $kt->assignRole('kepala_tim');
        $teamA->update(['leader_id' => $kt->id]);

        Sanctum::actingAs($kt);

        $response = $this->getJson('/api/admin/wfh/monitoring')
            ->assertStatus(200)
            ->assertJsonPath('success', true);

        // KT tetap scoped team → team_id = teamA
        $this->assertEquals($teamA->id, $response->json('data.team_id'),
            'Kepala tim harus tetap scoped ke tim sendiri');
    }

    public function test_kepala_bidang_cannot_view_other_field_team_via_query_param(): void
    {
        $fieldA = Field::factory()->create(['name' => 'Bidang A']);
        $teamA = Team::factory()->create(['field_id' => $fieldA->id, 'name' => 'Tim A']);
        $fieldB = Field::factory()->create(['name' => 'Bidang B']);
        $teamB = Team::factory()->create(['field_id' => $fieldB->id, 'name' => 'Tim B']);

        $kb = User::factory()->create(['team_id' => $teamA->id]);
        $kb->assignRole('kepala_bidang');
        $fieldA->update(['head_id' => $kb->id]);

        Sanctum::actingAs($kb);

        // KB Bidang A coba filter ke tim di Bidang B → harus 403 (cross-field leak)
        $this->getJson("/api/admin/wfh/monitoring?team_id={$teamB->id}")
            ->assertStatus(403);
    }

    public function test_kepala_bidang_can_filter_own_team_in_field(): void
    {
        $field = Field::factory()->create();
        $teamA = Team::factory()->create(['field_id' => $field->id, 'name' => 'Tim A']);
        $teamB = Team::factory()->create(['field_id' => $field->id, 'name' => 'Tim B']);

        $kb = User::factory()->create(['team_id' => $teamA->id]);
        $kb->assignRole('kepala_bidang');
        $field->update(['head_id' => $kb->id]);

        // Ship review #39 (test-engineer Medium): the old assertion only
        // echoed `data.team_id`, so a regression that forwarded the filter
        // but computed the whole field stayed green. Pin the CONTENT under
        // an explicit team filter: only team A's members are counted and
        // listed; team B's member must never appear.
        $aMember = User::factory()->create(['team_id' => $teamA->id]);
        $bMember = User::factory()->create(['team_id' => $teamB->id]);

        Sanctum::actingAs($kb);

        $response = $this->getJson("/api/admin/wfh/monitoring?team_id={$teamA->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.team_id', $teamA->id);

        // Scope = team A, whose active members are the KB itself plus the
        // seeded member (2). Team B's member must never enter any of these.
        $this->assertSame(2, $response->json('data.stats.total_members'));
        $this->assertSame(2, $response->json('data.attention_total'));
        $this->assertSame([$teamA->id], collect($response->json('data.teams'))->pluck('id')->all());

        $ids = collect($response->json('data.no_report'))->pluck('id');
        $this->assertTrue($ids->contains($aMember->id));
        $this->assertFalse($ids->contains($bMember->id), 'A team filter must not include a sibling-team member.');
    }

    public function test_kepala_tim_cannot_view_sibling_team_via_query_param(): void
    {
        // Ship review #33 (test-engineer High): field-membership alone let a
        // kepala_tim open a sibling team's board via ?team_id — while the
        // remind endpoint denied the same actor. Both endpoints must agree.
        $field = Field::factory()->create();
        $teamA = Team::factory()->create(['field_id' => $field->id, 'name' => 'Tim A']);
        $teamB = Team::factory()->create(['field_id' => $field->id, 'name' => 'Tim B']);

        $kt = User::factory()->create(['team_id' => $teamA->id]);
        $kt->assignRole('kepala_tim');
        $teamA->update(['leader_id' => $kt->id]);

        Sanctum::actingAs($kt);

        $this->getJson("/api/admin/wfh/monitoring?team_id={$teamB->id}")
            ->assertStatus(403);
    }

    public function test_kepala_tim_can_filter_own_led_team(): void
    {
        $field = Field::factory()->create();
        $teamA = Team::factory()->create(['field_id' => $field->id, 'name' => 'Tim A']);
        $teamB = Team::factory()->create(['field_id' => $field->id, 'name' => 'Tim B']);

        $kt = User::factory()->create(['team_id' => $teamA->id]);
        $kt->assignRole('kepala_tim');
        $teamA->update(['leader_id' => $kt->id]);

        Sanctum::actingAs($kt);

        $this->getJson("/api/admin/wfh/monitoring?team_id={$teamA->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.team_id', $teamA->id);
    }

    public function test_kepala_tim_can_view_monitoring(): void
    {
        $field = Field::factory()->create();
        $team = Team::factory()->create(['field_id' => $field->id]);
        $kt = User::factory()->create(['team_id' => $team->id]);
        $kt->assignRole('kepala_tim');
        $team->update(['leader_id' => $kt->id]);

        Sanctum::actingAs($kt);

        $this->getJson('/api/admin/wfh/monitoring')
            ->assertStatus(200)
            ->assertJsonPath('success', true);
    }

    public function test_staf_cannot_view_monitoring(): void
    {
        $field = Field::factory()->create();
        $team = Team::factory()->create(['field_id' => $field->id]);
        $staf = User::factory()->create(['team_id' => $team->id]);
        $staf->assignRole('staf');

        Sanctum::actingAs($staf);

        $this->getJson('/api/admin/wfh/monitoring')
            ->assertStatus(403);
    }

    // === Enriched overview: teams / stats / trend / attention ===

    public function test_monitoring_response_contains_aggregate_sections(): void
    {
        $field = Field::factory()->create();
        $team = Team::factory()->create(['field_id' => $field->id, 'name' => 'Tim A']);

        $admin = User::factory()->create(['team_id' => $team->id]);
        $admin->assignRole('admin');
        $approvedUser = User::factory()->create(['team_id' => $team->id]);
        User::factory()->create(['team_id' => $team->id]); // belum lapor

        WfhReport::factory()->pending()->create([
            'user_id' => $admin->id,
            'report_date' => now()->toDateString(),
        ]);
        WfhReport::factory()->approved()->create([
            'user_id' => $approvedUser->id,
            'report_date' => now()->toDateString(),
        ]);

        Sanctum::actingAs($admin);

        $response = $this->getJson('/api/admin/wfh/monitoring')->assertStatus(200);

        $response->assertJsonPath('data.teams.0.name', 'Tim A');
        $response->assertJsonPath('data.teams.0.member_count', 3);
        $response->assertJsonPath('data.teams.0.submitted', 2);
        $response->assertJsonPath('data.teams.0.not_submitted', 1);

        $response->assertJsonPath('data.stats.total_members', 3);
        $response->assertJsonPath('data.stats.compliant', 2);
        $response->assertJsonPath('data.stats.non_compliant', 1);
        $response->assertJsonPath('data.stats.not_checked_in', 3);

        $response->assertJsonPath('data.attention_total', 1);
    }

    public function test_no_report_includes_draft_and_rejected_only_users(): void
    {
        $field = Field::factory()->create();
        $team = Team::factory()->create(['field_id' => $field->id]);

        $admin = User::factory()->create(['team_id' => $team->id]);
        $admin->assignRole('admin');
        $draftOnly = User::factory()->create(['team_id' => $team->id]);
        $rejectedOnly = User::factory()->create(['team_id' => $team->id]);
        $pendingUser = User::factory()->create(['team_id' => $team->id]);
        $noReportAtAll = User::factory()->create(['team_id' => $team->id]);
        $today = now()->toDateString();

        WfhReport::factory()->status('draft')->create(['user_id' => $draftOnly->id, 'report_date' => $today]);
        WfhReport::factory()->rejected()->create(['user_id' => $rejectedOnly->id, 'report_date' => $today]);
        WfhReport::factory()->pending()->create(['user_id' => $pendingUser->id, 'report_date' => $today]);

        Sanctum::actingAs($admin);

        $ids = collect($this->getJson('/api/admin/wfh/monitoring')->assertOk()->json('data.no_report'))
            ->pluck('id');

        $this->assertTrue($ids->contains($draftOnly->id), 'Draft saja = belum lapor');
        $this->assertTrue($ids->contains($rejectedOnly->id), 'Rejected saja = belum lapor');
        $this->assertTrue($ids->contains($noReportAtAll->id), 'Tanpa laporan = belum lapor');
        $this->assertFalse($ids->contains($pendingUser->id), 'Laporan submitted = sudah lapor');
    }

    public function test_inactive_users_excluded_from_all_sections(): void
    {
        $field = Field::factory()->create();
        $team = Team::factory()->create(['field_id' => $field->id, 'name' => 'Tim A']);

        $admin = User::factory()->create(['team_id' => $team->id]);
        $admin->assignRole('admin');
        $inactive = User::factory()->create(['team_id' => $team->id, 'is_active' => false]);

        Sanctum::actingAs($admin);

        $response = $this->getJson('/api/admin/wfh/monitoring')->assertOk();

        $noReport = collect($response->json('data.no_report'))->pluck('id');

        // Ship review #39: the `not_checked_in` roster is gone; the count
        // in stats still excludes the inactive user.
        $this->assertFalse($noReport->contains($inactive->id));
        $this->assertSame(1, $response->json('data.teams.0.member_count'));
        $this->assertSame(1, $response->json('data.stats.not_checked_in'));
        $this->assertSame(1, $response->json('data.stats.total_members'));
    }

    public function test_trend_counts_submitted_reports_over_seven_workdays(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-20 10:00:00', 'Asia/Jakarta')); // Monday

        $field = Field::factory()->create();
        $team = Team::factory()->create(['field_id' => $field->id]);
        $admin = User::factory()->create(['team_id' => $team->id]);
        $admin->assignRole('admin');
        $alice = User::factory()->create(['team_id' => $team->id]);
        $bob = User::factory()->create(['team_id' => $team->id]);

        WfhReport::factory()->approved()->create(['user_id' => $alice->id, 'report_date' => '2026-07-17']);
        WfhReport::factory()->pending()->create(['user_id' => $bob->id, 'report_date' => '2026-07-17']);
        WfhReport::factory()->approved()->create(['user_id' => $alice->id, 'report_date' => '2026-07-20']);
        // Belum lapor contribution: must add 0.
        WfhReport::factory()->status('draft')->create(['user_id' => $bob->id, 'report_date' => '2026-07-16']);

        Sanctum::actingAs($admin);

        $trend = $this->getJson('/api/admin/wfh/monitoring?date=2026-07-20')->assertOk()->json('data.trend');

        $this->assertCount(7, $trend, 'Tren = 7 hari kerja');
        $this->assertSame(
            ['2026-07-10', '2026-07-13', '2026-07-14', '2026-07-15', '2026-07-16', '2026-07-17', '2026-07-20'],
            array_column($trend, 'date'),
        );
        $this->assertSame(
            [0, 0, 0, 0, 0, 2, 1],
            array_column($trend, 'count'),
        );
    }

    public function test_weekend_date_keeps_param_but_trend_ends_on_last_workday(): void
    {
        // Ship review #33 (test-engineer, Medium): all trend fixtures pinned
        // a Monday. A Saturday date must echo back as `data.date` (the UI's
        // card label) while the trend window closes on the last workday, the
        // same rule DashboardAttentionTest pins for the dashboard.
        $field = Field::factory()->create();
        $team = Team::factory()->create(['field_id' => $field->id]);
        $admin = User::factory()->create(['team_id' => $team->id]);
        $admin->assignRole('admin');

        Sanctum::actingAs($admin);

        $response = $this->getJson('/api/admin/wfh/monitoring?date=2026-07-18')->assertOk(); // Saturday

        $this->assertSame('2026-07-18', $response->json('data.date'));

        $trend = $response->json('data.trend');
        $this->assertSame('2026-07-17', end($trend)['date'], 'Tren berakhir di hari kerja terakhir (Jumat)');
    }

    public function test_trend_respects_wfh_allowed_days_setting(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-20 10:00:00', 'Asia/Jakarta'));
        Setting::set('wfh_allowed_days', [1, 2, 3]); // Senin–Rabu

        $field = Field::factory()->create();
        $team = Team::factory()->create(['field_id' => $field->id]);
        $admin = User::factory()->create(['team_id' => $team->id]);
        $admin->assignRole('admin');

        Sanctum::actingAs($admin);

        $trend = $this->getJson('/api/admin/wfh/monitoring?date=2026-07-20')->assertOk()->json('data.trend');

        $this->assertSame(
            ['2026-07-06', '2026-07-07', '2026-07-08', '2026-07-13', '2026-07-14', '2026-07-15', '2026-07-20'],
            array_column($trend, 'date'),
        );
    }

    public function test_invalid_date_format_is_a_validation_error_not_a_500(): void
    {
        // Regression (ship closeout B1): `strtotime`-style dates used to
        // reach the date columns unvalidated.
        $field = Field::factory()->create();
        $team = Team::factory()->create(['field_id' => $field->id]);
        $admin = User::factory()->create(['team_id' => $team->id]);
        $admin->assignRole('admin');

        Sanctum::actingAs($admin);

        $this->getJson('/api/admin/wfh/monitoring?date=20-07-2026')
            ->assertStatus(422);
    }

    public function test_soft_deleted_user_with_report_is_not_compliant(): void
    {
        // Regression (ship closeout B2): submittedUsersBy skipped the
        // SoftDeletes global scope, so a deleted-but-still-active user was
        // counted compliant while absent from no_report — diverging
        // stats.non_compliant from attention_total.
        $field = Field::factory()->create();
        $team = Team::factory()->create(['field_id' => $field->id, 'name' => 'Tim A']);
        $admin = User::factory()->create(['team_id' => $team->id]);
        $admin->assignRole('admin');
        $gone = User::factory()->create(['team_id' => $team->id]);

        WfhReport::factory()->approved()->create([
            'user_id' => $gone->id,
            'report_date' => now()->toDateString(),
        ]);
        $gone->delete();

        Sanctum::actingAs($admin);

        $response = $this->getJson('/api/admin/wfh/monitoring')->assertOk();

        $this->assertSame(1, $response->json('data.stats.total_members'), 'Hanya admin yang hidup');
        $this->assertSame(0, $response->json('data.stats.compliant'), 'User terhapus tidak dihitung patuh');
        $this->assertSame(1, $response->json('data.stats.non_compliant'));
        $this->assertSame(1, $response->json('data.attention_total'), 'non_compliant = attention_total');
        $this->assertSame(1, $response->json('data.teams.0.member_count'));
        $this->assertSame(0, $response->json('data.teams.0.submitted'));
    }

    public function test_trend_delta_is_rounded_to_one_decimal(): void
    {
        // Regression (ship closeout minor): 7/6 previously rendered as
        // 16.666666666666668 in the UI.
        Carbon::setTestNow(Carbon::parse('2026-07-20 10:00:00', 'Asia/Jakarta'));

        $field = Field::factory()->create();
        $team = Team::factory()->create(['field_id' => $field->id]);
        $admin = User::factory()->create(['team_id' => $team->id]);
        $admin->assignRole('admin');
        $users = User::factory()->count(7)->create(['team_id' => $team->id])->values();

        // Current window: 7 submissions (all on 2026-07-20).
        foreach ($users as $user) {
            WfhReport::factory()->approved()->create(['user_id' => $user->id, 'report_date' => '2026-07-20']);
        }
        // Previous window: 6 submissions (3 on 07-08, 3 on 07-09).
        foreach ($users->take(3) as $user) {
            WfhReport::factory()->approved()->create(['user_id' => $user->id, 'report_date' => '2026-07-08']);
        }
        foreach ($users->slice(3, 3) as $user) {
            WfhReport::factory()->approved()->create(['user_id' => $user->id, 'report_date' => '2026-07-09']);
        }

        Sanctum::actingAs($admin);

        $this->assertSame(
            16.7,
            (float) $this->getJson('/api/admin/wfh/monitoring?date=2026-07-20')->assertOk()->json('data.trend_delta'),
        );
    }

    public function test_empty_wfh_allowed_days_fails_closed_with_empty_trend(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-20 10:00:00', 'Asia/Jakarta'));
        Setting::set('wfh_allowed_days', []);

        $field = Field::factory()->create();
        $team = Team::factory()->create(['field_id' => $field->id]);
        $admin = User::factory()->create(['team_id' => $team->id]);
        $admin->assignRole('admin');

        Sanctum::actingAs($admin);

        $response = $this->getJson('/api/admin/wfh/monitoring')->assertOk();

        $this->assertSame([], $response->json('data.trend'));
        $this->assertNull($response->json('data.trend_delta'));
    }

    public function test_field_id_is_reported_for_field_scoped_actor(): void
    {
        // Spec criterion 1: `field_id` is part of the response contract but
        // was never asserted anywhere.
        $field = Field::factory()->create();
        $team = Team::factory()->create(['field_id' => $field->id]);
        $kb = User::factory()->create(['team_id' => $team->id]);
        $kb->assignRole('kepala_bidang');
        $field->update(['head_id' => $kb->id]);

        Sanctum::actingAs($kb);

        $this->assertSame(
            $field->id,
            $this->getJson('/api/admin/wfh/monitoring')->assertOk()->json('data.field_id'),
        );
    }

    public function test_trend_delta_is_negative_when_previous_window_is_larger(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-20 10:00:00', 'Asia/Jakarta'));

        $field = Field::factory()->create();
        $team = Team::factory()->create(['field_id' => $field->id]);
        $admin = User::factory()->create(['team_id' => $team->id]);
        $admin->assignRole('admin');
        $users = User::factory()->count(5)->create(['team_id' => $team->id])->values();

        // Current window: 3 submissions on 2026-07-20.
        foreach ($users->take(3) as $user) {
            WfhReport::factory()->approved()->create(['user_id' => $user->id, 'report_date' => '2026-07-20']);
        }
        // Previous window: 5 submissions (all on 07-09).
        foreach ($users as $user) {
            WfhReport::factory()->approved()->create(['user_id' => $user->id, 'report_date' => '2026-07-09']);
        }

        Sanctum::actingAs($admin);

        $this->assertSame(
            -40.0,
            (float) $this->getJson('/api/admin/wfh/monitoring?date=2026-07-20')->assertOk()->json('data.trend_delta'),
        );
    }

    public function test_trend_delta_null_when_previous_window_empty(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-20 10:00:00', 'Asia/Jakarta'));

        $field = Field::factory()->create();
        $team = Team::factory()->create(['field_id' => $field->id]);
        $admin = User::factory()->create(['team_id' => $team->id]);
        $admin->assignRole('admin');
        $submitted = User::factory()->create(['team_id' => $team->id]);

        WfhReport::factory()->approved()->create(['user_id' => $submitted->id, 'report_date' => '2026-07-20']);

        Sanctum::actingAs($admin);

        $this->assertNull(
            $this->getJson('/api/admin/wfh/monitoring?date=2026-07-20')->assertOk()->json('data.trend_delta'),
        );
    }

    public function test_trend_delta_computes_percent_change(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-20 10:00:00', 'Asia/Jakarta'));

        $field = Field::factory()->create();
        $team = Team::factory()->create(['field_id' => $field->id]);
        $admin = User::factory()->create(['team_id' => $team->id]);
        $admin->assignRole('admin');
        $users = User::factory()->count(5)->create(['team_id' => $team->id])->values();

        // Jendela saat ini (07-10..07-20 kerja): 3 pada 07-20 + 2 pada 07-17 = 5
        foreach ($users->take(3) as $user) {
            WfhReport::factory()->approved()->create(['user_id' => $user->id, 'report_date' => '2026-07-20']);
        }
        foreach ($users->slice(3, 2) as $user) {
            WfhReport::factory()->pending()->create(['user_id' => $user->id, 'report_date' => '2026-07-17']);
        }
        // Jendela sebelumnya: 2 pada 07-08 + 2 pada 07-09 = 4
        foreach ($users->take(2) as $user) {
            WfhReport::factory()->approved()->create(['user_id' => $user->id, 'report_date' => '2026-07-08']);
        }
        foreach ($users->slice(2, 2) as $user) {
            WfhReport::factory()->approved()->create(['user_id' => $user->id, 'report_date' => '2026-07-09']);
        }

        Sanctum::actingAs($admin);

        // JSON encodes 25.0 as 25; the contract is a number, so compare as float.
        $this->assertSame(
            25.0,
            (float) $this->getJson('/api/admin/wfh/monitoring?date=2026-07-20')->assertOk()->json('data.trend_delta'),
        );
    }

    public function test_trend_delta_uses_daily_submission_measure_on_both_sides(): void
    {
        // Ship review #34 (code-reviewer Medium): the numerator summed daily
        // distinct users while the denominator counted distinct users across
        // the whole window — different measures, so a quiet previous week
        // could dominate a busy current week. Pin the same-measure contract:
        // a user who filed on two days counts twice on BOTH sides.
        Carbon::setTestNow(Carbon::parse('2026-07-20 10:00:00', 'Asia/Jakarta'));

        $field = Field::factory()->create();
        $team = Team::factory()->create(['field_id' => $field->id]);
        $admin = User::factory()->create(['team_id' => $team->id]);
        $admin->assignRole('admin');
        [$repeater, $once] = User::factory()->count(2)->create(['team_id' => $team->id])->values();

        // Current window: repeater files on two days (2 submissions) + once = 3.
        WfhReport::factory()->approved()->create(['user_id' => $repeater->id, 'report_date' => '2026-07-20']);
        WfhReport::factory()->approved()->create(['user_id' => $repeater->id, 'report_date' => '2026-07-16']);
        WfhReport::factory()->approved()->create(['user_id' => $once->id, 'report_date' => '2026-07-20']);

        // Previous window: repeater on two days = 2 submissions (a whole-window
        // distinct count would report 1 and yield +200% instead of +50%).
        WfhReport::factory()->approved()->create(['user_id' => $repeater->id, 'report_date' => '2026-07-08']);
        WfhReport::factory()->approved()->create(['user_id' => $repeater->id, 'report_date' => '2026-07-09']);

        Sanctum::actingAs($admin);

        $this->assertSame(
            50.0,
            (float) $this->getJson('/api/admin/wfh/monitoring?date=2026-07-20')->assertOk()->json('data.trend_delta'),
        );
    }

    public function test_teams_exclude_users_without_team_from_cards(): void
    {
        $field = Field::factory()->create();
        $team = Team::factory()->create(['field_id' => $field->id, 'name' => 'Tim A']);
        $admin = User::factory()->create(['team_id' => $team->id]);
        $admin->assignRole('admin');
        User::factory()->create(['team_id' => null]);

        Sanctum::actingAs($admin);

        $response = $this->getJson('/api/admin/wfh/monitoring')->assertOk();

        $this->assertCount(1, $response->json('data.teams'), 'User tanpa tim tidak dapat kartu sintetis');
        $this->assertSame(2, $response->json('data.stats.total_members'), 'Tetap terhitung di stats');
    }

    public function test_team_with_zero_active_members_has_no_card(): void
    {
        // Ship review #33 T7: teams with no active members are absent from
        // the aggregate (the roster group-by simply has no row) — pin the
        // "no zero cards" behaviour explicitly.
        $field = Field::factory()->create();
        $teamA = Team::factory()->create(['field_id' => $field->id, 'name' => 'Tim A']);
        Team::factory()->create(['field_id' => $field->id, 'name' => 'Tim B kosong']);
        $admin = User::factory()->create(['team_id' => $teamA->id]);
        $admin->assignRole('admin');

        Sanctum::actingAs($admin);

        $teams = collect($this->getJson('/api/admin/wfh/monitoring')->assertOk()->json('data.teams'));

        $this->assertSame(['Tim A'], $teams->pluck('name')->all());
        $this->assertNull($teams->firstWhere('name', 'Tim B kosong'));
    }

    public function test_user_with_attendance_is_excluded_from_not_checked_in(): void
    {
        // Ship review #34 C-2: no test ever created a WfhAttendance in this
        // suite, so the "user WITH attendance is excluded" branch of
        // stats.not_checked_in (a headline board stat) was unverified — a
        // regression counting every active user would have stayed green.
        $field = Field::factory()->create();
        $team = Team::factory()->create(['field_id' => $field->id]);
        $admin = User::factory()->create(['team_id' => $team->id]);
        $admin->assignRole('admin');
        $checkedIn = User::factory()->create(['team_id' => $team->id]);
        $absent = User::factory()->create(['team_id' => $team->id]);

        WfhAttendance::create([
            'user_id' => $checkedIn->id,
            'date' => now()->toDateString(),
            'session' => 'pagi',
            'photo_path' => "attendances/{$checkedIn->id}/pagi.jpg",
            'check_in_at' => now(),
        ]);

        Sanctum::actingAs($admin);

        $response = $this->getJson('/api/admin/wfh/monitoring')->assertOk();

        // Admin has no attendance either, so the count is admin + absent;
        // the checked-in user is the one the branch must drop. Ship review
        // #39 removed the roster, so the count is the remaining signal:
        // a regression counting every active user would answer 3 here.
        $this->assertSame(2, $response->json('data.stats.not_checked_in'));
    }

    public function test_kepala_bidang_sees_all_teams_of_their_field(): void
    {
        // Ship review #34 (test-engineer Medium): teams/stats content was
        // only ever asserted for admin. A kepala_bidang must see every team
        // of their field, not a single team.
        $field = Field::factory()->create();
        $teamA = Team::factory()->create(['field_id' => $field->id, 'name' => 'Tim A']);
        $teamB = Team::factory()->create(['field_id' => $field->id, 'name' => 'Tim B']);
        Team::factory()->create(['name' => 'Tim bidang lain']);
        $kb = User::factory()->create(['team_id' => $teamA->id]);
        $kb->assignRole('kepala_bidang');
        $field->update(['head_id' => $kb->id]);
        User::factory()->count(2)->create(['team_id' => $teamB->id]);

        Sanctum::actingAs($kb);

        $response = $this->getJson('/api/admin/wfh/monitoring')->assertOk();

        $names = collect($response->json('data.teams'))->pluck('name')->all();
        $this->assertSame(['Tim A', 'Tim B'], $names);
        $this->assertSame(3, $response->json('data.stats.total_members'), 'Admin + both Tim B members; Tim bidang lain excluded.');
    }

    public function test_explicit_team_visibility_matrix(): void
    {
        // Pin the board's explicit-team answers before the scope helper is
        // extracted (Wfh Monitoring UX plan Task 1): the detail endpoint
        // must reuse this exact rule, so the matrix is documented here
        // first and stays green through the refactor.
        $fieldA = Field::factory()->create(['name' => 'Bidang A']);
        $teamA1 = Team::factory()->create(['field_id' => $fieldA->id, 'name' => 'Tim A1']);
        $teamA2 = Team::factory()->create(['field_id' => $fieldA->id, 'name' => 'Tim A2']);
        $fieldB = Field::factory()->create(['name' => 'Bidang B']);
        $teamB1 = Team::factory()->create(['field_id' => $fieldB->id, 'name' => 'Tim B1']);

        $admin = User::factory()->create(['team_id' => $teamA1->id]);
        $admin->assignRole('admin');

        $kepalaBidang = User::factory()->create(['team_id' => $teamA1->id]);
        $kepalaBidang->assignRole('kepala_bidang');
        $fieldA->update(['head_id' => $kepalaBidang->id]);

        // Kepala tim leading TWO teams: only the FIRST led team (lowest id)
        // is in scope; the second answers the same 403 as a cross-field one.
        $kepalaTim = User::factory()->create(['team_id' => $teamA1->id]);
        $kepalaTim->assignRole('kepala_tim');
        $teamA1->update(['leader_id' => $kepalaTim->id]);
        $teamA2->update(['leader_id' => $kepalaTim->id]);

        // Plain staf holding the permission via direct grant: 403 for every
        // explicit id (own team included — the no-filter board is theirs).
        $staf = User::factory()->create(['team_id' => $teamA1->id]);
        $staf->assignRole('staf');
        $staf->givePermissionTo('wfh.monitoring.view');

        Sanctum::actingAs($admin);
        foreach ([$teamA1->id, $teamA2->id, $teamB1->id] as $teamId) {
            $this->getJson("/api/admin/wfh/monitoring?team_id={$teamId}")->assertOk();
        }
        $this->getJson('/api/admin/wfh/monitoring?team_id=999999')->assertOk();

        Sanctum::actingAs($kepalaBidang);
        $this->getJson("/api/admin/wfh/monitoring?team_id={$teamA1->id}")->assertOk();
        $this->getJson("/api/admin/wfh/monitoring?team_id={$teamA2->id}")->assertOk();
        $this->getJson("/api/admin/wfh/monitoring?team_id={$teamB1->id}")->assertForbidden();
        $this->getJson('/api/admin/wfh/monitoring?team_id=999999')->assertForbidden();

        Sanctum::actingAs($kepalaTim);
        $this->getJson("/api/admin/wfh/monitoring?team_id={$teamA1->id}")->assertOk();
        $this->getJson("/api/admin/wfh/monitoring?team_id={$teamA2->id}")->assertForbidden();
        $this->getJson("/api/admin/wfh/monitoring?team_id={$teamB1->id}")->assertForbidden();
        $this->getJson('/api/admin/wfh/monitoring?team_id=999999')->assertForbidden();

        Sanctum::actingAs($staf);
        $this->getJson("/api/admin/wfh/monitoring?team_id={$teamA1->id}")->assertForbidden();
        $this->getJson('/api/admin/wfh/monitoring?team_id=999999')->assertForbidden();
    }
}
