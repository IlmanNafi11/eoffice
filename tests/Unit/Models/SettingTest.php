<?php

namespace Tests\Unit\Models;

use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SettingTest extends TestCase
{
    use RefreshDatabase;

    public function test_set_updates_the_value_and_the_static_cache_is_rebuilt(): void
    {
        // Ship review #39 (test-engineer Info): TestCase::setUp flushes the
        // static cache per test; pin the contract it relies on — set() must
        // be visible to get() within the same process immediately.
        Setting::set('wfh_allowed_days', [1, 2, 3, 4, 5]);

        $this->assertSame([1, 2, 3, 4, 5], Setting::get('wfh_allowed_days'));
    }

    public function test_flush_cache_forces_a_db_read_so_a_rolled_back_value_never_leaks(): void
    {
        Setting::set('wfh_allowed_days', [1, 2, 3, 4, 5]);
        $this->assertSame([1, 2, 3, 4, 5], Setting::get('wfh_allowed_days'));

        // Simulate the leak the flush prevents: the row is deleted while the
        // static memo still holds the old value.
        Setting::query()->where('key', 'wfh_allowed_days')->delete();
        $this->assertSame([1, 2, 3, 4, 5], Setting::get('wfh_allowed_days'));

        Setting::flushCache();

        $this->assertNull(Setting::get('wfh_allowed_days'));
    }
}
