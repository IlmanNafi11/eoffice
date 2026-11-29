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

    public function test_url_for_returns_null_for_missing_path_and_named_route_for_stored_path(): void
    {
        $this->assertNull(ProfilePhotoPath::urlFor(1, null));
        $this->assertNull(ProfilePhotoPath::urlFor(1, ''));

        $this->assertSame(
            route('profile-photos.show', ['user' => 1]),
            ProfilePhotoPath::urlFor(1, 'profile-photos/1-abc.png'),
        );
    }
}
