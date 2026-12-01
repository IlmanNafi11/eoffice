<?php

namespace Tests\Feature\Wfh;

use App\Models\Setting;
use App\Notifications\WfhReminderNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class WfhReminderInfrastructureTest extends TestCase
{
    use RefreshDatabase;

    public function test_application_timezone_is_asia_jakarta(): void
    {
        $this->assertEquals('Asia/Jakarta', config('app.timezone'));
    }

    public function test_unique_dispatch_date_index_exists_at_the_schema_level(): void
    {
        // Ship review #38 (test-engineer Info): the claim is the single-flight
        // primitive per the docblock, but nothing pinned the unique index the
        // ON CONFLICT clause depends on. Dropping it would surface only as an
        // SQL error, not an assertion — the sibling reminder_sends table has
        // exactly this pin (WfhRemindEndpointTest).
        $indexes = collect(DB::select("select indexname from pg_indexes where tablename = 'wfh_reminder_dispatches'"))
            ->pluck('indexname')
            ->all();

        $this->assertContains(
            'wfh_reminder_dispatches_dispatch_date_unique',
            $indexes,
            'The unique (dispatch_date) index is the cron single-flight primitive.',
        );
    }

    public function test_reminder_notification_is_queued(): void
    {
        // Ship review #38 (security-auditor Low): the 15-minute stale-claim
        // bound assumes the command only ENQUEUES mail, never sends it
        // inline. If the notification silently stopped implementing
        // ShouldQueue, a real send could outlive the bound and be stolen by
        // the next tick. Pin the contract the bound is reasoned from.
        $this->assertTrue(
            is_subclass_of(WfhReminderNotification::class, ShouldQueue::class),
            'The cron dispatch must enqueue, not send inline — the stale-claim bound depends on it.',
        );
    }

    public function test_wfh_notify_start_time_setting_exists_with_default(): void
    {
        // Seed here (not in setUp) to assert the seeder output directly,
        // rather than depending on a broader setUp seeding policy.
        $this->artisan('db:seed', ['--class' => 'SettingsSeeder']);

        $this->assertEquals('15:00', Setting::get('wfh_notify_start_time'));
    }

    public function test_wfh_reminder_dispatches_table_exists(): void
    {
        $this->assertTrue(
            Schema::hasTable('wfh_reminder_dispatches')
        );
    }
}
