<?php

namespace App\Support\ProfilePhoto;

use App\Support\Pdf\PdfImage;

/**
 * Cheap structural check on untrusted image bytes before GD decodes them.
 * `getimagesize()` reports dimensions from the header alone, so a truncated
 * file can pass dimension checks and still fail (or hang) inside GD.
 */
final class ImageStructure
{
    /**
     * Single shared pre-decode guard for every untrusted image upload path
     * (profile photo, signature, attendance). Order matters: dimension
     * header first so a declared pixel bomb is refused before any byte work
     * or bitmap allocation, then the cheap structural check so a truncated
     * stream never reaches GD (getimagesize() reads the header alone, so
     * dimension checks cannot see a missing IDAT/EOI).
     *
     * Returns the getimagesize() info array on success, or a rejection
     * reason string; callers map the reason to their own field-scoped
     * message. Residual GD decode failures stay the caller's second line.
     */
    public static function preDecodeGuard(string $path): array|string
    {
        $info = @getimagesize($path);

        if (
            ! is_array($info)
            || ! isset($info[0], $info[1], $info['mime'])
            || ! is_int($info[0]) || ! is_int($info[1])
            || $info[0] < 1 || $info[1] < 1
        ) {
            return 'unsupported';
        }

        if (($info[0] * $info[1]) > PdfImage::maxDecodedPixels()) {
            return 'too-large';
        }

        if (! self::isComplete((string) file_get_contents($path))) {
            return 'unsupported';
        }

        return $info;
    }

    public static function isComplete(string $bytes): bool
    {
        if (str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
            return self::pngComplete($bytes);
        }

        if (str_starts_with($bytes, "\xFF\xD8")) {
            return self::jpegComplete($bytes);
        }

        if (substr($bytes, 0, 4) === 'RIFF' && substr($bytes, 8, 4) === 'WEBP') {
            return self::riffComplete($bytes);
        }

        return false;
    }

    /** PNG: full IHDR + at least one IDAT + IEND; GD verifies CRCs and pixels. */
    private static function pngComplete(string $bytes): bool
    {
        $offset = 8;
        $seenHeader = false;
        $seenData = false;

        while ($offset + 12 <= strlen($bytes)) {
            $length = unpack('N', substr($bytes, $offset, 4))[1];
            $type = substr($bytes, $offset + 4, 4);
            $end = $offset + 12 + $length;

            if ($end > strlen($bytes)) {
                return false;
            }

            // Fixture generators (and some encoders) write placeholder CRCs;
            // structural completeness is enough here. GD decode is the
            // authoritative check in ProfilePhotoStore.

            if ($type === 'IHDR') {
                if ($length !== 13) {
                    return false;
                }
                $seenHeader = true;
            } elseif ($type === 'IDAT') {
                $seenData = true;
            } elseif ($type === 'IEND') {
                return $seenHeader && $seenData;
            }

            $offset = $end;
        }

        return false;
    }

    /** JPEG: SOI at the start, EOI at the end, with a SOF marker in between. */
    private static function jpegComplete(string $bytes): bool
    {
        if (! str_ends_with($bytes, "\xFF\xD9")) {
            return false;
        }

        $offset = 2;
        $length = strlen($bytes);

        while ($offset + 4 <= $length) {
            if ($bytes[$offset] !== "\xFF") {
                $offset++;

                continue;
            }

            $marker = ord($bytes[$offset + 1]);
            if ($marker === 0xD9) {
                return false;
            }

            if (in_array($marker, [0xC0, 0xC1, 0xC2, 0xC3, 0xC5, 0xC6, 0xC7, 0xC9, 0xCA, 0xCB], true)) {
                if ($offset + 4 > $length) {
                    return false;
                }
                $segmentLength = unpack('n', substr($bytes, $offset + 2, 2))[1];

                // SOF length includes its own 2 bytes; require the declared
                // segment to fit inside the buffer before accepting it.
                return $segmentLength >= 8
                    && $offset + 2 + $segmentLength <= $length;
            }

            if ($marker === 0xD8 || ($marker >= 0xD0 && $marker <= 0xD7) || $marker === 0x01) {
                $offset += 2;

                continue;
            }

            if ($offset + 4 > $length) {
                return false;
            }
            $segmentLength = unpack('n', substr($bytes, $offset + 2, 2))[1];
            if ($segmentLength < 2 || $offset + 2 + $segmentLength > $length) {
                return false;
            }
            $offset += 2 + $segmentLength;
        }

        return false;
    }

    /** RIFF/WebP: declared RIFF size must match the actual byte count. */
    private static function riffComplete(string $bytes): bool
    {
        if (strlen($bytes) < 12) {
            return false;
        }

        $declared = unpack('V', substr($bytes, 4, 4))[1];

        return $declared + 8 === strlen($bytes);
    }
}
