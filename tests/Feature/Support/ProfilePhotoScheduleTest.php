<?php

namespace Tests\Feature\Support;

use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

class ProfilePhotoScheduleTest extends TestCase
{
    public function test_prune_command_runs_daily(): void
    {
        $events = $this->app->make(Schedule::class)->events();

        $prune = array_values(array_filter(
            $events,
            fn ($event): bool => str_contains($event->command, 'profile-photos:prune'),
        ));

        $this->assertCount(1, $prune);
        $this->assertSame('0 0 * * *', $prune[0]->expression);
    }
}
