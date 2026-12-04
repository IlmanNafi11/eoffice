<?php

namespace Tests\Feature\Http;

use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

class OpenApiProfilePhotoContractTest extends TestCase
{
    private const SPEC = 'postman/specs/openapi.yaml';

    private function spec(): array
    {
        return Yaml::parseFile(self::SPEC);
    }

    public function test_spec_version_is_6_18_0(): void
    {
        $this->assertSame('6.18.0', $this->spec()['info']['version']);
    }

    public function test_update_profile_request_schema_has_no_position(): void
    {
        $schema = $this->spec()['components']['schemas']['UpdateProfileRequest'];

        $this->assertArrayNotHasKey('position', $schema['properties']);
        $this->assertArrayNotHasKey('position', $schema['example']);
        $this->assertSame(['phone', 'rank'], array_keys($schema['properties']));
    }

    public function test_update_profile_documents_position_rejection(): void
    {
        $responses = $this->spec()['paths']['/api/profile']['put']['responses'];

        $this->assertArrayHasKey('422', $responses);
        $rejected = $responses['422']['content']['application/json']['examples']['position_rejected'];
        $this->assertSame(
            'Jabatan diatur oleh admin dan tidak dapat diubah mandiri.',
            $rejected['value']['message']
        );
    }

    public function test_delete_photo_response_declares_nullable_photo_url(): void
    {
        $schema = $this->spec()['paths']['/api/profile/photo']['delete']['responses']['200']['content']['application/json']['schema'];

        $this->assertContains('data', $schema['required']);
        $this->assertTrue($schema['properties']['data']['nullable']);
        $this->assertContains('photo_url', $schema['properties']['data']['required']);
        $this->assertSame('string', $schema['properties']['data']['properties']['photo_url']['type']);
        $this->assertTrue($schema['properties']['data']['properties']['photo_url']['nullable']);
    }

    public function test_auth_user_and_profile_data_declare_nullable_photo_url(): void
    {
        $schemas = $this->spec()['components']['schemas'];

        foreach (['AuthUser', 'ProfileData'] as $name) {
            $schema = $schemas[$name];
            $this->assertArrayHasKey('photo_url', $schema['properties'], "{$name} harus memuat photo_url");
            $this->assertSame('string', $schema['properties']['photo_url']['type']);
            $this->assertTrue($schema['properties']['photo_url']['nullable']);
            $this->assertSame('uri', $schema['properties']['photo_url']['format']);
            $this->assertArrayHasKey('photo_url', $schema['example'], "contoh {$name} harus memuat photo_url");
        }
    }

    public function test_profile_photo_upload_response_schema_exists(): void
    {
        $schema = $this->spec()['components']['schemas']['ProfilePhotoUploadResponse'];

        $this->assertSame('object', $schema['type']);
        $this->assertContains('success', $schema['required']);
        $this->assertContains('message', $schema['required']);
        $this->assertContains('data', $schema['required']);
        $this->assertContains('photo_url', $schema['properties']['data']['required']);
        $this->assertSame('uri', $schema['properties']['data']['properties']['photo_url']['format']);
    }

