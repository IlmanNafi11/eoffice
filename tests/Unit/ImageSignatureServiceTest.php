<?php

namespace Tests\Unit;

use App\Support\Signature\ImageSignatureService;
use App\Support\Signature\SignatureServiceInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ImageSignatureServiceTest extends TestCase
{
    private SignatureServiceInterface $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(ImageSignatureService::class);
        Storage::fake('local');
    }

    public function test_normalizes_and_stores_png_signature(): void
    {
        $file = UploadedFile::fake()->image('signature.png', 400, 150);

        $path = $this->service->normalize($file->getRealPath(), 1);

        $this->assertStringEndsWith('.png', $path);
        $this->assertStringStartsWith('signatures/1-', $path);

        Storage::disk('local')->assertExists($path);
    }

    public function test_normalization_resizes_large_image(): void
    {
        $file = UploadedFile::fake()->image('large-sig.png', 1200, 800);

        $path = $this->service->normalize($file->getRealPath(), 2);

        Storage::disk('local')->assertExists($path);

        // Verify dimensions
        $storedPath = Storage::disk('local')->path($path);
        [$width, $height] = getimagesize($storedPath);

        $this->assertLessThanOrEqual(300, $width, 'Width should be <= 300px');
    }

    public function test_returns_correct_relative_path(): void
    {
        $file = UploadedFile::fake()->image('sig.png', 300, 100);

        $path = $this->service->normalize($file->getRealPath(), 42);

        $this->assertStringStartsWith('signatures/42-', $path);
        $this->assertStringEndsWith('.png', $path);
    }

    public function test_can_resolve_from_interface_binding(): void
    {
        $resolved = app(SignatureServiceInterface::class);

        $this->assertInstanceOf(ImageSignatureService::class, $resolved);
    }

    public function test_trim_retains_an_isolated_off_grid_ink_dot(): void
    {
        // (101,101) is deliberately off the 4-px sampling grid. The full
        // resolution scan crops to the dot, so the 1200x400 canvas shrinks to
        // roughly 11x11 before scale(); a coarse scan that finds no ink leaves
        // the canvas intact and yields a 300x100 image instead.
        $file = UploadedFile::fake()->image('off-grid.png', 1200, 400);
        $gd = imagecreatetruecolor(1200, 400);
        imagefill($gd, 0, 0, imagecolorallocate($gd, 255, 255, 255));
        imagesetpixel($gd, 101, 101, imagecolorallocate($gd, 0, 0, 0));
        imagepng($gd, $file->getRealPath());
        imagedestroy($gd);

        $path = $this->service->normalize($file->getRealPath(), 7);
        $saved = imagecreatefrompng(Storage::disk('local')->path($path));

        $this->assertLessThanOrEqual(150, imagesx($saved));
    }

    public function test_trim_handles_large_image_without_error(): void
    {
        $file = UploadedFile::fake()->image('big.png', 2000, 2000);

        $path = $this->service->normalize($file->getRealPath(), 8);

        $this->assertStringStartsWith('signatures/8-', $path);
        Storage::disk('local')->assertExists($path);
    }

    public function test_rejects_a_truncated_png_with_422_before_decode(): void
    {
        // Header-only valid, byte stream truncated: getimagesize() passes,
        // ImageStructure::isComplete() must refuse it before Intervention
        // decodes (ship review #41: the photo path had this guard, the
        // signature path did not, leaving a 500 + CPU amplification loop).
        $file = UploadedFile::fake()->create('truncated.png', 1, 'image/png');
        $bytes = "\x89PNG\r\n\x1a\n"
            .pack('N', 13).'IHDR'
            .pack('NNCCCCC', 2, 2, 8, 6, 0, 0, 0)
            .pack('N', 0);
        file_put_contents($file->getRealPath(), $bytes);

        try {
            $this->service->normalize($file->getRealPath(), 9);
            $this->fail('A truncated PNG must be rejected.');
        } catch (ValidationException $e) {
            $this->assertSame(['Format tanda tangan tidak didukung.'], $e->errors()['signature']);
        }

        $this->assertSame([], Storage::disk('local')->files('signatures'));
    }

    public function test_rejects_a_corrupt_zlib_png_at_decode_with_422(): void
    {
        // The only fixture class that reaches Intervention: getimagesize()
        // reads the header, ImageStructure::isComplete() ignores CRCs and
        // accepts a full IHDR+IDAT+IEND walk, yet the IDAT payload is not
        // valid zlib so GD cannot decode it. If the residual DecoderException
        // mapping ever regresses (wrong class, rethrow), malformed uploads
        // that pass the structural checks would 500 again — the CPU
        // amplification loop ship review #41 closed (ship review #43 R1).
        $chunk = fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data."\0\0\0\0";
        $file = UploadedFile::fake()->create('corrupt-zlib.png', 1, 'image/png');
        file_put_contents($file->getRealPath(), "\x89PNG\r\n\x1a\n"
            .$chunk('IHDR', pack('NNCCCCC', 2, 2, 8, 6, 0, 0, 0))
            .$chunk('IDAT', 'garbage-not-zlib')
            .$chunk('IEND', ''));

        try {
            $this->service->normalize($file->getRealPath(), 10);
            $this->fail('A corrupt-zlib PNG must be rejected at decode.');
        } catch (ValidationException $e) {
            $this->assertSame(['Format tanda tangan tidak didukung.'], $e->errors()['signature']);
        }

        $this->assertSame([], Storage::disk('local')->files('signatures'));
    }

    public function test_normalizes_a_valid_jpeg_signature(): void
    {
        // Ship review #43 R2: JPEG is an accepted rule (mimes:png,jpg,jpeg)
        // and must survive the full pipeline — structural check, decode,
        // trim, scale — not just PNG.
        $file = UploadedFile::fake()->image('sig.jpg', 400, 150);

        $path = $this->service->normalize($file->getRealPath(), 11);

        $this->assertStringStartsWith('signatures/11-', $path);
        Storage::disk('local')->assertExists($path);
        [$width, $height] = getimagesize(Storage::disk('local')->path($path));
        $this->assertLessThanOrEqual(300, $width);
        $this->assertLessThanOrEqual(100, $height);
    }

    public function test_rejects_a_truncated_jpeg_with_422_before_decode(): void
    {
        // Valid SOI + SOF header (getimagesize() passes) but no EOI:
        // ImageStructure::jpegComplete() must refuse it before Intervention
        // decodes, same guard the PNG path is pinned by.
        $file = UploadedFile::fake()->create('truncated.jpg', 1, 'image/jpeg');
        $bytes = "\xFF\xD8"
            ."\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00"
            ."\xFF\xC0\x00\x11\x08".pack('nn', 2, 2)."\x03"
            .'JFIF-syntax-broken-truncated-stream-without-eoi-marker';
        file_put_contents($file->getRealPath(), $bytes);

        try {
            $this->service->normalize($file->getRealPath(), 12);
            $this->fail('A truncated JPEG must be rejected.');
        } catch (ValidationException $e) {
            $this->assertSame(['Format tanda tangan tidak didukung.'], $e->errors()['signature']);
        }

        $this->assertSame([], Storage::disk('local')->files('signatures'));
    }
}
