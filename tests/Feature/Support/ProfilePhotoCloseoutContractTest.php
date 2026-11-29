<?php

namespace Tests\Feature\Support;

use Tests\TestCase;

class ProfilePhotoCloseoutContractTest extends TestCase
{
    public function test_changelog_and_capability_map_record_both_initiative_modules(): void
    {
        $changelog = file_get_contents(base_path('CHANGELOG.md'));
        $map = file_get_contents(base_path('CAPABILITY-MAP.md'));

        $this->assertNotFalse($changelog, 'CHANGELOG.md harus ada.');
        $this->assertNotFalse($map, 'CAPABILITY-MAP.md harus ada.');

        foreach (['profile-photo', 'webp-evaluation'] as $module) {
            $this->assertStringContainsString($module, $changelog, "CHANGELOG belum mencatat {$module}.");
            $this->assertStringContainsString($module, $map, "CAPABILITY-MAP belum mencatat {$module}.");
        }
    }
}
