<?php

namespace Tests\Unit\Support;

use App\Support\ProfilePhoto\ProfilePhotoStore;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ProfilePhotoStoreTest extends TestCase
{
    public function test_store_downscales_landscape_jpeg_to_256_longest_side_and_keeps_format(): void
    {
        $file = $this->photo(800, 400, 'jpg');

        $path = ProfilePhotoStore::store($file, 42);

        $this->assertStringStartsWith('profile-photos/42-', $path);
        $this->assertStringEndsWith('.jpg', $path);

        $bytes = (string) Storage::disk('local')->get($path);
        $info = getimagesizefromstring($bytes);
        $this->assertIsArray($info);
        $this->assertSame('image/jpeg', $info['mime']);
        $this->assertLessThanOrEqual(256, max($info[0], $info[1]));
    }

    public function test_store_preserves_png_alpha(): void
    {
        $gd = imagecreatetruecolor(512, 512);
        imagealphablending($gd, false);
        imagesavealpha($gd, true);
        imagefill($gd, 0, 0, imagecolorallocatealpha($gd, 200, 50, 50, 127));
        ob_start();
        imagepng($gd);
        $bytes = (string) ob_get_clean();
        imagedestroy($gd);
        $file = UploadedFile::fake()->createWithContent('alpha.png', $bytes);

        $path = ProfilePhotoStore::store($file, 7);

        $this->assertStringEndsWith('.png', $path);
        $stored = imagecreatefrompng(Storage::disk('local')->path($path));
        $rgba = imagecolorsforindex($stored, imagecolorat($stored, 10, 10));
        $this->assertEqualsWithDelta(127, $rgba['alpha'], 3);
    }

    public function test_store_preserves_webp(): void
    {
        if (! function_exists('imagecreatefromwebp')) {
            $this->markTestSkipped('GD WebP is unavailable.');
        }

        $file = $this->photo(400, 400, 'webp');

        $path = ProfilePhotoStore::store($file, 3);

        $this->assertStringEndsWith('.webp', $path);
        $info = getimagesizefromstring((string) Storage::disk('local')->get($path));
        $this->assertIsArray($info);
        $this->assertSame('image/webp', $info['mime']);
    }

    public function test_store_rejects_forged_oversized_dimensions_without_writing_a_file(): void
    {
        $bytes = "\x89PNG\r\n\x1a\n"
            .pack('N', 13).'IHDR'
            .pack('N', 5000).pack('N', 5000)
            .chr(8).chr(2).chr(0).chr(0).chr(0)
            .pack('N', 0);
        $file = UploadedFile::fake()->createWithContent('foto.png', $bytes);

        try {
            ProfilePhotoStore::store($file, 9);
            $this->fail('Forged 5000x5000 header was accepted.');
        } catch (ValidationException $exception) {
            $this->assertSame('Gambar terlalu besar untuk diproses.', $exception->errors()['photo'][0]);
        }

        $this->assertSame([], Storage::disk('local')->allFiles('profile-photos'));
    }

    public function test_store_rejects_corrupt_bytes_without_writing_a_file(): void
    {
        $file = UploadedFile::fake()->createWithContent('foto.jpg', 'not an image');

        $this->expectException(ValidationException::class);

        try {
            ProfilePhotoStore::store($file, 9);
        } catch (ValidationException $e) {
            $this->assertSame('Format foto profil tidak didukung.', $e->errors()['photo'][0]);
            throw $e;
        }
    }

    public function test_store_rejects_truncated_header_before_gd_decode(): void
    {
        Storage::fake('local');
        $bytes = "\x89PNG\r\n\x1a\n"
            .pack('N', 13).'IHDR'
            .pack('NNCCCCC', 2, 2, 8, 6, 0, 0, 0)
            .pack('N', 0);
        $file = UploadedFile::fake()->createWithContent('truncated.png', $bytes);

        try {
            ProfilePhotoStore::store($file, 7);
            $this->fail('Truncated PNG must be rejected.');
        } catch (ValidationException $e) {
            $this->assertSame('Format foto profil tidak didukung.', $e->errors()['photo'][0]);
        }

        $this->assertSame([], Storage::disk('local')->files('profile-photos'));
    }

    public function test_store_keeps_small_images_at_original_size(): void
    {
        Storage::fake('local');
        $file = $this->photo(64, 32, 'png');

        $path = ProfilePhotoStore::store($file, 7);
        $info = getimagesizefromstring(Storage::disk('local')->get($path));

        $this->assertSame([64, 32], [$info[0], $info[1]]);
    }

    public function test_store_preserves_aspect_ratio_when_downscaling(): void
    {
        Storage::fake('local');
        $file = $this->photo(400, 200, 'jpg');

        $path = ProfilePhotoStore::store($file, 7);
        $info = getimagesizefromstring(Storage::disk('local')->get($path));

        $this->assertSame([256, 128], [$info[0], $info[1]]);
    }

    /**
     * `filesystems.disks.local.throw` is false, so a failed write returns
     * false instead of throwing. store() must refuse to return a path whose
     * bytes never landed — the exact bug ship review #47 closed — so this
     * regression test mocks the disk write to fail (ship review #48
     * gap-critical: the fix shipped without a test).
     */
    public function test_store_rejects_when_the_private_disk_write_fails(): void
    {
        Storage::shouldReceive('disk')->with('local')->andReturnSelf();
        Storage::shouldReceive('put')->andReturnFalse();

        $file = $this->photo(300, 200, 'jpg');

        try {
            ProfilePhotoStore::store($file, 7);
            $this->fail('A failed disk write must not return a pointer.');
        } catch (ValidationException $e) {
            $this->assertSame('Gagal menyimpan foto profil.', $e->errors()['photo'][0]);
        }
    }

    private function photo(int $width, int $height, string $extension): UploadedFile
    {
        $gd = imagecreatetruecolor($width, $height);
        imagefill($gd, 0, 0, imagecolorallocate($gd, 30, 90, 160));
        ob_start();
        match ($extension) {
            'webp' => imagewebp($gd, null, 88),
            default => imagejpeg($gd, null, 88),
        };
        $bytes = (string) ob_get_clean();
        imagedestroy($gd);

        return UploadedFile::fake()->createWithContent("foto.{$extension}", $bytes);
    }
}
