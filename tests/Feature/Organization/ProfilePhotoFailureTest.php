<?php

namespace Tests\Feature\Organization;

use App\Models\Field;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Ship review #28 M1/H2: a failed DB update after the file write must not
 * leave an orphaned photo or replace the referenced one.
 */
class ProfilePhotoFailureTest extends TestCase
{
    use RefreshDatabase;

    public function test_failed_database_update_removes_the_new_file_and_keeps_the_old_photo(): void
    {
        $field = Field::create(['name' => 'Bidang Gagal']);
        $team = Team::create(['field_id' => $field->id, 'name' => 'Tim Gagal']);
        $user = User::factory()->create(['team_id' => $team->id]);
        Sanctum::actingAs($user);

        $oldPath = 'profile-photos/'.$user->id.'-old.png';
        $user->update(['photo_path' => $oldPath]);
        Storage::disk('local')->put($oldPath, 'old-photo');

        DB::shouldReceive('table')->andThrow(new \RuntimeException('db unavailable'));

        try {
            $this->postJson('/api/profile/photo', [
                'photo' => UploadedFile::fake()->image('baru.png', 32, 32),
            ]);
        } catch (\RuntimeException) {
            // The request is expected to surface a 500 from the injected DB
            // failure; what matters here is filesystem/DB consistency.
        }

        $this->assertSame($oldPath, $user->fresh()->photo_path);
        $this->assertTrue(Storage::disk('local')->exists($oldPath));
        $this->assertSame([$oldPath], Storage::disk('local')->files('profile-photos'));
    }

    public function test_failed_delete_keeps_the_file_and_restores_the_pointer(): void
    {
        $field = Field::create(['name' => 'Bidang Gagal Hapus']);
        $team = Team::create(['field_id' => $field->id, 'name' => 'Tim Gagal Hapus']);
        $user = User::factory()->create(['team_id' => $team->id]);
        Sanctum::actingAs($user);

        $path = 'profile-photos/'.$user->id.'-kept.png';
        $user->update(['photo_path' => $path]);
        Storage::disk('local')->put($path, 'photo-bytes');

        DB::shouldReceive('transaction')->once()->andThrow(new \RuntimeException('db unavailable'));

        try {
            $this->deleteJson('/api/profile/photo');
        } catch (\RuntimeException) {
            // Expected: the injected failure surfaces as a 500.
        }

        $this->assertSame($path, $user->fresh()->photo_path);
        $this->assertSame('photo-bytes', Storage::disk('local')->get($path));
    }

    public function test_delete_photo_does_not_unlink_a_sibling_directory_symlink_target(): void
    {
        $field = Field::create(['name' => 'Bidang Hapus Tautan']);
        $team = Team::create(['field_id' => $field->id, 'name' => 'Tim Hapus Tautan']);
        $user = User::factory()->create(['team_id' => $team->id]);
        Sanctum::actingAs($user);

        $path = 'profile-photos/'.$user->id.'-sibling.png';
        $absolute = Storage::disk('local')->path($path);
        if (! is_dir(dirname($absolute))) {
            mkdir(dirname($absolute), 0777, true);
        }
        Storage::disk('local')->put('signatures/secret.png', 'signature-bytes');
        @unlink($absolute);
        symlink('../signatures/secret.png', $absolute);
        $user->update(['photo_path' => $path]);

        try {
            $this->deleteJson('/api/profile/photo')->assertOk();
            $this->assertSame('signature-bytes', Storage::disk('local')->get('signatures/secret.png'));
        } finally {
            @unlink($absolute);
        }
    }
}
