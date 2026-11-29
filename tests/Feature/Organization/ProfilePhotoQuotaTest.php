<?php

namespace Tests\Feature\Organization;

use App\Models\Field;
use App\Models\Team;
use App\Models\User;
use App\Support\ProfilePhoto\ProfilePhotoStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Ship review #28 F-02: uploads are expensive and private storage is finite.
 * A dedicated per-user quota must reject unbounded accumulation.
 */
class ProfilePhotoQuotaTest extends TestCase
{
    use RefreshDatabase;

    public function test_upload_rejects_when_user_exceeds_the_profile_photo_quota(): void
    {
        $field = Field::create(['name' => 'Bidang Kuota']);
        $team = Team::create(['field_id' => $field->id, 'name' => 'Tim Kuota']);
        $user = User::factory()->create(['team_id' => $team->id]);
        Sanctum::actingAs($user);

        // Existing files count toward the quota even when no row references
        // them (a failed replace can leave one behind).
        foreach (range(1, ProfilePhotoStore::MAX_FILES_PER_USER) as $n) {
            Storage::disk('local')->put("profile-photos/{$user->id}-existing{$n}.png", 'old-photo');
        }

        $response = $this->postJson('/api/profile/photo', [
            'photo' => UploadedFile::fake()->image('quota.png', 32, 32),
        ]);

        $response->assertStatus(422)
            ->assertJsonPath('errors.photo.0', 'Batas foto profil per pengguna telah tercapai.');
        $this->assertNull($user->fresh()->photo_path);
    }
}
