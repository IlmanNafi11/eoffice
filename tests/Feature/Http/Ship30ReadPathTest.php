<?php

namespace Tests\Feature\Http;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Ship review #30: read paths must obey the private photo directory scope. */
class Ship30ReadPathTest extends TestCase
{
    use RefreshDatabase;

    public function test_sibling_directory_photo_path_is_not_streamed(): void
    {
        $user = User::factory()->create();
        Storage::disk('local')->put('signatures/poc.png', 'signature-bytes');
        $user->update(['photo_path' => 'signatures/poc.png']);
        Sanctum::actingAs($user);

        $this->get('/api/profile-photos/'.$user->id)->assertNotFound();
    }

    public function test_symlink_to_sibling_directory_is_not_streamed(): void
    {
        $user = User::factory()->create();
        Storage::disk('local')->put('signatures/secret.png', 'signature-bytes');
        $photoPath = 'profile-photos/'.$user->id.'-sibling.png';
        $absolute = Storage::disk('local')->path($photoPath);
        if (! is_dir(dirname($absolute))) {
            mkdir(dirname($absolute), 0777, true);
        }
        @unlink($absolute);
        symlink('../signatures/secret.png', $absolute);
        $user->update(['photo_path' => $photoPath]);
        Sanctum::actingAs($user);

        try {
            $this->get('/api/profile-photos/'.$user->id)->assertNotFound();
        } finally {
            @unlink($absolute);
        }
    }

    public function test_stream_of_unsupported_image_bytes_fails_closed_to_octet_stream(): void
    {
        $user = User::factory()->create();
        $bytes = base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
        $path = 'profile-photos/'.$user->id.'-gif.png';
        Storage::disk('local')->put($path, $bytes);
        $user->update(['photo_path' => $path]);
        Sanctum::actingAs($user);

        $this->get('/api/profile-photos/'.$user->id)
            ->assertOk()
            ->assertHeader('Content-Type', 'application/octet-stream');
    }

    public function test_stream_content_type_follows_the_actual_bytes(): void
    {
        $user = User::factory()->create();
        // A PNG stored with a .jpg name must be served as PNG, not as JPEG.
        $bytes = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFAAH/q842iQAAAABJRU5ErkJggg=='
        );
        Storage::disk('local')->put('profile-photos/'.$user->id.'-mismatch.jpg', $bytes);
        $user->update(['photo_path' => 'profile-photos/'.$user->id.'-mismatch.jpg']);
        Sanctum::actingAs($user);

        $response = $this->get('/api/profile-photos/'.$user->id);

        $response->assertOk();
        $this->assertSame('image/png', $response->headers->get('Content-Type'));
    }
}
