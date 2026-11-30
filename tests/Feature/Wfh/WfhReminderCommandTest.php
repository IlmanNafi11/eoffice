<?php

namespace Tests\Feature\Wfh;

use App\Domains\Wfh\Models\WfhAttendance;
use App\Domains\Wfh\Models\WfhReminderDispatch;
use App\Domains\Wfh\Models\WfhReport;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\WfhReminderNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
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

    public function test_skips_audience_when_another_run_holds_the_claim(): void
    {
        // Ship review #36 (test-engineer gap): the single-flight path had no
        // coverage. A concurrent run owns the dispatch slot before this one
        // starts, so this run must insert nothing, mail nobody, and leave
        // the winner's claim row untouched (the release token is the
        // winner's `dispatched_at`, not this run's).
        Notification::fake();

        User::factory()->create(); // no attendance, no report

        $winnerAt = now()->subMinute()->startOfSecond();
        $winner = WfhReminderDispatch::create([
            'dispatch_date' => now()->toDateString(),
            'dispatched_at' => $winnerAt,
        ]);

        $this->artisan('wfh:send-reminders')
            ->expectsOutput('Notifikasi sudah dikirim hari ini. Lewati.')
            ->assertSuccessful();

        Notification::assertNothingSent();
        $this->assertDatabaseCount('wfh_reminder_dispatches', 1);
        $this->assertSame(
            $winnerAt->toDateTimeString(),
            $winner->fresh()->dispatched_at->toDateTimeString(),
        );
    }

    public function test_skips_on_weekend(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-25 15:30:00', 'Asia/Jakarta')); // Saturday

        Notification::fake();

        User::factory()->create(); // no attendance, no report

        $this->artisan('wfh:send-reminders');

        Notification::assertNothingSent();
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
