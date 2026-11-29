<?php

namespace Tests\Feature\Http;

use App\Models\Field;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Ship review #30 regressions: client-safe error mapping and a dedicated
 * upload bucket. Every case must fail on a0db5a1 before the fix lands.
 */
class Ship30RegressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_generic_invalid_argument_exception_still_renders_500_without_internals(): void
    {
        Route::middleware('api')->prefix('api')->get('ship30/invalid-argument', function () {
            throw new \InvalidArgumentException('internal/path/secret and App\\Secret class');
        });

        $response = $this->getJson('/api/ship30/invalid-argument');

        $response->assertStatus(500)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Terjadi kesalahan pada server.');
        $this->assertStringNotContainsString('internal/path/secret', (string) $response->getContent());
        $this->assertStringNotContainsString('App\\Secret', (string) $response->getContent());
    }

    public function test_malformed_image_upload_is_field_scoped_and_writes_nothing(): void
    {
        $field = Field::create(['name' => 'Bidang Ship30']);
        $team = Team::create(['field_id' => $field->id, 'name' => 'Tim Ship30']);
        $user = User::factory()->create(['team_id' => $team->id]);
        Sanctum::actingAs($user);

        // Signature + IHDR with valid dimensions, no IDAT/IEND: getimagesize()
        // accepts it, GD cannot decode it. Must fail as a field error.
        $bytes = "\x89PNG\r\n\x1a\n"
            .pack('N', 13).'IHDR'
            .pack('NNCCCCC', 2, 2, 8, 6, 0, 0, 0)
            .pack('N', 0);
        $path = tempnam(sys_get_temp_dir(), 'ship30');
        file_put_contents($path, $bytes);
        $this->app->terminating(fn () => @unlink($path));

        $response = $this->postJson('/api/profile/photo', [
            'photo' => new UploadedFile($path, 'truncated.png', 'image/png', null, true),
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('photo');
        $this->assertNull($user->fresh()->photo_path);
        $this->assertSame([], Storage::disk('local')->files('profile-photos'));
    }

    public function test_upload_does_not_consume_the_shared_api_bucket(): void
    {
        $field = Field::create(['name' => 'Bidang Limiter']);
        $team = Team::create(['field_id' => $field->id, 'name' => 'Tim Limiter']);
        $user = User::factory()->create(['team_id' => $team->id]);
        Sanctum::actingAs($user);

        RateLimiter::clear('api|'.$user->id);
        RateLimiter::clear('profile-photo-upload|'.$user->id);

        foreach (range(1, 60) as $i) {
            $this->getJson('/api/profile')->assertOk();
        }

        $this->postJson('/api/profile/photo', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors('photo');
    }

    public function test_non_post_photo_requests_still_count_toward_the_shared_bucket(): void
    {
        $field = Field::create(['name' => 'Bidang Bucket']);
        $team = Team::create(['field_id' => $field->id, 'name' => 'Tim Bucket']);
        $user = User::factory()->create(['team_id' => $team->id]);
        Sanctum::actingAs($user);

        RateLimiter::clear('api|'.$user->id);
        foreach (range(1, 60) as $i) {
            $this->getJson('/api/profile')->assertOk();
        }

        $this->deleteJson('/api/profile/photo')->assertStatus(429);
    }
}
