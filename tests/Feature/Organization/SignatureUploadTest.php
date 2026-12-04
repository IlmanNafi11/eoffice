<?php

namespace Tests\Feature\Organization;

use App\Models\Field;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Testing\MimeType;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * POST /api/profile/signature (ship review #13: endpoint ini tanpa test sama
 * sekali). Kontrak UploadSignatureRequest:
 * - `mimes:png,jpg,jpeg` (sniff isi, bukan ekstensi),
 * - `max:2048` KB → pesan "Ukuran file maksimal 2MB.",
 * - `dimensions:max_width=2000,max_height=2000` → pesan dimensi,
 * - integritas byte sebelum GD (ship review #41/#43): deklarasi piksel di
 *   atas PdfImage::maxDecodedPixels() → "Gambar terlalu besar untuk
 *   diproses."; stream terpotong (PNG tanpa IEND, JPEG tanpa EOI) →
 *   "Format tanda tangan tidak didukung.",
 * - sukses → envelope ok + `signature_url`, berkas dinormalisasi service.
 */
class SignatureUploadTest extends TestCase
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
            ->postJson('/api/profile/signature', ['signature' => $file]);
    }

    /**
     * `UploadedFile::fake()` melaporkan ekstensi dari NAMA file
     * (`Illuminate\Http\Testing\File::$guessExtension`), sehingga `mimes` lolos
     * untuk nama .png apa pun. Untuk membuktikan sniff isi, pakai
     * Symfony UploadedFile nyata yang `guessExtension()`-nya membaca bytes +
     * `symfony/mime` (jalur yang sama dengan request produksi).
     */
    private function realUpload(string $bytes, string $name, string $clientMime): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'sig');
        file_put_contents($path, $bytes);
        $this->app->terminating(fn () => @unlink($path));

        return new UploadedFile($path, $name, $clientMime, null, true);
    }

    public function test_valid_png_signature_is_accepted_and_persists(): void
    {
        Storage::fake('local');

        $res = $this->upload(UploadedFile::fake()->image('ttd.png', 300, 100));

        $res->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Tanda tangan berhasil diunggah.')
            ->assertJsonStructure(['data' => ['signature_url']]);

        $user = $this->user->fresh();
        $this->assertNotNull($user->signature_path);
        Storage::disk('local')->assertExists($user->signature_path);
    }

    public function test_content_sniffing_rejects_php_disguised_as_png(): void
    {
        // Isi PHP murni dengan ekstensi .png: server harus menolak
        // (mimes sniff isi via guessExtension) — bukan mengandalkan nama.
        $file = $this->realUpload('<?php echo 1;', 'evil.png', 'image/png');

        $res = $this->upload($file);

        // `image` (getimagesize) menolak lebih dulu untuk isi non-gambar,
        // jadi pesannya boleh dari `image` atau `mimes` — yang dikunci test
        // adalah: nama .png palsu TIDAK membawa berkas ke service normalisasi.
        $res->assertStatus(422)
            ->assertJsonValidationErrors('signature');
        $this->assertContains($res->json('errors.signature.0'), [
            'File harus berupa gambar.',
            'Format file harus PNG, JPG, atau JPEG.',
        ]);
    }

    public function test_oversized_file_is_rejected_with_indonesian_message(): void
    {
        // 3MB > max:2048KB — pesan kustom server wajib terkunci (drift copy
        // client pre-check vs server tidak boleh lolos senyap).
        $res = $this->upload(UploadedFile::fake()->create(
            'ttd.png',
            3 * 1024,
            MimeType::from('ttd.png'),
        ));

        $res->assertStatus(422)
            ->assertJsonValidationErrors('signature')
            ->assertJsonPath('errors.signature.0', 'Ukuran file maksimal 2MB.');
        // `bail` stops at the first failure: the custom pre-decode rule
        // must not add a second message on top of the size one (ship
        // review #44 Low).
        $this->assertSame(['Ukuran file maksimal 2MB.'], $res->json('errors.signature'));
    }

    public function test_size_boundary_2048_passes_and_2049_fails(): void
    {
        // Ship review #48: `max:2048` (KB) is a boundary, not a magic
        // literal — pin BOTH sides like the 2000px guard. The fixture is a
        // real PNG padded after IEND: `fake()->create()` produces non-image
        // bytes that the pre-decode guard would reject before the size rule.
        $png = imagecreatetruecolor(32, 32);
        ob_start();
        imagepng($png);
        $base = (string) ob_get_clean();

        $this->upload(UploadedFile::fake()->createWithContent(
            'ttd.png',
            str_pad($base, 2048 * 1024, "\0"),
        ))->assertOk();

        $this->upload(UploadedFile::fake()->createWithContent(
            'ttd.png',
            str_pad($base, 2049 * 1024, "\0"),
        ))->assertStatus(422)
            ->assertJsonPath('errors.signature.0', 'Ukuran file maksimal 2MB.');
    }

    public function test_dimensions_over_2000px_are_rejected(): void
    {
        $res = $this->upload(UploadedFile::fake()->image('ttd.png', 2400, 100));

        $res->assertStatus(422)
            ->assertJsonValidationErrors('signature')
            ->assertJsonPath('errors.signature.0', 'Dimensi gambar maksimal 2000x2000 pixel.');
    }

    public function test_dimension_boundary_2000_passes_and_2001_fails(): void
    {
        // The guard compares `>` 2000, not `>=`: pin BOTH sides of the
        // boundary, because an accidental flip keeps every far-over-limit
        // fixture green (ship review #46 H5; the photo twin already did).
        Storage::fake('local');

        $this->upload(UploadedFile::fake()->image('ttd.png', 2000, 2000))
            ->assertOk();

        $this->upload(UploadedFile::fake()->image('ttd.png', 2001, 2001))
            ->assertStatus(422)
            ->assertJsonPath('errors.signature.0', 'Dimensi gambar maksimal 2000x2000 pixel.');
    }

    public function test_missing_file_is_rejected(): void
    {
        $res = $this->actingAs(Sanctum::actingAs($this->user))
            ->postJson('/api/profile/signature', []);

        $res->assertStatus(422)
            ->assertJsonValidationErrors('signature')
            ->assertJsonPath('errors.signature.0', 'File tanda tangan wajib diunggah.');
    }

    public function test_fake_header_pixel_bomb_is_rejected_without_writing_a_file(): void
    {
        // HTTP-level mirror of the photo-path guard (ship review #41 M-Sec):
        // a claimed 5000x5000 header must die in the FormRequest, never
        // reach Intervention and never write bytes.
        Storage::fake('local');

        $bytes = "\x89PNG\r\n\x1a\n"
            .pack('N', 13).'IHDR'
            .pack('NNCCCCC', 5000, 5000, 8, 6, 0, 0, 0)
            .pack('N', 0);
        $file = $this->realUpload($bytes, 'bom.png', 'image/png');

        $res = $this->upload($file);

        $res->assertStatus(422)
            ->assertJsonValidationErrors('signature')
            ->assertJsonPath('errors.signature.0', 'Gambar terlalu besar untuk diproses.');
        $this->assertSame([], Storage::disk('local')->files('signatures'));
        $this->assertNull($this->user->fresh()->signature_path);
    }

    public function test_truncated_png_stream_is_rejected_with_422_and_writes_nothing(): void
    {
        // Signature + IHDR only: getimagesize() returns a header without
        // usable dimensions for some builds, so the ImageStructure check and
        // the dimension guard must reject it before GD (a 500 here would be
        // the CPU-amplification loop ship review #41 closed).
        Storage::fake('local');

        $bytes = "\x89PNG\r\n\x1a\n"
            .pack('N', 13).'IHDR'
            .pack('NNCCCCC', 2, 2, 8, 6, 0, 0, 0)
            .pack('N', 0);
        $file = $this->realUpload($bytes, 'truncated.png', 'image/png');

        $res = $this->upload($file);

        $res->assertStatus(422)
            ->assertJsonValidationErrors('signature');
        $this->assertSame([], Storage::disk('local')->files('signatures'));
        $this->assertNull($this->user->fresh()->signature_path);
    }

    public function test_password_change_gate_answers_403_on_upload(): void
    {
        // The route group carries `password.changed`; the contract documents
        // 403 on POST (ship review #41) — pin it behaviorally.
        Storage::fake('local');
        $this->user->update(['must_change_password' => true]);

        $res = $this->upload(UploadedFile::fake()->image('sig.png', 300, 100));

        $res->assertStatus(403)
            ->assertJsonPath('message', 'Password harus diubah sebelum mengakses fitur ini.');
        $this->assertNull($this->user->fresh()->signature_path);
        $this->assertSame([], Storage::disk('local')->files('signatures'));
    }
}
