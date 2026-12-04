<?php

namespace Tests\Feature\Organization;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Ship review #28 F-03: soft-deleting an account must destroy its private
 * photo and signature bytes as well as the row. A tampered sibling path must
 * survive: deletion destroys bytes, so containment alone is not enough.
 */
class UserPhotoErasureTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('db:seed', ['--class' => 'RolePermissionSeeder']);
    }

    public function test_admin_delete_removes_private_photo_and_signature(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);

        $target = User::factory()->create();
        // Owner-shaped filenames: erasePrivateMedia gates on owned(), so a
        // fixture name embedding a foreign id (77) is treated as tampered
        // evidence and must NOT be erased (ship review #46).
        $photo = 'profile-photos/'.$target->id.'-photo.jpg';
        $signature = 'signatures/'.$target->id.'-signature.png';

        $target->update(['photo_path' => $photo, 'signature_path' => $signature]);
        Storage::disk('local')->put($photo, 'private-photo');
        Storage::disk('local')->put($signature, 'private-signature');

        $this->deleteJson("/api/admin/users/{$target->id}")->assertNoContent();

        $this->assertSoftDeleted('users', ['id' => $target->id]);
        $this->assertFalse(Storage::disk('local')->exists($photo));
        $this->assertFalse(Storage::disk('local')->exists($signature));
    }

    public function test_admin_delete_does_not_remove_tampered_sibling_paths(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);

        $photo = 'signatures/other-photo.jpg';
        $signature = 'profile-photos/other-signature.png';
        Storage::disk('local')->put($photo, 'someone-elses-photo');
        Storage::disk('local')->put($signature, 'someone-elses-signature');

        $target = User::factory()->create([
            'photo_path' => $photo,
            'signature_path' => $signature,
        ]);

        $this->deleteJson("/api/admin/users/{$target->id}")->assertNoContent();

        $this->assertSoftDeleted('users', ['id' => $target->id]);
        $this->assertTrue(Storage::disk('local')->exists($photo));
        $this->assertTrue(Storage::disk('local')->exists($signature));
    }

    public function test_admin_delete_does_not_follow_a_sibling_directory_symlink(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);

        $signature = 'signatures/other-secret.png';
        Storage::disk('local')->put($signature, 'someone-elses-signature');
        $photo = 'profile-photos/88-sibling.png';
        $absolute = Storage::disk('local')->path($photo);
        if (! is_dir(dirname($absolute))) {
            mkdir(dirname($absolute), 0777, true);
        }
        @unlink($absolute);
        symlink('../signatures/other-secret.png', $absolute);

        $target = User::factory()->create([
            'photo_path' => $photo,
            'signature_path' => null,
        ]);

        try {
            $this->deleteJson("/api/admin/users/{$target->id}")->assertNoContent();
            $this->assertSame('someone-elses-signature', Storage::disk('local')->get($signature));
        } finally {
            @unlink($absolute);
        }
    }
}