    public function test_profile_photo_paths_are_documented_with_bearer_security(): void
    {
        $paths = $this->spec()['paths'];

        foreach ([
            '/api/profile/photo' => ['post', 'delete'],
            '/api/profile-photos/{user}' => ['get'],
        ] as $path => $methods) {
            $this->assertArrayHasKey($path, $paths, "{$path} harus terdokumentasi");

            foreach ($methods as $method) {
                $this->assertArrayHasKey($method, $paths[$path], "{$method} {$path} harus terdokumentasi");
                $this->assertSame('Profile', $paths[$path][$method]['tags'][0]);
                $this->assertSame([['bearerAuth' => []]], $paths[$path][$method]['security']);
                $this->assertArrayHasKey('401', $paths[$path][$method]['responses']);
            }
        }

        $stream = $paths['/api/profile-photos/{user}']['get'];
        $this->assertSame('#/components/parameters/UserIdPath', $stream['parameters'][0]['$ref']);
        $this->assertArrayHasKey('200', $stream['responses']);
        $this->assertArrayHasKey('403', $stream['responses']);
        $this->assertArrayHasKey('404', $stream['responses']);

        // New delete ops (ship review #41): both sit in the
        // `auth:sanctum` + `password.changed` group, so 403 is reachable, and
        // both share the 60/min `api` bucket, so 429 is too. The contract
        // must not document 401 as the only non-happy path.
        foreach (['/api/profile/signature', '/api/profile/photo'] as $path) {
            $delete = $paths[$path]['delete'];
            $this->assertArrayHasKey('200', $delete['responses'], "{$path} delete 200");
            $this->assertArrayHasKey('403', $delete['responses'], "{$path} delete 403");
            $this->assertArrayHasKey('429', $delete['responses'], "{$path} delete 429");
        }

        $deleteSignature = $paths['/api/profile/signature']['delete'];
        $schema = $deleteSignature['responses']['200']['content']['application/json']['schema'];
        $this->assertTrue($schema['properties']['data']['nullable']);
        $this->assertTrue($schema['properties']['data']['properties']['signature_url']['nullable']);
        $this->assertSame('Tanda tangan berhasil dihapus.', $schema['properties']['message']['example']);

        // POST takes the same per-user lock (409) and sits behind the same
        // `password.changed` group (403), and the new dedicated 10/min
        // bucket makes 429 *more* likely on POST than before — the contract
        // must document all three on POST too, not only on DELETE (ship
        // review #41).
        $uploadSignature = $paths['/api/profile/signature']['post'];
        foreach (['200', '403', '409', '429'] as $status) {
            $this->assertArrayHasKey(
                $status,
                $uploadSignature['responses'],
                "POST /api/profile/signature must document {$status}",
            );
        }
        // Handler maps LockTimeoutException to a generic "data Anda" message
        // (the same per-user lock guards photo uploads), so the examples must
        // pin that exact string on both verbs.
        $this->assertSame(
            'Sedang ada proses lain pada data Anda. Coba beberapa saat lagi.',
            $uploadSignature['responses']['409']['content']['application/json']['example']['message'],
        );
        $this->assertSame(
            'Sedang ada proses lain pada data Anda. Coba beberapa saat lagi.',
            $deleteSignature['responses']['409']['content']['application/json']['example']['message'],
        );
    }

    public function test_photo_verbs_document_the_per_user_lock_409(): void
    {
        $paths = $this->spec()['paths'];

        // Photo verbs take the same per-user lock as signatures (ship
        // review #44 R3): 409 is reachable on both and must be documented,
        // not only on the signature twin.
        foreach (['post', 'delete'] as $method) {
            $photo = $paths['/api/profile/photo'][$method];
            $this->assertArrayHasKey('409', $photo['responses'], "{$method} /api/profile/photo must document 409");
            $this->assertSame(
                'Sedang ada proses lain pada data Anda. Coba beberapa saat lagi.',
                $photo['responses']['409']['content']['application/json']['example']['message'],
            );
        }
    }

    public function test_photo_post_documents_the_password_gate_and_dedicated_bucket(): void
    {
        // Ship review #46 R3: photo POST sits behind the same
        // `password.changed` group (403) and the same dedicated 10/min
        // bucket (429) as its signature twin — the contract must document
        // both, not leave the pair drifted.
        $post = $this->spec()['paths']['/api/profile/photo']['post'];

        foreach (['403', '429'] as $status) {
            $this->assertArrayHasKey(
                $status,
                $post['responses'],
                "POST /api/profile/photo must document {$status}",
            );
        }
        $this->assertSame(
            'Password harus diubah sebelum mengakses fitur ini.',
            $post['responses']['403']['content']['application/json']['example']['message'],
        );
    }

    public function test_update_profile_documents_the_password_gate_403(): void
    {
        $this->assertArrayHasKey(
            '403',
            $this->spec()['paths']['/api/profile']['put']['responses'],
        );
    }

    public function test_signature_read_path_is_documented(): void
    {
        // Ship review #46: schema examples advertise the signatures.show
        // URL, but the path itself was missing from the contract entirely.
        $stream = $this->spec()['paths']['/api/signatures/{user}']['get'];

        $this->assertSame('#/components/parameters/UserIdPath', $stream['parameters'][0]['$ref']);
        foreach (['200', '401', '403', '404'] as $status) {
            $this->assertArrayHasKey($status, $stream['responses']);
        }
        $this->assertSame(
            'Tanda tangan tidak ditemukan.',
            $stream['responses']['404']['content']['application/json']['example']['message'],
        );
    }
}
