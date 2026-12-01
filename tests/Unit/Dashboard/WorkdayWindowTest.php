<?php

namespace Tests\Unit\Dashboard;

use App\Domains\Dashboard\Services\WorkdayWindow;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class WorkdayWindowTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_ending_at_returns_the_requested_number_of_workdays_in_ascending_order(): void
    {
        // Monday 2026-07-20 with the default Mon–Fri setting.
        Carbon::setTestNow(Carbon::parse('2026-07-20 10:00:00', 'Asia/Jakarta'));
        Setting::set('wfh_allowed_days', [1, 2, 3, 4, 5]);

        $dates = WorkdayWindow::endingAt('2026-07-20', 7);

        $this->assertCount(7, $dates);
        $this->assertSame('2026-07-10', $dates[0]);
        $this->assertSame('2026-07-20', $dates[6]);
        // Weekends are excluded, not just shifted.
        $this->assertNotContains('2026-07-11', $dates);
        $this->assertNotContains('2026-07-12', $dates);
    }

    public function test_ending_at_clamps_to_the_most_recent_workday_before_a_non_workday(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-20 10:00:00', 'Asia/Jakarta'));
        Setting::set('wfh_allowed_days', [1, 2, 3, 4, 5]);

        // Saturday 2026-07-18 → window ends on Friday 2026-07-17.
        $dates = WorkdayWindow::endingAt('2026-07-18', 7);

        $this->assertSame('2026-07-17', $dates[6]);
        $this->assertCount(7, $dates);
    }

    public function test_ending_at_is_fail_closed_for_an_empty_setting(): void
    {
        // Ship review #39 (test-engineer Low): the `$count < 1` and empty
        // setting branches had no unit test — only API-level coverage.
        Setting::set('wfh_allowed_days', []);

        $this->assertSame([], WorkdayWindow::endingAt('2026-07-20', 7));
    }

    public function test_ending_at_rejects_a_non_positive_count(): void
    {
        Setting::set('wfh_allowed_days', [1, 2, 3, 4, 5]);

        $this->assertSame([], WorkdayWindow::endingAt('2026-07-20', 0));
        $this->assertSame([], WorkdayWindow::endingAt('2026-07-20', -1));
    }
}
