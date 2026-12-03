<?php

namespace App\Support\Signature;

use App\Support\Pdf\PdfImage;
use App\Support\ProfilePhoto\ImageStructure;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Intervention\Image\Exceptions\DecoderException;
use Intervention\Image\Laravel\Facades\Image;

class ImageSignatureService implements SignatureServiceInterface
{
    private const MAX_WIDTH = 300;

    private const MAX_HEIGHT = 100;

    public function normalize(string $sourcePath, int $userId): string
    {
        // Same guard order as ProfilePhotoStore: dimension header first
        // (pixel bombs refused before any bitmap allocation), then the cheap
        // structural check so a truncated stream never reaches the decoder,
        // then decode with residual failures mapped to 422 instead of a 500
        // (ship review #41: the photo path had these guards, this one did
        // not, leaving an authenticated attacker a cheap CPU-amplification
        // loop through repeated malformed uploads).
        $info = @getimagesize($sourcePath);

        if (
            ! is_array($info)
            || ! isset($info[0], $info[1], $info['mime'])
            || ! is_int($info[0]) || ! is_int($info[1])
            || $info[0] < 1 || $info[1] < 1
        ) {
            $this->reject('Format tanda tangan tidak didukung.');
        }

        if (($info[0] * $info[1]) > PdfImage::maxDecodedPixels()) {
            $this->reject('Gambar terlalu besar untuk diproses.');
        }

        if (! ImageStructure::isComplete((string) file_get_contents($sourcePath))) {
            $this->reject('Format tanda tangan tidak didukung.');
        }

        try {
            $image = Image::decode($sourcePath);
        } catch (DecoderException) {
            $this->reject('Format tanda tangan tidak didukung.');
        }

        $this->trimWhitespace($image);

        $image->scale(width: self::MAX_WIDTH, height: self::MAX_HEIGHT);

        // Unique per upload: the delete endpoint can then never erase bytes
        // written by a later upload, since the names differ. Random, not
        // time-derived (`uniqid()`), so safety does not lean on microsecond
        // uniqueness — same scheme as ProfilePhotoStore (ship review #41).
        $relativePath = "signatures/{$userId}-".Str::random(12).'.png';
        Storage::disk('local')->makeDirectory('signatures');
        $fullPath = Storage::disk('local')->path($relativePath);

        $image->save($fullPath);

        return $relativePath;
    }

    /**
     * Crop image in-place to remove excessive whitespace.
     * Uses brightness threshold to detect content boundaries.
     */
    private function trimWhitespace($image): void
    {
        $gd = $image->core()->native();

        $width = imagesx($gd);
        $height = imagesy($gd);

        $threshold = 240;
        $top = $bottom = $left = $right = null;

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $rgb = imagecolorat($gd, $x, $y);
                $r = ($rgb >> 16) & 0xFF;
                $g = ($rgb >> 8) & 0xFF;
                $b = $rgb & 0xFF;

                if (($r + $g + $b) / 3 < $threshold) {
                    if ($top === null || $y < $top) {
                        $top = $y;
                    }
                    if ($bottom === null || $y > $bottom) {
                        $bottom = $y;
                    }
                    if ($left === null || $x < $left) {
                        $left = $x;
                    }
                    if ($right === null || $x > $right) {
                        $right = $x;
                    }
                }
            }
        }

        if ($top === null) {
            return;
        }

        $padding = 5;
        $cropX = max(0, $left - $padding);
        $cropY = max(0, $top - $padding);
        $cropW = min($width - $cropX, $right - $left + 2 * $padding);
        $cropH = min($height - $cropY, $bottom - $top + 2 * $padding);

        $image->crop($cropW, $cropH, $cropX, $cropY);
    }

    /** Client-owned failures are field-scoped so the UI can show FieldError. */
    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['signature' => [$message]]);
    }
}
