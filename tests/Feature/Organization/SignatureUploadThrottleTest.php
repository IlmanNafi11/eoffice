<?php

namespace Tests\Feature\Organization;

use App\Models\Field;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

    protected function setUp(): void
    {
        parent::setUp();
        RateLimiter::clear('profile-signature-upload|1');
        $field = Field::create(['name' => 'Bidang Throttle']);
        $team = Team::create(['field_id' => $field->id, 'name' => 'Tim Throttle']);
        $user = User::factory()->create(['id' => 1, 'team_id' => $team->id]);
        Sanctum::actingAs($user);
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

        $this->postJson('/api/profile/signature', [
            'signature' => UploadedFile::fake()->image('sig.png', 300, 100),
        ])->assertStatus(429);
    }

    public function test_upload_does_not_drain_the_shared_api_bucket(): void
    {
        // Fill the dedicated 10/min signature bucket, then prove the 11th
        // upload is throttled. Under the pre-change wiring — signature
        // uploads on the shared `api` bucket — the 11th upload would NOT be
        // throttled (only 11/60 hits), so this test fails there.
        for ($i = 0; $i < 10; $i++) {
            $res = $this->postJson('/api/profile/signature', [
                'signature' => UploadedFile::fake()->image('sig.png', 300, 100),
            ]);
            $this->assertNotSame(429, $res->status(), "upload {$i} must not be throttled");
        }

        $this->postJson('/api/profile/signature', [
            'signature' => UploadedFile::fake()->image('sig.png', 300, 100),
        ])->assertStatus(429);

        // A request to another endpoint must not see the shared 60/min bucket
        // drained by the uploads above.
        $this->getJson('/api/profile')->assertOk();
    }
}
