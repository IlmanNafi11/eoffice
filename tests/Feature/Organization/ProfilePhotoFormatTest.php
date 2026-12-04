<?php

namespace Tests\Feature\Organization;

use App\Models\Field;
use App\Models\Team;
use App\Models\User;
use App\Support\ProfilePhoto\ProfilePhotoPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Ship review #28: every advertised source format must survive the HTTP
 * upload path, not just the store helper unit test.
 */
class ProfilePhotoFormatTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $field = Field::create(['name' => 'Bidang Format']);
        $team = Team::create(['field_id' => $field->id, 'name' => 'Tim Format']);
        $user = User::factory()->create(['team_id' => $team->id]);
        Sanctum::actingAs($user);
        $this->user = $user;
    }

    private User $user;

    #[DataProvider('supportedFormats')]
    public function test_jpeg_and_webp_uploads_keep_source_format_and_return_the_route_url(
        string $extension,
        string $mime,
        callable $encoder,
    ): void {
        $gd = imagecreatetruecolor(400, 200);
        ob_start();
        $encoder($gd);
        $bytes = (string) ob_get_clean();
        imagedestroy($gd);

        $path = tempnam(sys_get_temp_dir(), 'photo-format');
        file_put_contents($path, $bytes);
        $file = new UploadedFile($path, 'foto.'.$extension, $mime, null, true);

        try {
            $response = $this->postJson('/api/profile/photo', ['photo' => $file]);
        } finally {
            @unlink($path);
        }

        $response->assertOk()->assertJsonPath(
            'data.photo_url',
            ProfilePhotoPath::urlFor($this->user->id, $this->user->fresh()->photo_path),
        );
        $stored = $this->user->fresh()->photo_path;
        $this->assertNotNull($stored);
        $this->assertStringEndsWith('.'.$extension, $stored);
        $info = getimagesizefromstring(Storage::disk('local')->get($stored));
        $this->assertSame($mime, $info['mime']);
        $this->assertLessThanOrEqual(256, max($info[0], $info[1]));
    }

    public static function supportedFormats(): array
    {
        return [
            'jpeg' => ['jpg', 'image/jpeg', fn ($gd) => imagejpeg($gd)],
            'webp' => ['webp', 'image/webp', fn ($gd) => imagewebp($gd)],
        ];
    }
}
