<?php

namespace Tests\Unit\Support;

use App\Support\ProfilePhoto\ImageStructure;
use PHPUnit\Framework\TestCase;

/** Structural byte checks must reject truncated images before GD decodes them. */
class ImageStructureTest extends TestCase
{
    private static function jpegBytes(): string
    {
        $image = imagecreatetruecolor(2, 2);
        ob_start();
        imagejpeg($image);
        $bytes = (string) ob_get_clean();
        imagedestroy($image);

        return $bytes;
    }

    public function test_complete_png_jpeg_and_webp_pass(): void
    {
        $png = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFAAH/q842iQAAAABJRU5ErkJggg=='
        );

        $this->assertTrue(ImageStructure::isComplete($png));
        $this->assertTrue(ImageStructure::isComplete(self::jpegBytes()));
        $this->assertTrue(ImageStructure::isComplete(self::webpBytes()));
    }

    public function test_truncated_png_without_idat_is_rejected(): void
    {
        $bytes = "\x89PNG\r\n\x1a\n"
            .pack('N', 13).'IHDR'
            .pack('NNCCCCC', 2, 2, 8, 6, 0, 0, 0)
            .pack('N', 0);

        $this->assertFalse(ImageStructure::isComplete($bytes));
    }

    public function test_jpeg_with_truncated_sof_segment_is_rejected(): void
    {
        $bytes = "\xFF\xD8"
            .pack('n', 4).'JFIF'
            ."\xFF\xC0".pack('n', 17).pack('CnnC', 8, 2, 2, 3)
            ."\xFF\xD9";

        $this->assertFalse(@getimagesizefromstring($bytes));
        $this->assertFalse(ImageStructure::isComplete($bytes));
    }

    public function test_jpeg_without_eoi_is_rejected(): void
    {
        $jpeg = self::jpegBytes();

        $this->assertFalse(ImageStructure::isComplete(substr($jpeg, 0, -2)));
    }

    public function test_webp_with_wrong_declared_riff_size_is_rejected(): void
    {
        $bytes = self::webpBytes();
        $bytes[4] = "\xFF";

        $this->assertFalse(ImageStructure::isComplete($bytes));
    }

    public function test_riff_header_shorter_than_twelve_bytes_is_rejected(): void
    {
        $this->assertFalse(ImageStructure::isComplete('RIFF'.str_repeat("\x00", 4).'WEBP'));
    }

    private static function webpBytes(): string
    {
        $chunk = 'VP8 '.pack('V', 4).str_repeat("\x00", 4);

        return 'RIFF'.pack('V', strlen($chunk) + 4).'WEBP'.$chunk;
    }
}
