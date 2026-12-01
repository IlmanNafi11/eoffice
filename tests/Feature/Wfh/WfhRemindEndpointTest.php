<?php

namespace Tests\Feature\Wfh;

use App\Domains\Wfh\Models\WfhReminderSend;
use App\Domains\Wfh\Models\WfhReport;
use App\Domains\Wfh\Repositories\WfhRepositoryInterface;
use App\Models\Field;
use App\Models\Team;
use App\Models\User;
use App\Notifications\WfhReminderNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WfhRemindEndpointTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('db:seed', ['--class' => 'RolePermissionSeeder']);

        // Freeze to Monday 10:00 WIB — a weekday, before the cron start time,
        // so every test proves the endpoint is independent of the cron window.
        Carbon::setTestNow(Carbon::parse('2026-11-30 10:00:00', 'Asia/Jakarta'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function actingAsAdmin(): User
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);

        return $admin;
    }

    public function test_remind_sends_mail_and_writes_audit_rows(): void
    {
        $admin = $this->actingAsAdmin();
        $first = User::factory()->create();
        $second = User::factory()->create();
        Notification::fake();

        $this->postJson('/api/admin/wfh/remind', ['user_ids' => [$first->id, $second->id]])
            ->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.sent', 2);

        Notification::assertSentTo($first, WfhReminderNotification::class);
        Notification::assertSentTo($second, WfhReminderNotification::class);

        $this->assertDatabaseCount('wfh_reminder_sends', 2);
        $this->assertDatabaseHas('wfh_reminder_sends', [
            'user_id' => $first->id,
            'report_date' => '2026-11-30',
            'sent_by' => $admin->id,
        ]);
        $this->assertDatabaseHas('wfh_reminder_sends', [
            'user_id' => $second->id,
            'report_date' => '2026-11-30',
            'sent_by' => $admin->id,
        ]);
    }

    public function test_remind_rejects_user_who_already_submitted(): void
    {
        $this->actingAsAdmin();
        $belumLapor = User::factory()->create();
        $submitted = User::factory()->create();
        WfhReport::factory()->pending()->create([
            'user_id' => $submitted->id,
            'report_date' => '2026-11-30',
        ]);
        Notification::fake();

        $this->postJson('/api/admin/wfh/remind', ['user_ids' => [$belumLapor->id, $submitted->id]])
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        // All-or-nothing: nobody gets mail, nothing is audited.
        Notification::assertNothingSent();
        $this->assertDatabaseCount('wfh_reminder_sends', 0);
    }

    public function test_remind_rejects_user_outside_actor_scope(): void
    {
        $fieldA = Field::factory()->create();
        $teamA = Team::factory()->create(['field_id' => $fieldA->id]);
        $kb = User::factory()->create(['team_id' => $teamA->id]);
        $kb->assignRole('kepala_bidang');
        $fieldA->update(['head_id' => $kb->id]);

        $fieldB = Field::factory()->create();
        $teamB = Team::factory()->create(['field_id' => $fieldB->id]);
        $target = User::factory()->create(['team_id' => $teamB->id]);

        Sanctum::actingAs($kb);
        Notification::fake();

        $this->postJson('/api/admin/wfh/remind', ['user_ids' => [$target->id]])
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        Notification::assertNothingSent();
        $this->assertDatabaseCount('wfh_reminder_sends', 0);
    }

    public function test_remind_rejects_inactive_user(): void
    {
        $this->actingAsAdmin();
        $inactive = User::factory()->create(['is_active' => false]);
        Notification::fake();

        $this->postJson('/api/admin/wfh/remind', ['user_ids' => [$inactive->id]])
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        Notification::assertNothingSent();
        $this->assertDatabaseCount('wfh_reminder_sends', 0);
    }

    public function test_remind_validates_payload(): void
    {
        $this->actingAsAdmin();
        Notification::fake();

        $this->postJson('/api/admin/wfh/remind', ['user_ids' => []])
            ->assertStatus(422);
        $this->postJson('/api/admin/wfh/remind', ['user_ids' => range(1, 101)])
            ->assertStatus(422);
        $this->postJson('/api/admin/wfh/remind', ['user_ids' => ['abc']])
            ->assertStatus(422);

        Notification::assertNothingSent();
    }

    public function test_remind_defaults_date_to_today(): void
    {
        $admin = $this->actingAsAdmin();
        $user = User::factory()->create();
        Notification::fake();

        $this->postJson('/api/admin/wfh/remind', ['user_ids' => [$user->id]])
            ->assertStatus(200)
            ->assertJsonPath('data.sent', 1);

        $this->assertDatabaseHas('wfh_reminder_sends', [
            'user_id' => $user->id,
            'report_date' => '2026-11-30',
            'sent_by' => $admin->id,
        ]);

        // Mail is reason-free: it names the report date, never attendance.
        Notification::assertSentTo($user, WfhReminderNotification::class,
            function (WfhReminderNotification $notification, array $channels) use ($user) {
                $body = $notification->toMail($user)->render();

                return str_contains($body, '30-11-2026')
                    && ! str_contains($body, 'absensi');
            });
    }

    public function test_remind_works_outside_cron_window(): void
    {
        // Sunday 08:00 — the cron would skip (non-allowed day, before start
        // time); the endpoint must not carry those guards.
        Carbon::setTestNow(Carbon::parse('2026-11-29 08:00:00', 'Asia/Jakarta'));

        $this->actingAsAdmin();
        $user = User::factory()->create();
        Notification::fake();

        $this->postJson('/api/admin/wfh/remind', ['user_ids' => [$user->id]])
            ->assertStatus(200)
            ->assertJsonPath('data.sent', 1);

        Notification::assertSentTo($user, WfhReminderNotification::class);
        $this->assertDatabaseHas('wfh_reminder_sends', [
            'user_id' => $user->id,
            'report_date' => '2026-11-29',
        ]);
    }

    public function test_remind_rejects_non_ymd_date_with_validation_error(): void
    {
        // Regression (ship closeout B1): `date` used to pass the loose `date`
        // rule, then the raw string hit a PostgreSQL date column via insert()
        // (bypasses casts) and raised a 500 instead of a 422.
        $this->actingAsAdmin();
        $user = User::factory()->create();
        Notification::fake();

        $this->postJson('/api/admin/wfh/remind', [
            'user_ids' => [$user->id],
            'date' => '30-11-2026',
        ])->assertStatus(422);

        Notification::assertNothingSent();
        $this->assertDatabaseCount('wfh_reminder_sends', 0);
    }

    public function test_remind_rejects_a_future_date(): void
    {
        // Ship review #39 (security Medium): the per-recipient cap is
        // (user_id, report_date)-scoped, so an unbounded `date` let a
        // privileged insider drip one reminder per distinct future date
        // into the same inbox forever. Today itself stays allowed.
        $this->actingAsAdmin();
        $user = User::factory()->create();
        Notification::fake();

        $this->postJson('/api/admin/wfh/remind', [
            'user_ids' => [$user->id],
            'date' => '2026-12-01',
        ])->assertStatus(422);

        Notification::assertNothingSent();
        $this->assertDatabaseCount('wfh_reminder_sends', 0);

        // Today (the frozen clock) is still accepted.
        $this->postJson('/api/admin/wfh/remind', [
            'user_ids' => [$user->id],
            'date' => '2026-11-30',
        ])->assertStatus(200)->assertJsonPath('data.sent', 1);
    }

    public function test_kepala_tim_cannot_remind_user_from_sibling_team(): void
    {
        // Regression (ship closeout B6): only the cross-field KB branch was
        // tested, so a regression confined to the team-scope branch shipped
        // green.
        $field = Field::factory()->create();
        $teamA = Team::factory()->create(['field_id' => $field->id]);
        $teamB = Team::factory()->create(['field_id' => $field->id]);
        $kt = User::factory()->create(['team_id' => $teamA->id]);
        $kt->assignRole('kepala_tim');
        $teamA->update(['leader_id' => $kt->id]);
        $sibling = User::factory()->create(['team_id' => $teamB->id]);

        Sanctum::actingAs($kt);
        Notification::fake();

        $this->postJson('/api/admin/wfh/remind', ['user_ids' => [$sibling->id]])
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        Notification::assertNothingSent();
        $this->assertDatabaseCount('wfh_reminder_sends', 0);
    }

    public function test_kepala_tim_can_remind_own_team_member(): void
    {
        $field = Field::factory()->create();
        $team = Team::factory()->create(['field_id' => $field->id]);
        $kt = User::factory()->create(['team_id' => $team->id]);
        $kt->assignRole('kepala_tim');
        $team->update(['leader_id' => $kt->id]);
        $member = User::factory()->create(['team_id' => $team->id]);

        Sanctum::actingAs($kt);
        Notification::fake();

        $this->postJson('/api/admin/wfh/remind', ['user_ids' => [$member->id]])
            ->assertStatus(200)
            ->assertJsonPath('data.sent', 1);

        Notification::assertSentTo($member, WfhReminderNotification::class);
    }

    public function test_out_of_scope_and_inactive_selection_is_one_uniform_refusal(): void
    {
        // Ship review #37: the old split (403 out-of-scope vs 422 inactive
        // vs 422 nonexistent) was a state oracle. Every rejected selection
        // now answers identically, whichever reason triggered it.
        $fieldA = Field::factory()->create();
        $teamA = Team::factory()->create(['field_id' => $fieldA->id]);
        $kb = User::factory()->create(['team_id' => $teamA->id]);
        $kb->assignRole('kepala_bidang');
        $fieldA->update(['head_id' => $kb->id]);

        $fieldB = Field::factory()->create();
        $teamB = Team::factory()->create(['field_id' => $fieldB->id]);
        $outside = User::factory()->create(['team_id' => $teamB->id]);
        $inactive = User::factory()->create(['team_id' => $teamA->id, 'is_active' => false]);

        Sanctum::actingAs($kb);
        Notification::fake();

        $this->postJson('/api/admin/wfh/remind', ['user_ids' => [$inactive->id, $outside->id]])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Beberapa pengguna tidak dapat diingatkan. Muat ulang papan monitoring.');

        Notification::assertNothingSent();
        $this->assertDatabaseCount('wfh_reminder_sends', 0);
    }

    public function test_inactive_and_submitted_selection_is_one_uniform_refusal(): void
    {
        $this->actingAsAdmin();
        $inactive = User::factory()->create(['is_active' => false]);
        $submitted = User::factory()->create();
        WfhReport::factory()->pending()->create([
            'user_id' => $submitted->id,
            'report_date' => '2026-11-30',
        ]);
        Notification::fake();

        $this->postJson('/api/admin/wfh/remind', ['user_ids' => [$submitted->id, $inactive->id]])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Beberapa pengguna tidak dapat diingatkan. Muat ulang papan monitoring.');

        Notification::assertNothingSent();
    }

    public function test_unknown_and_soft_deleted_ids_report_the_same_refusal_as_out_of_scope(): void
    {
        // Ship review #37 (security Low, user-id existence oracle): a
        // nonexistent/soft-deleted id and an existing out-of-scope id must be
        // indistinguishable — same status, same message.
        //
        // Ship review #39: the id must stay inside int4 — since `user_ids.*`
        // carries `max:2147483647`, a beyond-int4 value is rejected by
        // validation ("Data yang diberikan tidak valid.") before the oracle
        // check, which is a different (and desirable) answer.
        $this->actingAsAdmin();
        $gone = User::factory()->create();
        $gone->delete();
        Notification::fake();

        foreach ([2147483647, $gone->id] as $id) {
            $this->postJson('/api/admin/wfh/remind', ['user_ids' => [$id]])
                ->assertStatus(422)
                ->assertJsonPath('message', 'Beberapa pengguna tidak dapat diingatkan. Muat ulang papan monitoring.');
        }

        Notification::assertNothingSent();
        $this->assertDatabaseCount('wfh_reminder_sends', 0);
    }

    public function test_duplicate_user_ids_are_rejected_as_invalid(): void
    {
        // Ship review #34 (security Medium): `max:100` was validated before
        // the dedupe, so a caller could satisfy the documented bound with
        // duplicate entries. The contract now rejects duplicates outright
        // (`user_ids.* => distinct`) instead of silently deduping.
        $this->actingAsAdmin();
        $user = User::factory()->create();
        Notification::fake();

        $this->postJson('/api/admin/wfh/remind', ['user_ids' => [$user->id, $user->id]])
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        Notification::assertNothingSent();
        $this->assertDatabaseCount('wfh_reminder_sends', 0);
    }

    public function test_remind_requires_monitoring_view_permission(): void
    {
        // Ship closeout R4: the route middleware deny path had no test. A
        // staf (no `wfh.monitoring.view`) must be refused before any guard,
        // eligibility query, mail, or audit row.
        $team = Team::factory()->create();
        $staf = User::factory()->create(['team_id' => $team->id]);
        $staf->assignRole('staf');
        $target = User::factory()->create(['team_id' => $team->id]);
        Sanctum::actingAs($staf);
        Notification::fake();

        $this->postJson('/api/admin/wfh/remind', ['user_ids' => [$target->id]])
            ->assertStatus(403)
            ->assertJsonPath('success', false);

        Notification::assertNothingSent();
        $this->assertDatabaseCount('wfh_reminder_sends', 0);
    }

    public function test_dispatch_failure_after_commit_keeps_audit_rows(): void
    {
        // Ship review #34 (security Medium): dispatch now happens AFTER the
        // audit transaction commits, so a queue outage can no longer leave
        // orphaned queued mail without audit rows on non-database drivers.
        // The accepted trade-off is over-recording: rows stay, mail may not
        // go out. The actor still sees a generic 500.
        $this->actingAsAdmin();
        $user = User::factory()->create();
        Notification::fake();
        Notification::shouldReceive('send')
            ->once()
            ->andThrow(new \RuntimeException('queue unavailable'));

        $this->postJson('/api/admin/wfh/remind', ['user_ids' => [$user->id]])
            ->assertStatus(500)
            ->assertJsonPath('success', false)
            // Generic copy only: the queue's internal error must not leak
            // to the actor (ship review #33 T4).
            ->assertJsonPath('message', 'Pengingat gagal dikirim. Coba lagi nanti.');

        $this->assertDatabaseCount('wfh_reminder_sends', 1);
    }

    public function test_mid_batch_unique_conflict_skips_only_the_conflicting_row(): void
    {
        // Ship review #34 C-1: a concurrent actor passing the cap check
        // between the pluck and the insert makes insertOrIgnore skip the
        // conflicting row. The batch must degrade to the winners (audit +
        // mail for the non-conflicting recipient), never to a 500.
        //
        // Ship review #35: the conflicting rows are materialized FIRST —
        // they stand in for the concurrent winner that already committed —
        // so this test also fails any implementation that re-derives `sent`
        // from an existence query and re-mails the winner's recipients.
        $this->actingAsAdmin();
        $users = User::factory()->count(2)->create()->values();
        Notification::fake();

        $double = (new UniqueViolatingWfhRepository(app(WfhRepositoryInterface::class)))
            ->insertRowsKeptBy(fn (int $index): bool => $index === 0, materializeConflicts: true);
        $this->instance(WfhRepositoryInterface::class, $double);

        $this->postJson('/api/admin/wfh/remind', ['user_ids' => $users->pluck('id')->all()])
            ->assertStatus(200)
            ->assertJsonPath('data.sent', 1);

        Notification::assertSentTimes(WfhReminderNotification::class, 1);
        // Identity, not just the count (ship review #36): the kept row is
        // index 0 = the FIRST user, the materialized "winner" is the last.
        // An implementation that mails the wrong recipient while keeping
        // the count at 1 — or the old existence re-query that re-mailed
        // the winner's recipient — must fail here.
        Notification::assertSentTo($users->first(), WfhReminderNotification::class);
        Notification::assertNotSentTo($users->last(), WfhReminderNotification::class);
        $this->assertDatabaseCount('wfh_reminder_sends', 2);
        $this->assertDatabaseHas('wfh_reminder_sends', ['user_id' => $users->first()->id]);
    }

    public function test_all_rows_conflicting_answers_sent_zero(): void
    {
        // Every requested row loses the race: sent=0, no mail, no 500.
        $this->actingAsAdmin();
        $users = User::factory()->count(2)->create()->values();
        Notification::fake();

        // Ship review #39: `materializeConflicts: true` — without it the
        // double drops the rows without inserting, so an implementation
        // that derived `sent` from an existence re-query would also answer
        // 0 and pass. The conflicts must actually be in the table.
        $double = (new UniqueViolatingWfhRepository(app(WfhRepositoryInterface::class)))
            ->insertRowsKeptBy(fn (int $index): bool => false, materializeConflicts: true);
        $this->instance(WfhRepositoryInterface::class, $double);

        $this->postJson('/api/admin/wfh/remind', ['user_ids' => $users->pluck('id')->all()])
            ->assertStatus(200)
            ->assertJsonPath('data.sent', 0);

        Notification::assertNothingSent();
        // The loser never wrote a row of its own; the materialized winners'
        // rows are the only ones present (ship review #39).
        $this->assertDatabaseCount('wfh_reminder_sends', 2);
    }

    public function test_insert_or_ignore_returns_only_rows_this_call_inserted(): void
    {
        // Ship review #35 (test-engineer Gap-1): the contract that lets the
        // controller trust the insert is that ON CONFLICT DO NOTHING
        // RETURNING yields exactly the rows this call wrote — conflicts
        // return nothing and never throw. Pin the repository directly
        // against the real unique index so a driver change (e.g. an ORM
        // insertOrIgnore without RETURNING) fails here instead of leaking
        // into the sent set at runtime.
        $admin = $this->actingAsAdmin();
        $user = User::factory()->create();
        $now = now();
        $row = fn (): array => [
            'user_id' => $user->id,
            'report_date' => $now->toDateString(),
            'sent_by' => $admin->id,
            'sent_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        /** @var WfhRepositoryInterface $repo */
        $repo = app(WfhRepositoryInterface::class);

        $first = $repo->insertOrIgnoreReminderSends([$row()]);
        $this->assertSame([$user->id], $first);

        // Same (user_id, report_date) again: conflict → empty, no throw.
        $second = $repo->insertOrIgnoreReminderSends([$row()]);
        $this->assertSame([], $second);

        // Mixed batch: only the fresh row comes back.
        $other = User::factory()->create();
        $mixed = $repo->insertOrIgnoreReminderSends([
            ['user_id' => $user->id, 'report_date' => $now->toDateString(), 'sent_by' => $admin->id, 'sent_at' => $now, 'created_at' => $now, 'updated_at' => $now],
            ['user_id' => $other->id, 'report_date' => $now->toDateString(), 'sent_by' => $admin->id, 'sent_at' => $now, 'created_at' => $now, 'updated_at' => $now],
        ]);
        $this->assertSame([$other->id], $mixed);
    }

    public function test_explicit_date_drives_audit_and_email(): void
    {
        $this->actingAsAdmin();
        $user = User::factory()->create();
        Notification::fake();

        $this->postJson('/api/admin/wfh/remind', [
            'user_ids' => [$user->id],
            'date' => '2026-11-28',
        ])->assertStatus(200);

        $this->assertDatabaseHas('wfh_reminder_sends', [
            'user_id' => $user->id,
            'report_date' => '2026-11-28',
        ]);
        Notification::assertSentTo($user, WfhReminderNotification::class,
            function (WfhReminderNotification $notification, array $channels) use ($user) {
                return str_contains($notification->toMail($user)->render(), '28-11-2026');
            });
    }

    public function test_audit_row_records_sent_at(): void
    {
        $this->actingAsAdmin();
        $user = User::factory()->create();
        Notification::fake();

        $this->postJson('/api/admin/wfh/remind', ['user_ids' => [$user->id]])
            ->assertStatus(200);

        $row = WfhReminderSend::query()->sole();
        $this->assertSame('2026-11-30 10:00:00', $row->sent_at->toDateTimeString());
    }

    public function test_accepts_exactly_one_hundred_users(): void
    {
        $this->actingAsAdmin();
        $users = User::factory()->count(100)->create();
        Notification::fake();

        $this->postJson('/api/admin/wfh/remind', [
            'user_ids' => $users->pluck('id')->all(),
        ])->assertStatus(200)->assertJsonPath('data.sent', 100);

        $this->assertDatabaseCount('wfh_reminder_sends', 100);
    }

    public function test_remind_endpoint_is_rate_limited_per_actor(): void
    {
        // Ship closeout B5: the endpoint used to sit only in the shared
        // 60/min bucket, letting one actor queue up to 6,000 emails/minute.
        $this->actingAsAdmin();
        $user = User::factory()->create();
        Notification::fake();

        for ($i = 0; $i < 6; $i++) {
            // A fresh victim per call: the per-recipient cap would otherwise
            // return sent=0 before the rate limiter is ever reached.
            $user = User::factory()->create();
            $this->postJson('/api/admin/wfh/remind', ['user_ids' => [$user->id]])
                ->assertStatus(200);
        }

        $this->postJson('/api/admin/wfh/remind', ['user_ids' => [User::factory()->create()->id]])
            ->assertStatus(429);

        $this->assertSame(6, WfhReminderSend::query()->count());
    }

    public function test_rate_limit_buckets_are_per_actor(): void
    {
        // Ship review #34 (test-engineer Medium): only the single-actor cap
        // was proven. A regression to a global bucket would pass that test
        // yet let one actor starve every other actor. Two admins must get
        // independent 6/min buckets.
        $first = $this->actingAsAdmin();
        Notification::fake();

        for ($i = 0; $i < 6; $i++) {
            $this->postJson('/api/admin/wfh/remind', ['user_ids' => [User::factory()->create()->id]])
                ->assertStatus(200);
        }

        $this->postJson('/api/admin/wfh/remind', ['user_ids' => [User::factory()->create()->id]])
            ->assertStatus(429);

        // A different actor is unaffected by the first actor's exhausted bucket.
        $second = User::factory()->create();
        $second->assignRole('admin');
        Sanctum::actingAs($second);

        $this->postJson('/api/admin/wfh/remind', ['user_ids' => [User::factory()->create()->id]])
            ->assertStatus(200);

        $this->assertNotSame($first->id, $second->id);
    }

    public function test_remind_rejects_malformed_team_id_before_scope(): void
    {
        // Ship review #37 L-3: the trait's team_id rule is shared, but the
        // remind endpoint had no test of its own — a regression to a looser
        // rule would only fail the board tests. team_id is discarded by the
        // remind endpoint, so any value the rule accepts is dead input.
        $this->actingAsAdmin();
        Notification::fake();

        foreach ([0, -1, PHP_INT_MAX] as $teamId) {
            $this->postJson('/api/admin/wfh/remind', [
                'user_ids' => [User::factory()->create()->id],
                'team_id' => $teamId,
            ])->assertStatus(422)
                ->assertJsonValidationErrors('team_id');
        }
    }

    public function test_client_team_filter_is_ignored_by_remind(): void
    {
        // Ship review #34 (Low): remind resolves scope with teamFilter=false,
        // so a client-supplied team_id must neither widen nor narrow the
        // audience. A kepala_tim passing a sibling team's id still only
        // reaches their own team.
        $field = Field::factory()->create();
        $ownTeam = Team::factory()->create(['field_id' => $field->id]);
        $siblingTeam = Team::factory()->create(['field_id' => $field->id]);
        $kt = User::factory()->create(['team_id' => $ownTeam->id]);
        $kt->assignRole('kepala_tim');
        $ownMember = User::factory()->create(['team_id' => $ownTeam->id]);
        $siblingMember = User::factory()->create(['team_id' => $siblingTeam->id]);
        Sanctum::actingAs($kt);
        Notification::fake();

        $this->postJson('/api/admin/wfh/remind', [
            'user_ids' => [$ownMember->id],
            'team_id' => $siblingTeam->id,
        ])->assertStatus(200)->assertJsonPath('data.sent', 1);

        // Widening attempt via team_id must not reach the sibling team.
        $this->postJson('/api/admin/wfh/remind', [
            'user_ids' => [$siblingMember->id],
            'team_id' => $siblingTeam->id,
        ])->assertStatus(422);

        $this->assertDatabaseCount('wfh_reminder_sends', 1);
        $this->assertDatabaseHas('wfh_reminder_sends', ['user_id' => $ownMember->id]);
    }

    public function test_repeated_remind_of_same_user_sends_once(): void
    {
        // Per-recipient cap (ship review #33 H1): the per-actor rate limiter
        // bounds the actor's requests, not a victim's inbox — one audit row
        // per (user, date) means a superior cannot stack reminder emails on
        // the same person. The unique index is the concurrency backstop.
        $this->actingAsAdmin();
        $user = User::factory()->create();
        Notification::fake();

        $this->postJson('/api/admin/wfh/remind', ['user_ids' => [$user->id]])
            ->assertStatus(200)
            ->assertJsonPath('data.sent', 1);
        $this->postJson('/api/admin/wfh/remind', ['user_ids' => [$user->id]])
            ->assertStatus(200)
            ->assertJsonPath('data.sent', 0);

        Notification::assertSentTimes(WfhReminderNotification::class, 1);
        $this->assertDatabaseCount('wfh_reminder_sends', 1);
    }

    public function test_mixed_fresh_and_reminded_selection_sends_only_fresh(): void
    {
        $this->actingAsAdmin();
        $reminded = User::factory()->create();
        $fresh = User::factory()->create();
        Notification::fake();

        $this->postJson('/api/admin/wfh/remind', ['user_ids' => [$reminded->id]])
            ->assertStatus(200);

        $this->postJson('/api/admin/wfh/remind', ['user_ids' => [$reminded->id, $fresh->id]])
            ->assertStatus(200)
            ->assertJsonPath('data.sent', 1);

        Notification::assertSentTimes(WfhReminderNotification::class, 2);
        $this->assertDatabaseCount('wfh_reminder_sends', 2);
    }

    public function test_already_reminded_selection_answers_sent_zero(): void
    {
        $this->actingAsAdmin();
        $user = User::factory()->create();
        Notification::fake();

        $this->postJson('/api/admin/wfh/remind', ['user_ids' => [$user->id]])
            ->assertStatus(200);

        $this->postJson('/api/admin/wfh/remind', ['user_ids' => [$user->id]])
            ->assertStatus(200)
            ->assertJsonPath('data.sent', 0);

        Notification::assertSentTimes(WfhReminderNotification::class, 1);
    }

    public function test_teamless_permission_holder_is_denied_everywhere(): void
    {
        // Fail-closed (ship review #33 B1): a non-admin holder of
        // wfh.monitoring.view with no team and no field leadership must NOT
        // fall through to the admin org-wide scope. StoreUserRequest allows
        // team_id = null for any role, so this state is legitimately
        // persistable and previously granted org-wide read + remind.
        $outsider = User::factory()->create(['team_id' => null]);
        $outsider->assignRole('kepala_bidang');
        Sanctum::actingAs($outsider);

        $victim = User::factory()->create();
        Notification::fake();

        $this->getJson('/api/admin/wfh/monitoring')->assertStatus(403);
        $this->postJson('/api/admin/wfh/remind', ['user_ids' => [$victim->id]])
            ->assertStatus(403);

        Notification::assertNothingSent();
        $this->assertDatabaseCount('wfh_reminder_sends', 0);
    }

    public function test_unique_recipient_cap_index_exists_at_the_schema_level(): void
    {
        // Ship review #34 C-1: the previous "concurrency backstop" test fired
        // two SEQUENTIAL POSTs, so the application-level cap filter removed
        // the id before the insert and the unique index was never exercised —
        // deleting the index left every test green. Pin the schema directly.
        $indexes = collect(DB::select("select indexname from pg_indexes where tablename = 'wfh_reminder_sends'"))
            ->pluck('indexname')
            ->all();

        $this->assertContains(
            'wfh_reminder_sends_user_id_report_date_unique',
            $indexes,
            'The unique (user_id, report_date) index is the per-recipient concurrency backstop.',
        );
    }

    public function test_concurrent_double_submit_of_same_user_sends_once(): void
    {
        // Sequential double submit: the second request sees the cap row and
        // correctly reports sent=0 without re-mailing. The true concurrent
        // race is pinned by test_unique_violation_on_audit_insert_skips_the_loser
        // (insertOrIgnore path) plus the schema test above.
        $this->actingAsAdmin();
        $user = User::factory()->create();
        Notification::fake();

        $first = $this->postJson('/api/admin/wfh/remind', ['user_ids' => [$user->id]]);
        $second = $this->postJson('/api/admin/wfh/remind', ['user_ids' => [$user->id]]);

        $first->assertStatus(200)->assertJsonPath('data.sent', 1);
        // The loser of the race is silently skipped, not rejected: the batch
        // answer reflects only what was actually queued.
        $second->assertStatus(200)->assertJsonPath('data.sent', 0);

        Notification::assertSentTimes(WfhReminderNotification::class, 1);
        $this->assertDatabaseCount('wfh_reminder_sends', 1);
    }

    public function test_kepala_bidang_can_remind_member_in_own_field(): void
    {
        // Ship review #33 (test-engineer, Low): only the KB rejection and KT
        // success paths were covered; the KB success path was untested.
        $field = Field::factory()->create();
        $team = Team::factory()->create(['field_id' => $field->id]);
        $kb = User::factory()->create(['team_id' => $team->id]);
        $kb->assignRole('kepala_bidang');
        $field->update(['head_id' => $kb->id]);
        $member = User::factory()->create(['team_id' => $team->id]);

        Sanctum::actingAs($kb);
        Notification::fake();

        $this->postJson('/api/admin/wfh/remind', ['user_ids' => [$member->id]])
            ->assertStatus(200)
            ->assertJsonPath('data.sent', 1);

        Notification::assertSentTo($member, WfhReminderNotification::class);
    }
}
