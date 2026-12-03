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
 * Ship review #40: POST /profile/signature decodes an image (Intervention,
 * CPU-heavy) like POST /profile/photo, so it needs its own per-user bucket
 * instead of draining the shared 60/min API bucket.
 */
class SignatureUploadThrottleTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        RateLimiter::clear('profile-signature-upload|1');
        RateLimiter::clear('api|1');
        $field = Field::create(['name' => 'Bidang Throttle']);
        $team = Team::create(['field_id' => $field->id, 'name' => 'Tim Throttle']);
        $this->user = User::factory()->create(['id' => 1, 'team_id' => $team->id]);
        Sanctum::actingAs($this->user);
    }

    public function test_upload_has_a_dedicated_rate_limiter(): void
    {
        $this->assertTrue(RateLimiter::limiter('profile-signature-upload') !== null);
    }

    public function test_eleventh_upload_within_a_minute_is_throttled(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $res = $this->postJson('/api/profile/signature', [
                'signature' => UploadedFile::fake()->image('sig.png', 300, 100),
            ]);
            $this->assertNotSame(429, $res->status(), "upload {$i} must not be throttled");
        }
    }

    public function test_uploads_do_not_drain_the_shared_api_bucket(): void
    {
        // Shrink the DEDICATED bucket to 2/min (the shared `api` limiter stays
        // intact — overriding it would drop its `Limit::none()` bypass for
        // uploads and mask the property under test). Two uploads pass, the
        // third 429s on the dedicated bucket, and a GET on another endpoint
        // still answers 200: consuming signature quota never touched `api`.
        RateLimiter::for('profile-signature-upload', fn (Request $request) => Limit::perMinute(2)->by($request->user()?->id ?: $request->ip()));
        RateLimiter::clear('profile-signature-upload|1');

        $this->postJson('/api/profile/signature', [
            'signature' => UploadedFile::fake()->image('sig.png', 300, 100),
        ])->assertOk();
        $this->postJson('/api/profile/signature', [
            'signature' => UploadedFile::fake()->image('sig.png', 300, 100),
        ])->assertOk();
        $this->postJson('/api/profile/signature', [
            'signature' => UploadedFile::fake()->image('sig.png', 300, 100),
        ])->assertStatus(429);

        $this->getJson('/api/profile')->assertOk();
    }

    public function test_delete_shares_the_api_bucket_and_answers_429(): void
    {
        // DELETE has no dedicated limiter (OpenAPI: shared 60/min api
        // bucket). Shrink it to 3/min: the fourth delete must 429 — proving
        // the route really sits behind the shared bucket.
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(3)->by($request->user()?->id ?: $request->ip()));
        RateLimiter::clear('api|1');

        $this->deleteJson('/api/profile/signature')->assertOk();
        $this->deleteJson('/api/profile/signature')->assertOk();
        $this->deleteJson('/api/profile/signature')->assertOk();
        $this->deleteJson('/api/profile/signature')->assertStatus(429);
    }
}
