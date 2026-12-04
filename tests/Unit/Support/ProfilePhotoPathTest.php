<?php

namespace Tests\Unit\Support;

use App\Support\ProfilePhoto\ProfilePhotoPath;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProfilePhotoPathTest extends TestCase
{
    public function test_rejects_traversal_absolute_encoded_and_null_byte_paths(): void
    {
        $this->assertFalse(ProfilePhotoPath::contained('profile-photos/../../.env'));
        $this->assertFalse(ProfilePhotoPath::contained('/etc/passwd'));
        $this->assertFalse(ProfilePhotoPath::contained('profile-photos\\..\\.env'));
        $this->assertFalse(ProfilePhotoPath::contained('profile-photos/%2e%2e%2f.env'));
        $this->assertFalse(ProfilePhotoPath::contained("profile-photos/x\0.png"));
        $this->assertTrue(ProfilePhotoPath::contained('profile-photos/1-abc.png'));
    }

    public function test_resolve_and_exists_only_use_the_private_disk(): void
    {
        $relative = 'profile-photos/1-abc.png';

        $this->assertSame('', ProfilePhotoPath::resolve('profile-photos/../../.env'));
        $this->assertFalse(ProfilePhotoPath::exists('profile-photos/../../.env'));
        $this->assertFalse(ProfilePhotoPath::exists($relative));

        Storage::disk('local')->put($relative, 'x');

        $this->assertSame(Storage::disk('local')->path($relative), ProfilePhotoPath::resolve($relative));
        $this->assertStringNotContainsString('public', ProfilePhotoPath::resolve($relative));
        $this->assertTrue(ProfilePhotoPath::exists($relative));
    }

    public function test_url_for_returns_null_for_missing_path_and_versioned_route_for_stored_path(): void
    {
        $this->assertNull(ProfilePhotoPath::urlFor(1, null));
        $this->assertNull(ProfilePhotoPath::urlFor(1, ''));

        // The token versions the URL: a stable per-user URL would leave the
        // frontend preview stale after a replace (ship review #46 R2).
        $this->assertSame(
            route('profile-photos.show', ['user' => 1]).'?v=abc',
            ProfilePhotoPath::urlFor(1, 'profile-photos/1-abc.png'),
        );
        // Legacy fixed-name shape carries no token and falls back to the
        // basename, so the URL still changes when the file does.
        $this->assertSame(
            route('profile-photos.show', ['user' => 1]).'?v=1',
            ProfilePhotoPath::urlFor(1, 'profile-photos/1.png'),
        );
    }

    public function test_resolve_rejects_symlinks_that_escape_the_disk_root(): void
    {
        $relative = 'profile-photos/escape.png';
        $absolute = Storage::disk('local')->path($relative);
        if (! is_dir(dirname($absolute))) {
            mkdir(dirname($absolute), 0777, true);
        }
        $outside = tempnam(sys_get_temp_dir(), 'photo-escape');
        file_put_contents($outside, 'RAHASIA');
        symlink($outside, $absolute);

        try {
            $this->assertSame('', ProfilePhotoPath::resolve($relative));
            $this->assertFalse(ProfilePhotoPath::exists($relative));
        } finally {
            @unlink($absolute);
            @unlink($outside);
        }
    }

    public function test_scoped_rejects_symlink_inside_photo_dir_pointing_to_sibling_private_file(): void
    {
        $relative = 'profile-photos/1-sibling.png';
        $absolute = Storage::disk('local')->path($relative);
        if (! is_dir(dirname($absolute))) {
            mkdir(dirname($absolute), 0777, true);
        }
        $sibling = Storage::disk('local')->path('signatures/1-secret.png');
        if (! is_dir(dirname($sibling))) {
            mkdir(dirname($sibling), 0777, true);
        }
        file_put_contents($sibling, 'RAHASIA');
        @unlink($absolute);
        symlink('../signatures/1-secret.png', $absolute);

        try {
            $this->assertFalse(ProfilePhotoPath::scoped($relative, 'profile-photos'));
        } finally {
            @unlink($absolute);
            @unlink($sibling);
        }
    }

    public function test_scoped_only_accepts_existing_files_inside_the_photo_directory(): void
    {
        $this->assertFalse(ProfilePhotoPath::scoped('profile-photos/1-abc.png', 'profile-photos'));

        Storage::disk('local')->put('profile-photos/1-abc.png', 'x');

        $this->assertTrue(ProfilePhotoPath::scoped('profile-photos/1-abc.png', 'profile-photos'));
        $this->assertFalse(ProfilePhotoPath::scoped('signatures/1-abc.png', 'profile-photos'));
        $this->assertFalse(ProfilePhotoPath::scoped('profile-photos/../../.env', 'profile-photos'));
    }

    public function test_owned_accepts_the_owners_unique_filename(): void
    {
        $relative = 'profile-photos/7-'.uniqid('', true).'.png';
        Storage::disk('local')->put($relative, 'x');

        $this->assertTrue(ProfilePhotoPath::owned(7, $relative));
    }

    public function test_owned_rejects_another_users_file(): void
    {
        $relative = 'profile-photos/999-victim.png';
        Storage::disk('local')->put($relative, 'x');

        $this->assertFalse(ProfilePhotoPath::owned(7, $relative));
    }

    public function test_owned_rejects_a_name_without_the_owner_prefix(): void
    {
        // A bare sibling name with NO owner id is not owned by anyone.
        $this->assertFalse(ProfilePhotoPath::owned(7, 'profile-photos/victim.png'));
    }

    public function test_owned_accepts_the_legacy_fixed_name(): void
    {
        // The legacy `profile-photos/{id}.{ext}` shape IS owned — the prune
        // regex and the quota count accept it (ship review #47), so the
        // predicate must too, or an upload would strand a legacy file. The
        // bytes must exist: owned() resolves through realpath, so asserting
        // on a missing file would pass for the wrong reason (ship review
        // #48 — the previous vacuous assertion here read as "legacy
        // rejected", contradicting ProfilePhotoPruneCommandTest).
        $relative = 'profile-photos/7.png';
        Storage::disk('local')->put($relative, 'x');

        $this->assertTrue(ProfilePhotoPath::owned(7, $relative));
        $this->assertTrue(ProfilePhotoPath::shapeOwned(7, $relative));
    }

    public function test_owned_rejects_another_users_legacy_file(): void
    {
        $relative = 'profile-photos/999.png';
        Storage::disk('local')->put($relative, 'x');

        $this->assertFalse(ProfilePhotoPath::owned(7, $relative));
    }

    public function test_owned_rejects_unscoped_null_and_empty_paths(): void
    {
        $this->assertFalse(ProfilePhotoPath::owned(7, null));
        $this->assertFalse(ProfilePhotoPath::owned(7, ''));
        $this->assertFalse(ProfilePhotoPath::owned(7, 'signatures/7-abc123.png'));
        $this->assertFalse(ProfilePhotoPath::owned(7, 'profile-photos/../7-abc123.png'));
    }

    public function test_owned_accepts_older_token_charsets(): void
    {
        // Str::random() has used different charsets across framework
        // versions; the owner check must stay shape-based (any token
        // charset), never charset-based. The charset probe still needs a
        // real file because owned() resolves through realpath.
        $relative = 'profile-photos/7-ab_12.z9.png';
        Storage::disk('local')->put($relative, 'x');

        $this->assertTrue(ProfilePhotoPath::owned(7, $relative));
    }
}
