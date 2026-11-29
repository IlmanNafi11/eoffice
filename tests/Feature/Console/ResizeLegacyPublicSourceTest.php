<?php

namespace Tests\Feature\Console;

use App\Domains\Wfh\Models\WfhAttendance;
use App\Domains\Wfh\Models\WfhReport;
use App\Models\User;
use App\Support\Media\PrivateMediaPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ResizeLegacyPublicSourceTest extends TestCase
{
    use RefreshDatabase;

    public function test_scoped_accepts_a_contained_legacy_attendance_path_before_private_copy_exists(): void
    {
        $path = 'attendances/1/2026-11-28/legacy.jpg';
        $absolute = Storage::disk('local')->path($path);
        if (! is_dir(dirname($absolute))) {
            mkdir(dirname($absolute), 0777, true);
        }

        Storage::disk('public')->put($path, 'legacy-bytes');

        $this->assertTrue(PrivateMediaPath::scoped($path, 'attendances'));
    }

    public function test_scoped_rejects_a_symlink_leaving_the_private_directory(): void
    {
        $relative = 'attendances/escape.jpg';
        $absolute = Storage::disk('local')->path($relative);
        if (! is_dir(dirname($absolute))) {
            mkdir(dirname($absolute), 0777, true);
        }

        $outside = Storage::disk('local')->path('signatures/secret.png');
        if (! is_dir(dirname($outside))) {
            mkdir(dirname($outside), 0777, true);
        }
        file_put_contents($outside, 'RAHASIA');
        @unlink($absolute);
        symlink('../signatures/secret.png', $absolute);

        try {
            $this->assertFalse(PrivateMediaPath::scoped($relative, 'attendances'));
        } finally {
            @unlink($absolute);
            @unlink($outside);
        }
    }

    public function test_legacy_public_source_is_resized_into_the_private_disk(): void
    {
        $image = imagecreatetruecolor(2400, 1800);
        imagefill($image, 0, 0, imagecolorallocate($image, 200, 100, 50));
        ob_start();
        imagejpeg($image, null, 88);
        $bytes = (string) ob_get_clean();
        imagedestroy($image);

        $path = 'attendances/1/2026-11-28/legacy.jpg';
        $user = User::factory()->create();
        $report = WfhReport::factory()->create(['user_id' => $user->id]);
        WfhAttendance::create([
            'user_id' => $user->id,
            'report_id' => $report->id,
            'date' => '2026-11-28',
            'session' => 'pagi',
            'check_in_at' => now(),
            'photo_path' => $path,
        ]);
        Storage::disk('public')->put($path, $bytes);

        $this->artisan('media:resize-attendance')->assertSuccessful();

        [$width, $height] = getimagesize(Storage::disk('local')->path($path));
        $this->assertLessThanOrEqual(600, max($width, $height));
        $this->assertSame($bytes, Storage::disk('public')->get($path));
    }
}
