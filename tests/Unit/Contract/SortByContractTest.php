<?php

namespace Tests\Unit\Contract;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * Sort-by module (Task 16): every list operation that implements server-side
 * sorting must publish `sort` (whitelisted column) and `direction`
 * (`asc`|`desc`) in the committed OpenAPI contract, so the documented
 * contract cannot drift from the controller whitelists.
 */
class SortByContractTest extends TestCase
{
    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function sortableOperations(): array
    {
        return [
            'personal WFH reports' => ['/api/wfh/reports', ['report_date', 'status']],
            'admin WFH monitoring' => ['/api/admin/wfh/reports', ['report_date', 'status']],
            'team reports' => ['/api/admin/wfh/team-reports', ['report_date']],
            'change packages' => ['/api/changes', ['status']],
            'admin users' => ['/api/admin/users', ['name']],
            'organization teams' => ['/api/admin/organization/teams', ['name']],
            'team detail' => ['/api/admin/organization/teams/{team}', ['name']],
            'team members' => ['/api/admin/organization/teams/{team}/members', ['name']],
        ];
    }

    #[DataProvider('sortableOperations')]
    public function test_list_operation_publishes_sort_and_direction(string $path, array $columns): void
    {
        $params = $this->queryParameters($path);

        $sort = $params['sort'] ?? null;
        $this->assertNotNull($sort, "GET {$path} must document a `sort` query param.");
        $this->assertSame('string', $sort['schema']['type'] ?? null);
        // The published enum must EQUAL the controller whitelist: a column
        // missing from the contract and a contract claiming an extra column
        // are both contract drift.
        $this->assertSame(
            $columns,
            $sort['schema']['enum'] ?? null,
            "GET {$path} `sort` enum must exactly match the controller whitelist.",
        );
        foreach ($columns as $column) {
            $this->assertStringContainsString(
                $column,
                (string) ($sort['description'] ?? ''),
                "GET {$path} must name whitelisted column `{$column}`.",
            );
        }

        $direction = $params['direction'] ?? null;
        $this->assertNotNull($direction, "GET {$path} must document a `direction` query param.");
        $this->assertSame(['asc', 'desc'], $direction['schema']['enum'] ?? null, "GET {$path} `direction` enum must be asc|desc.");
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function queryParameters(string $path): array
    {
        $spec = Yaml::parseFile(base_path('postman/specs/openapi.yaml'));
        $operation = $spec['paths'][$path]['get'] ?? null;
        $this->assertIsArray($operation, "GET {$path} is missing from the OpenAPI contract.");

        $params = [];
        foreach ($operation['parameters'] ?? [] as $param) {
            if (isset($param['$ref'])) {
                $param = $spec['components']['parameters'][basename($param['$ref'])] ?? [];
            }
            if (($param['in'] ?? null) === 'query') {
                $params[$param['name']] = $param;
            }
        }

        return $params;
    }
}
