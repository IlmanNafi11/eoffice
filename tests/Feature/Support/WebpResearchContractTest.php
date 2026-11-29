<?php

namespace Tests\Feature\Support;

use Tests\TestCase;

class WebpResearchContractTest extends TestCase
{
    public function test_research_documents_every_fixture_threshold_and_a_final_verdict(): void
    {
        $research = file_get_contents(base_path('WEBP-RESEARCH.md'));
        $ledger = file_get_contents(base_path('PERF-LEDGER.md'));

        $this->assertNotFalse($research, 'WEBP-RESEARCH.md harus ada.');
        $this->assertNotFalse($ledger, 'PERF-LEDGER.md harus ada.');

        foreach ([
            'attendance' => '600×450',
            'avatar' => '256×256',
            'signature' => '2000×2000',
            'attachment' => '1600×1200',
        ] as $category => $dimensions) {
            $this->assertStringContainsString($dimensions, $research, "Fixture {$category} tidak terdokumentasi.");
        }

        foreach (['≥25%', '≥35 dB', 'alpha identik', '≤10%'] as $threshold) {
            $this->assertStringContainsString($threshold, $research, "Ambang {$threshold} tidak tercantum.");
        }

        foreach (['Ukuran', 'encode', 'PSNR', 'alpha', 'PDF'] as $measurement) {
            $this->assertStringContainsString($measurement, $research, "Pengukuran {$measurement} tidak tercantum.");
        }

        $this->assertMatchesRegularExpression('/\*\*(APLIKASIKAN|JANGAN)\*\*/', $research);
        $this->assertStringContainsString('WEBP-RESEARCH.md', $ledger);
        $this->assertStringContainsString('webp-evaluation', $ledger);
        $this->assertFileDoesNotExist(base_path('scripts/webp-probe.php'));
    }
}
