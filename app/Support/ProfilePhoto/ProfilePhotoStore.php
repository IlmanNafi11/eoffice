<?php

namespace App\Support\ProfilePhoto;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Stores profile photos on the private `local` disk at ≤256 px, re-encoding in
 * the source format so transparent pixels survive. Untrusted image bytes are
 * dimension-guarded before GD allocates a bitmap, and bad input is rejected
 * without writing a file.
 */
final class ProfilePhotoStore
{
    public const MAX_FILES_PER_USER = 10;

    private const MAX_SIDE = 256;

    public static function store(UploadedFile $photo, int $userId): string
    {
        // Shared pre-decode guard (#26/#30): declared pixel bombs refused
        // before any byte work or bitmap allocation, truncated streams
        // refused before GD — one predicate for every upload path.
        $info = ImageStructure::preDecodeGuard($photo->getRealPath());

        if (is_string($info)) {
            self::reject($info === 'too-large'
                ? 'Gambar terlalu besar untuk diproses.'
                : 'Format foto profil tidak didukung.');
        }

        $mime = $info['mime'];
        $decoder = match ($mime) {
            'image/jpeg' => 'imagecreatefromjpeg',
            'image/png' => 'imagecreatefrompng',
            'image/webp' => 'imagecreatefromwebp',
            default => null,
        };

        if ($decoder === null || ! function_exists($decoder)) {
            self::reject('Format foto profil tidak didukung.');
        }

        $source = @$decoder($photo->getRealPath());
        if ($source === false) {
            self::reject('Format foto profil tidak didukung.');
        }

        $width = imagesx($source);
        $height = imagesy($source);
        $longest = max($width, $height);

        if ($longest > self::MAX_SIDE) {
            $ratio = self::MAX_SIDE / $longest;
            $scaled = imagescale(
                $source,
                max(1, (int) round($width * $ratio)),
                max(1, (int) round($height * $ratio)),
            );
        } else {
            $scaled = $source;
        }

        if ($scaled === false) {
            imagedestroy($source);
            self::reject('Gambar terlalu besar untuk diproses.');
        }

        if ($mime === 'image/png' || $mime === 'image/webp') {
            imagealphablending($scaled, false);
            imagesavealpha($scaled, true);
        }

        $encoded = self::encode($scaled, $mime);

        if ($scaled !== $source) {
            imagedestroy($scaled);
        }
        imagedestroy($source);

        if ($encoded === null) {
            self::reject('Format foto profil tidak didukung.');
        }

        $extension = match ($mime) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
        };
        $path = 'profile-photos/'.$userId.'-'.Str::random(12).'.'.$extension;

        if (! ProfilePhotoPath::contained($path)) {
            self::reject('Path foto profil tidak valid.');
        }

        // `local` runs with throw => false, so a failed write returns false
        // instead of throwing; returning the path anyway would hand the
        // caller a pointer to bytes that never landed (ship review #47).
        if (! Storage::disk('local')->put($path, $encoded)) {
            self::reject('Gagal menyimpan foto profil.');
        }

        return $path;
    }

    /** All client-owned failures are field-scoped so the UI can show FieldError. */
    private static function reject(string $message): never
    {
        throw ValidationException::withMessages(['photo' => [$message]]);
    }

    private static function encode(\GdImage $image, string $mime): ?string
    {
        ob_start();
        $ok = match ($mime) {
            'image/jpeg' => imagejpeg($image, null, 88),
            'image/png' => imagepng($image, null, 6),
            'image/webp' => imagewebp($image, null, 88),
            default => false,
        };
        $bytes = (string) ob_get_clean();

        return $ok && $bytes !== '' ? $bytes : null;
    }
}
