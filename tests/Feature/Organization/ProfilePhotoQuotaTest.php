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

    public function test_nine_existing_files_leave_room_for_the_tenth_upload(): void
    {
        // The cap is 10 FILES, so 9 existing files + 1 upload is exactly at
        // the boundary and must pass — a `>=` regression (rejecting at 9)
        // would keep every test below green because they all start at the
        // cap itself (ship review #46 M4).
        $field = Field::create(['name' => 'Bidang Ambang']);
        $team = Team::create(['field_id' => $field->id, 'name' => 'Tim Ambang']);
        $user = User::factory()->create(['team_id' => $team->id]);
        Sanctum::actingAs($user);

        foreach (range(1, ProfilePhotoStore::MAX_FILES_PER_USER - 1) as $n) {
            Storage::disk('local')->put("profile-photos/{$user->id}-existing{$n}.png", 'old-photo');
        }

        $this->postJson('/api/profile/photo', [
            'photo' => UploadedFile::fake()->image('kesepuluh.png', 32, 32),
        ])->assertOk();

        $this->assertNotNull($user->fresh()->photo_path);
    }

    public function test_legacy_owner_named_file_counts_toward_the_quota(): void
    {
        // Ship review #47: the quota scan must count BOTH owner shapes the
        // delete path and prune accept — unique `{id}-{token}.{ext}` and
        // legacy `{id}.{ext}`. Nine unique files plus one legacy file is
        // exactly at the cap, so the upload must be rejected; a scan that
        // only counts the prefixed form sees nine and lets an eleventh file
        // through (the exact cap+1 breach).
        $field = Field::create(['name' => 'Bidang Legacy']);
        $team = Team::create(['field_id' => $field->id, 'name' => 'Tim Legacy']);
        $user = User::factory()->create(['team_id' => $team->id]);
        Sanctum::actingAs($user);

        foreach (range(1, ProfilePhotoStore::MAX_FILES_PER_USER - 1) as $n) {
            Storage::disk('local')->put("profile-photos/{$user->id}-existing{$n}.png", 'old-photo');
        }
        Storage::disk('local')->put("profile-photos/{$user->id}.png", 'legacy-photo');

        $this->postJson('/api/profile/photo', [
            'photo' => UploadedFile::fake()->image('lebih.png', 32, 32),
        ])->assertStatus(422)
            ->assertJsonPath('errors.photo.0', 'Batas foto profil per pengguna telah tercapai.');
    }
}
