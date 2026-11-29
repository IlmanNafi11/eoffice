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

    public function test_spec_version_is_6_17_0(): void
    {
        $this->assertSame('6.17.0', $this->spec()['info']['version']);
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
    }
}
