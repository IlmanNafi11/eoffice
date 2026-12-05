<?php

namespace Tests\Feature\Http;

use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * Contract pins for `GET /api/admin/wfh/monitoring/teams/{team}` (ship
 * review #49/#50). The spec is the frontend's contract source, so the
 * route-constraint and error-precedence behaviour the server actually
 * exhibits must be visible here — otherwise a consumer cannot tell a 404
 * (malformed id) from a 403 (out of scope).
 */
class OpenApiMonitoringTeamDetailContractTest extends TestCase
{
    private const SPEC = 'postman/specs/openapi.yaml';

    private const PATH = '/api/admin/wfh/monitoring/teams/{team}';

    private function operation(): array
    {
        return Yaml::parseFile(self::SPEC)['paths'][self::PATH]['get'];
    }

    public function test_documents_every_status_the_route_can_answer(): void
    {
        $responses = $this->operation()['responses'];

        foreach (['200', '401', '403', '404', '422'] as $status) {
            $this->assertArrayHasKey($status, $responses, "status {$status} harus terdokumentasi");
        }
    }

    /**
     * The 404 exists because the router rejects malformed ids before the
     * controller types the segment as `int`. Without this note a consumer
     * reading only `403 - out of scope` would parse a 404 as a bug.
     */
    public function test_description_names_the_route_id_bounds(): void
    {
        $description = $this->operation()['description'];

        $this->assertStringContainsString('1-10 digits', $description);
        $this->assertStringContainsString("Route::pattern('team', '[0-9]{1,10}')", $description);
    }

    public function test_description_states_403_precedes_validation(): void
    {
        $this->assertStringContainsString(
            'An unknown team id answers the same 403',
            $this->operation()['description']
        );
    }
}
