<?php

namespace Tests\Feature\Organization;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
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

    public function test_admin_delete_classifies_a_non_png_signature_pointer_as_tamper(): void
    {
        // Ship review #47: erasePrivateMedia must use each directory's own
        // extension set — SignaturePath::owned() is png-only because the
        // signature store only writes .png. A `signatures/{id}.jpg` pointer
        // is therefore tamper evidence (warning), not a benign dangling
        // pointer (info). The photo-shaped union the code previously used
        // for both directories misclassified it.
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);

        $target = User::factory()->create();
        // Name matches the owner id but no bytes exist: without the
        // per-directory set this would read as a dangling pointer.
        $target->update(['signature_path' => 'signatures/'.$target->id.'.jpg']);
        Log::spy();

        $this->deleteJson("/api/admin/users/{$target->id}")->assertNoContent();

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context) => $message === 'user.delete.skipped_tampered_path'
                && $context['field'] === 'signature_path');
        Log::shouldNotHaveReceived('info');
    }

    public function test_admin_delete_logs_a_dangling_pointer_as_info_not_warning(): void
    {
        // Ship review #48: the erasure path is the fourth dangling branch.
        // A pointer whose name is still the owner's but whose bytes are gone
        // is benign (info); collapsing it into the tamper warning would cry
        // wolf on every interrupted write.
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);

        $target = User::factory()->create();
        $target->update(['photo_path' => 'profile-photos/'.$target->id.'.png']);
        Storage::disk('local')->assertMissing('profile-photos/'.$target->id.'.png');
        Log::spy();

        $this->deleteJson("/api/admin/users/{$target->id}")->assertNoContent();

        Log::shouldHaveReceived('info')
            ->withArgs(fn (string $message, array $context) => $message === 'user.delete.dangling_pointer'
                && $context['field'] === 'photo_path');
        Log::shouldNotHaveReceived('warning');
    }
}
