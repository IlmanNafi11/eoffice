<?php

namespace Tests\Feature\Organization;

use App\Models\Field;
use App\Models\Team;
use App\Models\User;
use App\Support\ProfilePhoto\ProfilePhotoPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Testing\MimeType;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * POST|DELETE /api/profile/photo: an authenticated user may set, replace and
 * remove only their own photo. Files live on the private `local` disk; every
 * rejection is Indonesian and writes nothing.
 */
class ProfilePhotoUploadTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('db:seed', ['--class' => 'RolePermissionSeeder']);

        $field = Field::create(['name' => 'Bidang A']);
        $team = Team::create(['field_id' => $field->id, 'name' => 'Tim A']);
        $this->user = User::factory()->create(['team_id' => $team->id]);
    }

    private function upload(UploadedFile $file): TestResponse
    {
        return $this->actingAs(Sanctum::actingAs($this->user))
            ->postJson('/api/profile/photo', ['photo' => $file]);
    }

    private function deletePhoto(): TestResponse
    {
        return $this->actingAs(Sanctum::actingAs($this->user))
            ->deleteJson('/api/profile/photo');
    }

    /**
     * Symfony's guessExtension() sniffs bytes, unlike UploadedFile::fake()
     * which trusts the supplied name. Content sniffing is what production
     * receives, so disguise tests use a real file.
     */
    private function realUpload(string $bytes, string $name, string $clientMime): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'photo');
        file_put_contents($path, $bytes);
        $this->app->terminating(fn () => @unlink($path));

        return new UploadedFile($path, $name, $clientMime, null, true);
    }

    /** A valid PNG with a claimed 5000x5000 header but no pixel data. */
    private function pixelBomb(): UploadedFile
    {
        $bytes = "\x89PNG\r\n\x1a\n"
            .pack('N', 13).'IHDR'
            .pack('NNCCCCC', 5000, 5000, 8, 6, 0, 0, 0)
            .pack('N', 0);

        return $this->realUpload($bytes, 'bom.png', 'image/png');
    }

    /** A structurally complete PNG whose declared pixels exceed the limit. */
    private function completePixelBomb(): UploadedFile
    {
        $width = 5000;
        $height = 5000;
        $header = pack('N', 13).'IHDR'
            .pack('NNCCCCC', $width, $height, 8, 6, 0, 0, 0).pack('N', 0);
        $scanlines = '';
        for ($y = 0; $y < $height; $y++) {
            $scanlines .= "\x00".str_repeat("\x00", $width * 4);
        }
        $data = gzcompress($scanlines);
        $bytes = "\x89PNG\r\n\x1a\n".$header
            .pack('N', strlen($data)).'IDAT'.$data.pack('N', 0)
            .pack('N', 0).'IEND'.pack('N', 0);

        return $this->realUpload($bytes, 'lengkap-bom.png', 'image/png');
    }

    public function test_valid_png_is_downscaled_and_persisted_on_private_disk(): void
    {
        $res = $this->upload(UploadedFile::fake()->image('foto.png', 800, 400));

        $res->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Foto profil berhasil diunggah.')
            ->assertJsonPath('data.photo_url', ProfilePhotoPath::urlFor($this->user->id, $this->user->fresh()->photo_path));
        $path = $this->user->fresh()->photo_path;
        $this->assertNotNull($path);
        Storage::disk('local')->assertExists($path);
        Storage::disk('public')->assertMissing($path);
        $this->assertNotNull(ProfilePhotoPath::urlFor($this->user->id, $path));

        $saved = @getimagesizefromstring(Storage::disk('local')->get($path));
        $this->assertIsArray($saved);
        $this->assertLessThanOrEqual(256, max($saved[0], $saved[1]));
        $this->assertSame('image/png', $saved['mime']);
    }

    public function test_replacing_photo_deletes_the_old_file(): void
    {
        $this->upload(UploadedFile::fake()->image('lama.png', 300, 300))->assertOk();
        $oldPath = $this->user->fresh()->photo_path;
        Storage::disk('local')->assertExists($oldPath);

        $this->upload(UploadedFile::fake()->image('baru.png', 300, 300))->assertOk();
        $newPath = $this->user->fresh()->photo_path;

        $this->assertNotSame($oldPath, $newPath);
        Storage::disk('local')->assertMissing($oldPath);
        Storage::disk('local')->assertExists($newPath);
    }

    public function test_delete_removes_file_and_is_idempotent(): void
    {
        $this->upload(UploadedFile::fake()->image('foto.png', 300, 300))->assertOk();
        $path = $this->user->fresh()->photo_path;

        $this->deletePhoto()->assertOk()
            ->assertJsonPath('message', 'Foto profil berhasil dihapus.');
        $this->assertNull($this->user->fresh()->photo_path);
        Storage::disk('local')->assertMissing($path);

        $this->deletePhoto()->assertOk();
        $this->assertNull($this->user->fresh()->photo_path);
    }

    public function test_guest_cannot_upload_or_delete_photo(): void
    {
        $this->postJson('/api/profile/photo', [
            'photo' => UploadedFile::fake()->image('foto.png', 100, 100),
        ])->assertUnauthorized();
        $this->deleteJson('/api/profile/photo')->assertUnauthorized();
    }

    public function test_content_sniffing_rejects_php_disguised_as_png(): void
    {
        $file = $this->realUpload('<?php echo 1;', 'foto.png', 'image/png');

        $res = $this->upload($file);

        $res->assertStatus(422)
            ->assertJsonValidationErrors('photo');
        $this->assertContains($res->json('errors.photo.0'), [
            'File harus berupa gambar.',
            'Format foto profil harus JPG, JPEG, PNG, atau WebP.',
        ]);
        $this->assertNull($this->user->fresh()->photo_path);
        $this->assertCount(0, Storage::disk('local')->allFiles('profile-photos'));
    }

    public function test_oversized_file_is_rejected_with_indonesian_message(): void
    {
        $res = $this->upload(UploadedFile::fake()->create(
            'foto.png',
            3 * 1024,
            MimeType::from('foto.png'),
        ));

        $res->assertStatus(422)
            ->assertJsonValidationErrors('photo')
            ->assertJsonPath('errors.photo.0', 'Ukuran file maksimal 2MB.');
        // `bail` stops at the first failure: the custom pre-decode rule
        // must not add a second message on top of the size one (ship
        // review #44 Low — a double-read of the upload for a message the
        // user cannot act on anyway).
        $this->assertSame(['Ukuran file maksimal 2MB.'], $res->json('errors.photo'));
        $this->assertCount(0, Storage::disk('local')->allFiles('profile-photos'));
    }

    public function test_size_boundary_2048_passes_and_2049_fails(): void
    {
        // The photo twin of the signature boundary test (ship review #48):
        // pin BOTH sides of `max:2048` (KB). The fixture is a real PNG
        // padded after IEND, since fake()->create() bytes are not an image
        // and would be rejected by the pre-decode guard before the size rule.
        $png = imagecreatetruecolor(32, 32);
        ob_start();
        imagepng($png);
        $base = (string) ob_get_clean();

        $this->upload(UploadedFile::fake()->createWithContent(
            'foto.png',
            str_pad($base, 2048 * 1024, "\0"),
        ))->assertOk();

        $this->upload(UploadedFile::fake()->createWithContent(
            'foto.png',
            str_pad($base, 2049 * 1024, "\0"),
        ))->assertStatus(422)
            ->assertJsonPath('errors.photo.0', 'Ukuran file maksimal 2MB.');
    }

    public function test_dimensions_over_2000px_are_rejected(): void
    {
        $res = $this->upload(UploadedFile::fake()->image('foto.png', 2400, 100));

        $res->assertStatus(422)
            ->assertJsonValidationErrors('photo')
            ->assertJsonPath('errors.photo.0', 'Dimensi gambar maksimal 2000x2000 pixel.');
        $this->assertCount(0, Storage::disk('local')->allFiles('profile-photos'));
    }

    public function test_dimension_boundary_2000_passes_and_2001_fails(): void
    {
        // The guard compares `>` 2000, not `>=`: pin BOTH sides of the
        // boundary, because an accidental flip or a drifted constant keeps
        // every far-over-limit fixture green (ship review #46 H5).
        $this->upload(UploadedFile::fake()->image('foto.png', 2000, 2000))
            ->assertOk();

        $this->upload(UploadedFile::fake()->image('foto.png', 2001, 2001))
            ->assertStatus(422)
            ->assertJsonPath('errors.photo.0', 'Dimensi gambar maksimal 2000x2000 pixel.');
    }

    public function test_fake_header_pixel_bomb_is_rejected_without_writing_a_file(): void
    {
        $res = $this->upload($this->pixelBomb());

        $res->assertStatus(422)
            ->assertJsonValidationErrors('photo')
            ->assertJsonPath('errors.photo.0', 'Gambar terlalu besar untuk diproses.');
        $this->assertCount(0, Storage::disk('local')->allFiles('profile-photos'));
    }

    public function test_complete_pixel_bomb_is_rejected_before_gd_decode(): void
    {
        $res = $this->upload($this->completePixelBomb());

        $res->assertStatus(422)
            ->assertJsonValidationErrors('photo')
            ->assertJsonPath('errors.photo.0', 'Gambar terlalu besar untuk diproses.');
        $this->assertSame([], Storage::disk('local')->files('profile-photos'));
    }

    public function test_malformed_png_with_valid_header_is_rejected_with_422_and_writes_nothing(): void
    {
        $bytes = "\x89PNG\r\n\x1a\n"
            .pack('N', 13).'IHDR'
            .pack('NNCCCCC', 2, 2, 8, 6, 0, 0, 0)
            .pack('N', 0)
            .'corrupt-idat';

        $response = $this->upload($this->realUpload($bytes, 'malformed.png', 'image/png'));

        $response->assertStatus(422);
        $this->assertNull($this->user->fresh()->photo_path);
        $this->assertSame([], Storage::disk('local')->files('profile-photos'));
    }

    public function test_truncated_png_header_is_rejected_with_422_and_writes_nothing(): void
    {
        // getimagesizefromstring() returns an array without width/height for
        // signature + IHDR only; the magic-byte rules alone must not let it
        // reach GD and turn into a 500.
        $bytes = "\x89PNG\r\n\x1a\n"
            .pack('N', 13).'IHDR'
            .pack('NNCCCCC', 2, 2, 8, 6, 0, 0, 0)
            .pack('N', 0);

        $response = $this->upload($this->realUpload($bytes, 'truncated.png', 'image/png'));

        $response->assertStatus(422);
        $this->assertNull($this->user->fresh()->photo_path);
        $this->assertSame([], Storage::disk('local')->files('profile-photos'));
    }

    public function test_polyglot_png_payload_is_stripped_by_reencoding(): void
    {
        $png = UploadedFile::fake()->image('foto.png', 32, 32);
        $bytes = file_get_contents($png->getRealPath())."\n<?php echo 'payload'; ?>";
        $response = $this->upload($this->realUpload($bytes, 'polyglot.png', 'image/png'));

        $response->assertOk();
        $stored = Storage::disk('local')->get($this->user->fresh()->photo_path);
        $this->assertStringNotContainsString('<?php', (string) $stored);
        $this->assertSame('image/png', getimagesizefromstring((string) $stored)['mime']);
    }

    public function test_delete_does_not_remove_a_tampered_path_outside_the_photo_directory(): void
    {
        Storage::disk('local')->put('signatures/keep.png', 'SIGNATURE');
        $this->user->update(['photo_path' => 'signatures/keep.png']);

        $this->deletePhoto()->assertOk();

        $this->assertTrue(Storage::disk('local')->exists('signatures/keep.png'));
        $this->assertNull($this->user->fresh()->photo_path);
    }

    public function test_delete_never_unlinks_another_users_photo_file(): void
    {
        // A tampered row naming a file owned by a different user must be
        // quarantined like any other unscoped pointer: the delete endpoint
        // may only erase the actor's own photo files (ship review #44 — the
        // signature twin has had this via SignaturePath::owned() since #41).
        Storage::disk('local')->put('profile-photos/999-victim.png', 'other-user-bytes');
        $this->user->update(['photo_path' => 'profile-photos/999-victim.png']);

        $this->deletePhoto()->assertOk();

        $this->assertNull($this->user->fresh()->photo_path);
        $this->assertTrue(Storage::disk('local')->exists('profile-photos/999-victim.png'));
    }

    public function test_upload_does_not_unlink_another_users_photo_file(): void
    {
        // Mirror of the delete-side ownership guard on the upload's
        // old-file cleanup: a tampered pointer must not be unlinked by the
        // next upload either.
        Storage::disk('local')->put('profile-photos/999-victim.png', 'other-user-bytes');
        $this->user->update(['photo_path' => 'profile-photos/999-victim.png']);

        $this->upload(UploadedFile::fake()->image('foto.png', 32, 32))->assertOk();

        $this->assertTrue(Storage::disk('local')->exists('profile-photos/999-victim.png'));
    }

    public function test_delete_logs_a_quarantined_tampered_photo_pointer(): void
    {
        // A tampered row naming another user's file is evidence: the delete
        // must leave the bytes and log the quarantine (ship review #44 — the
        // signature side pins this log; the photo side must not be able to
        // silently drop it).
        Log::spy();
        Storage::disk('local')->put('profile-photos/999-victim.png', 'other-user-bytes');
        $this->user->update(['photo_path' => 'profile-photos/999-victim.png']);

        $this->deletePhoto()->assertOk();

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context) => $message === 'profile_photos.delete.skipped_tampered_path'
                && $context['user_id'] === $this->user->id
                && str_contains((string) $context['path'], '999-victim.png'));
    }

    public function test_upload_logs_a_quarantined_tampered_photo_pointer_and_keeps_it(): void
    {
        Log::spy();
        Storage::disk('local')->put('profile-photos/999-victim.png', 'other-user-bytes');
        $this->user->update(['photo_path' => 'profile-photos/999-victim.png']);

        $this->upload(UploadedFile::fake()->image('foto.png', 32, 32))->assertOk();

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context) => $message === 'profile_photos.replace.skipped_tampered_path'
                && str_contains((string) $context['path'], '999-victim.png'));
        $this->assertTrue(Storage::disk('local')->exists('profile-photos/999-victim.png'));
    }

    public function test_delete_logs_a_dangling_pointer_as_info_not_warning(): void
    {
        // Ship review #48: the name is still the owner's but the bytes are
        // gone — a benign dangling pointer must stay on the info channel.
        // Collapsing it back into the tamper warning would cry wolf on
        // every interrupted write (the signature twin pins the same rule).
        Log::spy();
        $this->user->update(['photo_path' => "profile-photos/{$this->user->id}.png"]);
        Storage::disk('local')->assertMissing("profile-photos/{$this->user->id}.png");

        $this->deletePhoto()->assertOk()->assertJsonPath('data.photo_url', null);
        $this->assertNull($this->user->fresh()->photo_path);

        Log::shouldHaveReceived('info')
            ->withArgs(fn (string $message, array $context) => $message === 'profile_photos.delete.dangling_pointer'
                && $context['user_id'] === $this->user->id);
        Log::shouldNotHaveReceived('warning');
    }

    public function test_upload_replaces_a_legacy_fixed_name_pointer_without_orphaning_it(): void
    {
        // The photo twin of the signature legacy test: owned() accepts the
        // pre-cutover `profile-photos/{id}.{ext}` shape, so the next upload
        // must clean it up instead of stranding it (ship review #48 —
        // previously pinned for signatures only).
        $legacy = "profile-photos/{$this->user->id}.png";
        Storage::disk('local')->put($legacy, 'legacy-bytes');
        $this->user->update(['photo_path' => $legacy]);

        $this->upload(UploadedFile::fake()->image('foto.png', 300, 300))->assertOk();

        $new = $this->user->fresh()->photo_path;
        $this->assertNotSame($legacy, $new);
        Storage::disk('local')->assertExists($new);
        Storage::disk('local')->assertMissing($legacy);
        $this->assertSame([$new], Storage::disk('local')->files('profile-photos'));
    }

    public function test_upload_logs_a_dangling_pointer_as_info_not_warning(): void
    {
        // The replace path's dangling branch: same classification rule as
        // the delete path, pinned so a regression back to the warning
        // channel fails loudly (ship review #48 — 4 of 5 dangling call
        // sites had no test).
        Log::spy();
        $this->user->update(['photo_path' => "profile-photos/{$this->user->id}.png"]);
        Storage::disk('local')->assertMissing("profile-photos/{$this->user->id}.png");

        $this->upload(UploadedFile::fake()->image('foto.png', 32, 32))->assertOk();

        Log::shouldHaveReceived('info')
            ->withArgs(fn (string $message, array $context) => $message === 'profile_photos.replace.dangling_pointer'
                && $context['user_id'] === $this->user->id);
        Log::shouldNotHaveReceived('warning');
    }

    public function test_tampered_traversal_photo_path_is_not_streamed(): void
    {
        Storage::disk('local')->put('outside-secret.txt', 'RAHASIA');
        $this->user->update(['photo_path' => 'profile-photos/../outside-secret.txt']);

        Sanctum::actingAs($this->user);

        $this->get('/api/profile-photos/'.$this->user->id)->assertNotFound();
    }

    public function test_missing_file_is_rejected(): void
    {
        $res = $this->actingAs(Sanctum::actingAs($this->user))
            ->postJson('/api/profile/photo', []);

        $res->assertStatus(422)
            ->assertJsonValidationErrors('photo')
            ->assertJsonPath('errors.photo.0', 'File foto profil wajib diunggah.');
    }

    public function test_non_file_photo_input_is_rejected_without_a_server_error(): void
    {
        $res = $this->actingAs(Sanctum::actingAs($this->user))
            ->postJson('/api/profile/photo', ['photo' => 'bukan-file']);

        $res->assertStatus(422)
            ->assertJsonValidationErrors('photo');
        $this->assertNull($this->user->fresh()->photo_path);
    }
}
