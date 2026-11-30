<?php

namespace Tests\Unit\Support;

use App\Support\Media\PrivateMediaPath;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Ship review #33: `media:resize-attendance` silently skipped every legacy
 * row whose bytes lived only on the public disk, then reported success. Two
 * helpers now own that decision — resolveExistingAny() (read where the file
 * really is) and scopedExistingAny() (keep the directory-escape guard while
 * accepting a public-disk realpath).
 */
class PrivateMediaPathLegacyTest extends TestCase
{
    public function test_resolve_existing_any_returns_the_public_file_when_the_private_copy_is_absent(): void
    {
        $relative = 'attendances/1/2026-11-28/legacy.jpg';
        Storage::disk('public')->put($relative, 'bytes');

        $resolved = PrivateMediaPath::resolveExistingAny($relative);

        $this->assertSame(Storage::disk('public')->path($relative), $resolved);
    }

    public function test_resolve_existing_any_prefers_the_private_copy(): void
    {
        $relative = 'attendances/1/2026-11-28/both.jpg';
        Storage::disk('local')->put($relative, 'private');
        Storage::disk('public')->put($relative, 'public');

        $this->assertSame(Storage::disk('local')->path($relative), PrivateMediaPath::resolveExistingAny($relative));
    }

    public function test_resolve_existing_any_is_empty_when_neither_disk_has_the_file(): void
    {
        $this->assertSame('', PrivateMediaPath::resolveExistingAny('attendances/1/2026-11-28/missing.jpg'));
    }

    public function test_scoped_existing_any_accepts_a_public_only_file_but_rejects_escapes(): void
    {
        $relative = 'attendances/1/2026-11-28/legacy.jpg';
        Storage::disk('public')->put($relative, 'bytes');

        $this->assertTrue(PrivateMediaPath::scopedExistingAny($relative, 'attendances'));

        // Prefix-valid but outside the scoped directory.
        Storage::disk('public')->put('signatures/1.png', 'bytes');
        $this->assertFalse(PrivateMediaPath::scopedExistingAny('signatures/1.png', 'attendances'));

        // Non-contained path (traversal) never resolves.
        $this->assertFalse(PrivateMediaPath::scopedExistingAny('attendances/../../.env', 'attendances'));

        // Neither disk has it → not scoped.
        $this->assertFalse(PrivateMediaPath::scopedExistingAny('attendances/1/2026-11-28/absent.jpg', 'attendances'));
    }

    public function test_scoped_existing_any_still_rejects_a_symlink_escape(): void
    {
        $outside = Storage::disk('public')->path('signatures/1-secret.png');
        if (! is_dir(dirname($outside))) {
            mkdir(dirname($outside), 0777, true);
        }
        file_put_contents($outside, 'RAHASIA');

        $link = Storage::disk('public')->path('attendances/1/2026-11-28/link.jpg');
        if (! is_dir(dirname($link))) {
            mkdir(dirname($link), 0777, true);
        }
        @unlink($link);
        symlink('../../signatures/1-secret.png', $link);

        try {
            $this->assertFalse(PrivateMediaPath::scopedExistingAny('attendances/1/2026-11-28/link.jpg', 'attendances'));
        } finally {
            @unlink($link);
            @unlink($outside);
        }
    }
}
