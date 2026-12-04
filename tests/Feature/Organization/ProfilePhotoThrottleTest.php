<?php

namespace Tests\Feature\Organization;

use App\Models\Field;
use App\Models\Team;
use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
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

    public function test_the_tenth_upload_passes_and_the_eleventh_is_throttled(): void
    {
        // The dedicated bucket is 10/min: pin BOTH bounds, not only the
        // lower one — a regression to a stricter (or looser) bucket must
        // fail too (ship review #44: the existence-only limiter test could
        // not catch a wrong limit).
        for ($i = 0; $i < 10; $i++) {
            $res = $this->postJson('/api/profile/photo', [
                'photo' => UploadedFile::fake()->image('foto.png', 300, 100),
            ]);
            $this->assertNotSame(429, $res->status(), "upload {$i} must not be throttled");
        }

        $this->postJson('/api/profile/photo', [
            'photo' => UploadedFile::fake()->image('foto.png', 300, 100),
        ])->assertStatus(429);
    }

    public function test_uploads_do_not_drain_the_shared_api_bucket(): void
    {
        // The photo bucket is dedicated: hammering it must leave the shared
        // 60/min `api` bucket intact for this user (Limit::none() on the
        // shared bucket for POST photo — removing it from
        // RouteServiceProvider makes the final GET 429).
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/profile/photo', [
                'photo' => UploadedFile::fake()->image('foto.png', 300, 100),
            ]);
        }

        $this->getJson('/api/profile')->assertOk();
    }

    public function test_delete_shares_the_api_bucket_and_answers_429(): void
    {
        // DELETE /profile/photo has no dedicated limiter (OpenAPI: shared
        // 60/min api bucket), same as its signature twin. Shrink it to
        // 3/min: the fourth delete must 429 — proving the route really
        // sits behind the shared bucket (ship review #46 M2).
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(3)->by($request->user()?->id ?: $request->ip()));
        RateLimiter::clear('api|1');

        $this->deleteJson('/api/profile/photo')->assertOk();
        $this->deleteJson('/api/profile/photo')->assertOk();
        $this->deleteJson('/api/profile/photo')->assertOk();
        $this->deleteJson('/api/profile/photo')->assertStatus(429);
    }
}
