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

    public function test_the_tenth_upload_passes_and_the_eleventh_is_throttled(): void
    {
        // The dedicated bucket is 10/min: pin BOTH bounds, not only the
        // lower one — a regression to a stricter bucket must fail too.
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

    public function test_uploads_do_not_drain_the_shared_api_bucket(): void
    {
        // Shrink the DEDICATED bucket to 2/min and pin the api-bypass from
        // the OTHER side (ship review #43 R2): drain the shared `api` bucket
        // with 60 GETs first, then upload — the dedicated limiter must still
        // admit the upload (Limit::none() on the shared bucket for POST
        // signature). Deleting the bypass from RouteServiceProvider makes
        // this exact upload 429, so the property is now testable. The GET
        // after a 429 upload would 429 too, so only run it in the passing
        // variant below.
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

    public function test_an_upload_admitted_by_the_bypass_when_the_api_bucket_is_drained(): void
    {
        // Ship review #43 R2: the dedicated bucket must admit an upload even
        // when the shared `api` bucket is exhausted — that is what
        // `Limit::none()` buys. Drain `api` with 60 GETs, keep the dedicated
        // bucket at its real 10/min: the upload must pass. Remove the
        // bypass and this upload 429s.
        RateLimiter::clear('api|1');
        foreach (range(1, 60) as $i) {
            $this->getJson('/api/profile')->assertOk();
        }

        $this->postJson('/api/profile/signature', [
            'signature' => UploadedFile::fake()->image('sig.png', 300, 100),
        ])->assertOk();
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
