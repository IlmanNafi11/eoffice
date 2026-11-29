<?php

namespace Tests\Feature\Organization;

use App\Models\Field;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Ship review #28 F-02: expensive photo uploads must not drain the shared API
 * rate bucket; a dedicated per-user limiter protects other endpoints.
 */
class ProfilePhotoThrottleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        RateLimiter::clear('profile-photo-upload|1');
        $field = Field::create(['name' => 'Bidang Throttle']);
        $team = Team::create(['field_id' => $field->id, 'name' => 'Tim Throttle']);
        $user = User::factory()->create(['id' => 1, 'team_id' => $team->id]);
        Sanctum::actingAs($user);
    }

    public function test_upload_has_a_dedicated_rate_limiter(): void
    {
        $this->assertTrue(RateLimiter::limiter('profile-photo-upload') !== null);
    }
}
