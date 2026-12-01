<?php

namespace Tests\Feature\Wfh;

use App\Console\Commands\SendWfhReminders;
use App\Domains\Wfh\Models\WfhAttendance;
use App\Domains\Wfh\Models\WfhReminderDispatch;
use App\Domains\Wfh\Models\WfhReport;
use App\Domains\Wfh\Repositories\WfhRepositoryInterface;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\WfhReminderNotification;
use Illuminate\Console\Command;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

class WfhReminderCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('db:seed', ['--class' => 'RolePermissionSeeder']);
        $this->artisan('db:seed', ['--class' => 'SettingsSeeder']);

        // Freeze to Monday 15:30 WIB — weekday, after default start_time (15:00)
        Carbon::setTestNow(Carbon::parse('2026-07-20 15:30:00', 'Asia/Jakarta'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_sends_notification_to_user_without_attendance_and_report(): void
    {
        Notification::fake();

        $userA = User::factory()->create(); // no attendance, no report
        $userB = User::factory()->create(); // has attendance and a DRAFT only
        WfhAttendance::create([
            'user_id' => $userB->id,
            'date' => now()->toDateString(),
            'session' => 'pagi',
            'photo_path' => 'test.jpg',
            'check_in_at' => now(),
        ]);
        WfhReport::factory()->status('draft')->create([
            'user_id' => $userB->id,
            'report_date' => now()->toDateString(),
        ]);

        $this->artisan('wfh:send-reminders');

        // Audience = "belum lapor" (no submitted report), attendance is
        // informational only — a draft never counts as a report.
        Notification::assertSentTo($userA, WfhReminderNotification::class);
        Notification::assertSentTo($userB, WfhReminderNotification::class);
    }

    public function test_stale_reclaim_is_one_conditional_update_on_the_previous_token(): void
    {
        // Ship review #39 (test-engineer Medium): the previous version of this
        // test called claimDispatchDate twice sequentially, which a
        // read-then-update refactor (exists() → update by dispatch_date)
        // passes too — the second call then reads the already-fresh
        // dispatched_at and backs off. It proved sequential-loser behaviour,
        // not the compare-and-swap. Pin the mechanism itself: the reclaim
        // must be ONE UPDATE whose WHERE carries the staleness predicate
        // (dispatched_at < staleBefore) and the lifecycle guards, so the
        // loser of a real race is rejected by the database re-evaluating
        // that predicate, not by a preceding read.
        Notification::fake();

        User::factory()->create();

        $staleAt = now()->subMinutes(30);
        WfhReminderDispatch::create([
            'dispatch_date' => now()->toDateString(),
            'dispatched_at' => $staleAt,
        ]);

        $repo = app(WfhRepositoryInterface::class);
        $date = now()->toDateString();
        $staleAfter = new \DateInterval('PT15M');

        $updates = [];
        DB::listen(function ($query) use (&$updates): void {
            if (str_starts_with(strtolower(ltrim($query->sql)), 'update')) {
                $updates[] = $query;
            }
        });

        $token = $repo->claimDispatchDate($date, now(), $staleAfter);
        $this->assertNotNull($token, 'The late run takes the stale claim over.');

        // The claim INSERT advanced the row, so the reclaim path ran exactly
        // once and it was a single UPDATE (no SELECT-then-UPDATE pair).
        $this->assertCount(1, $updates, 'The takeover must be one UPDATE.');

        $sql = strtolower($updates[0]->sql);
        $this->assertStringContainsString('"wfh_reminder_dispatches"', $sql);
        $this->assertStringContainsString('"dispatched_at" < ?', $sql);
        $this->assertStringContainsString('"completed_at" is null', $sql);
        $this->assertStringNotContainsString('select', $sql);

        // The staleness bound is bound (not interpolated) and equals
        // token − staleAfter.
        $staleBefore = now()->sub($staleAfter)->format('Y-m-d H:i:s');
        $this->assertContains(
            $staleBefore,
            array_map(fn ($binding) => (string) $binding, $updates[0]->bindings),
            'The CAS predicate must bind the staleness boundary.',
        );
    }

    public function test_claim_at_exactly_the_staleness_bound_is_not_stolen(): void
    {
        // Ship review #38 (test-engineer Low): the takeover uses a strict
        // `dispatched_at < staleBefore`. Flipping it to `<=` would steal a
        // claim at exactly the boundary. Pin the operator by seeding a claim
        // exactly 15 minutes old.
        $date = now()->toDateString();
        WfhReminderDispatch::create([
            'dispatch_date' => $date,
            'dispatched_at' => now()->subMinutes(15),
        ]);

        $repo = app(WfhRepositoryInterface::class);
        $this->assertNull(
            $repo->claimDispatchDate($date, now(), new \DateInterval('PT15M')),
            'A claim exactly at the staleness bound is still live (strict <).',
        );
    }

    public function test_cron_skips_user_with_submitted_report(): void
    {
        Notification::fake();

        $user = User::factory()->create();
        WfhReport::factory()->pending()->create([
            'user_id' => $user->id,
            'report_date' => now()->toDateString(),
        ]);

        $this->artisan('wfh:send-reminders');

        Notification::assertNotSentTo($user, WfhReminderNotification::class);
    }

    public function test_cron_skips_inactive_user(): void
    {
        Notification::fake();

        $inactive = User::factory()->create(['is_active' => false]);

        $this->artisan('wfh:send-reminders');

        Notification::assertNotSentTo($inactive, WfhReminderNotification::class);
    }

    public function test_skips_user_who_has_both_attendance_and_submitted_report(): void
    {
        Notification::fake();

        $user = User::factory()->create();
        WfhAttendance::create([
            'user_id' => $user->id,
            'date' => now()->toDateString(),
            'session' => 'pagi',
            'photo_path' => 'test.jpg',
            'check_in_at' => now(),
        ]);
        WfhReport::factory()->pending()->create([
            'user_id' => $user->id,
            'report_date' => now()->toDateString(),
        ]);

        $this->artisan('wfh:send-reminders');

        Notification::assertNotSentTo($user, WfhReminderNotification::class);
    }

    public function test_is_idempotent_same_day(): void
    {
        Notification::fake();

        User::factory()->create(); // no attendance, no report

        $this->artisan('wfh:send-reminders');
        $this->artisan('wfh:send-reminders');

        // Only one notification sent total across both runs
        Notification::assertSentTimes(WfhReminderNotification::class, 1);
    }

    public function test_concurrent_run_materialised_mid_handle_makes_this_run_skip(): void
    {
        // Ship review #37 H-1: a row seeded BEFORE handle() is seen by the
        // old exists()-based guard too, so it proves nothing about the
        // atomic claim. This double inserts the winner's claim DURING this
        // run's claim attempt, so the ON CONFLICT loser path is the only
        // way to a green result — reverting to exists()+create() fails it.
        Notification::fake();

        User::factory()->create(); // no attendance, no report

        // The console kernel instantiated the command during setUp()
        // (db:seed), so app()->instance() alone would not reach the
        // already-built instance. Build the command against the swapped
        // repository and run it through Symfony's Application instead.
        $real = app(WfhRepositoryInterface::class);
        app()->instance(
            WfhRepositoryInterface::class,
            (new UniqueViolatingWfhRepository($real))->loseClaimToConcurrentRun(),
        );

        $output = new BufferedOutput;
        $application = new Application;
        $application->setAutoExit(false);
        $command = new SendWfhReminders(app(WfhRepositoryInterface::class));
        $command->setLaravel($this->app);
        $application->add($command);
        $exitCode = $application->run(new ArrayInput(['command' => 'wfh:send-reminders']), $output);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertStringContainsString('Notifikasi sudah dikirim hari ini. Lewati.', $output->fetch());

        Notification::assertNothingSent();
        $this->assertDatabaseCount('wfh_reminder_dispatches', 1);
        $this->assertNull(
            WfhReminderDispatch::first()->completed_at,
            'The winner\'s claim must not be completed or released by the loser.',
        );
    }

    public function test_stale_claim_from_a_crashed_run_is_reclaimed_and_the_audience_reminded(): void
    {
        // Ship review #37 High: the claim is written before the send, so a
        // process killed between the two (OOM, kill -9, deploy restart)
        // leaves a claim behind with zero mail. Reverting to a "skip any
        // existing row" guard fails here: the day stays closed forever.
        Notification::fake();

        User::factory()->create(); // no attendance, no report

        WfhReminderDispatch::create([
            'dispatch_date' => now()->toDateString(),
            'dispatched_at' => now()->subMinutes(30), // older than the 15-minute bound
        ]);

        $this->artisan('wfh:send-reminders')->assertSuccessful();

        Notification::assertSentTimes(WfhReminderNotification::class, 1);
        $this->assertDatabaseCount('wfh_reminder_dispatches', 1);
        $this->assertSame(
            now()->toDateTimeString(),
            WfhReminderDispatch::first()->dispatched_at->toDateTimeString(),
            'The stale claim must be re-owned by this run (compare-and-swap on dispatched_at).',
        );
        $this->assertNotNull(WfhReminderDispatch::first()->completed_at);
    }

    public function test_fresh_in_flight_claim_is_not_stolen(): void
    {
        // The staleness takeover must never steal a live run's claim: a
        // duplicate reminder is the acceptable cost only for crashes, not
        // for ordinary runs inside the window.
        Notification::fake();

        User::factory()->create();

        $winnerAt = now()->subMinute()->startOfSecond();
        $winner = WfhReminderDispatch::create([
            'dispatch_date' => now()->toDateString(),
            'dispatched_at' => $winnerAt,
        ]);

        $this->artisan('wfh:send-reminders')
            ->expectsOutput('Notifikasi sudah dikirim hari ini. Lewati.')
            ->assertSuccessful();

        Notification::assertNothingSent();
        $this->assertSame(
            $winnerAt->toDateTimeString(),
            $winner->fresh()->dispatched_at->toDateTimeString(),
        );
        $this->assertNull($winner->fresh()->completed_at);
    }

    public function test_completed_day_is_never_reopened_even_when_it_looks_stale(): void
    {
        // `completed_at` is the difference between "a crashed claim" and
        // "the day is done": a completed row is never reclaimed, however old
        // its dispatched_at is.
        Notification::fake();

        User::factory()->create();

        $finishedAt = now()->subHours(2)->startOfSecond();
        WfhReminderDispatch::create([
            'dispatch_date' => now()->toDateString(),
            'dispatched_at' => $finishedAt,
            'completed_at' => $finishedAt->copy()->addMinute(),
        ]);

        $this->artisan('wfh:send-reminders')
            ->expectsOutput('Notifikasi sudah dikirim hari ini. Lewati.')
            ->assertSuccessful();

        Notification::assertNothingSent();
        $this->assertSame(
            $finishedAt->toDateTimeString(),
            WfhReminderDispatch::first()->dispatched_at->toDateTimeString(),
        );
    }

    public function test_release_and_complete_match_only_their_own_token(): void
    {
        // Ship review #37 M-1: release/complete are token-scoped deletes and
        // updates; a date-only release would let a loser delete a winner's
        // claim and re-mail the audience. Pin both halves directly.
        $repo = app(WfhRepositoryInterface::class);
        $date = now()->toDateString();
        $token = $repo->claimDispatchDate($date, now(), new \DateInterval('PT15M'));
        $this->assertNotNull($token);

        $repo->releaseDispatchClaim($date, '2000-01-01 00:00:00');
        $this->assertDatabaseCount('wfh_reminder_dispatches', 1);

        $repo->completeDispatch($date, '2000-01-01 00:00:00');
        $this->assertNull(WfhReminderDispatch::first()->completed_at);

        $repo->completeDispatch($date, $token);
        $this->assertNotNull(WfhReminderDispatch::first()->completed_at);

        $repo->releaseDispatchClaim($date, $token);
        $this->assertDatabaseCount('wfh_reminder_dispatches', 0);
    }

    public function test_skips_on_weekend(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-25 15:30:00', 'Asia/Jakarta')); // Saturday

        Notification::fake();

        User::factory()->create(); // no attendance, no report

        $this->artisan('wfh:send-reminders');

        Notification::assertNothingSent();
        $this->assertDatabaseCount('wfh_reminder_dispatches', 0);
    }

    public function test_empty_audience_rerun_still_sends_nothing(): void
    {
        // Ship review #37 L-4: "rerunning must never resend" needed a second
        // run — a report submitted after the first run must not re-open the
        // day, and the second run must not mail the newly-submitted user.
        Notification::fake();

        $user = User::factory()->create();
        WfhReport::factory()->approved()->create([
            'user_id' => $user->id,
            'report_date' => now()->toDateString(),
        ]);

        $this->artisan('wfh:send-reminders');
        $this->artisan('wfh:send-reminders');

        Notification::assertNothingSent();
        $this->assertDatabaseCount('wfh_reminder_dispatches', 1);
        // Ship review #38 (test-engineer Low): an empty audience must still
        // STAMP the day, not just leave the claim row — a regression that
        // skips completeDispatch on this path keeps the count green while
        // the day never closes (every later tick retries the whole claim).
        $this->assertNotNull(
            WfhReminderDispatch::first()->completed_at,
            'An empty audience closes the day via completeDispatch.',
        );
    }

    public function test_skips_if_before_start_time(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-20 14:30:00', 'Asia/Jakarta')); // Monday, before 15:00

        Notification::fake();

        User::factory()->create(); // no attendance, no report

        $this->artisan('wfh:send-reminders');

        Notification::assertNothingSent();
    }

    public function test_succeeds_when_no_users_need_notify(): void
    {
        Notification::fake();

        $user = User::factory()->create();
        WfhAttendance::create([
            'user_id' => $user->id,
            'date' => now()->toDateString(),
            'session' => 'pagi',
            'photo_path' => 'test.jpg',
            'check_in_at' => now(),
        ]);
        WfhReport::factory()->approved()->create([
            'user_id' => $user->id,
            'report_date' => now()->toDateString(),
        ]);

        $this->artisan('wfh:send-reminders');

        Notification::assertNothingSent();
    }

    public function test_empty_audience_records_guard_row(): void
    {
        // An empty run still closes the day: without the guard row the next
        // run would re-scan and (if a report was deleted meanwhile) resend.
        Notification::fake();

        $user = User::factory()->create();
        WfhReport::factory()->approved()->create([
            'user_id' => $user->id,
            'report_date' => now()->toDateString(),
        ]);

        $this->artisan('wfh:send-reminders');

        Notification::assertNothingSent();
        $this->assertDatabaseCount('wfh_reminder_dispatches', 1);
        $this->assertDatabaseHas('wfh_reminder_dispatches', [
            'dispatch_date' => now()->toDateString(),
        ]);
    }

    public function test_send_failure_leaves_no_guard_row(): void
    {
        // At-least-once semantics (ship review #33 H4): a failed dispatch
        // must not close the day, otherwise the audience never gets reminded.
        Notification::shouldReceive('send')->once()->andThrow(new \RuntimeException('mail down'));

        User::factory()->create();

        // The command surfaces the failure (no try/catch swallows it) and
        // must NOT write the idempotency guard row.
        $this->expectException(\RuntimeException::class);

        try {
            $this->artisan('wfh:send-reminders');
        } finally {
            $this->assertDatabaseCount('wfh_reminder_dispatches', 0);
        }
    }

    public function test_retry_after_failed_send_reminds_the_audience(): void
    {
        Notification::shouldReceive('send')->once()->andThrow(new \RuntimeException('mail down'));
        User::factory()->create();

        try {
            $this->artisan('wfh:send-reminders');
        } catch (\RuntimeException) {
            // expected: the run aborted before the guard row was written
        }

        \Mockery::close();
        Notification::fake();
        $this->artisan('wfh:send-reminders')->assertSuccessful();

        Notification::assertSentTimes(WfhReminderNotification::class, 1);
        $this->assertDatabaseCount('wfh_reminder_dispatches', 1);
    }

    public function test_custom_allowed_days_controls_weekday_skipping(): void
    {
        // Only the default weekend skip was covered; the configurable
        // setting must also gate a normal weekday (ship review #33 H4/T9).
        Carbon::setTestNow(Carbon::parse('2026-07-20 15:30:00', 'Asia/Jakarta')); // Monday
        Setting::set('wfh_allowed_days', [2, 3, 4, 5]); // exclude Monday
        Notification::fake();

        User::factory()->create();

        $this->artisan('wfh:send-reminders');

        Notification::assertNothingSent();
        $this->assertDatabaseCount('wfh_reminder_dispatches', 0);
    }

    public function test_notification_email_renders_recipient_name(): void
    {
        $user = User::factory()->create(['name' => 'Budi']);

        $notification = new WfhReminderNotification(
            currentTime: '15:30',
            currentDate: '20-07-2026',
        );

        $mail = $notification->toMail($user);

        $this->assertEquals('Pengingat WFH — Anda belum melaporkan kegiatan', $mail->subject);
        $this->assertStringContainsString('Budi', $mail->render());
        $this->assertStringContainsString('15:30', $mail->render());
        $this->assertStringContainsString('20-07-2026', $mail->render());
    }

    public function test_notification_email_renders_explicit_report_date(): void
    {
        // The endpoint passes the board date explicitly; the cron omits it
        // and falls back to currentDate (both paths now covered).
        $user = User::factory()->create(['name' => 'Sari']);

        $mail = (new WfhReminderNotification(
            currentTime: '10:00',
            currentDate: '30-11-2026',
            reportDate: '28-11-2026',
        ))->toMail($user);

        $rendered = $mail->render();
        $this->assertStringContainsString('Sari', $rendered);
        $this->assertStringContainsString('28-11-2026', $rendered);
        $this->assertStringNotContainsString('30-11-2026', $rendered);
    }
}
