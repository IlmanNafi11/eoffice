<?php

namespace Tests\Unit\Support;

use App\Support\CurrencyFormatter;
use PHPUnit\Framework\TestCase;

class CurrencyFormatterTest extends TestCase
{
    public function test_formats_a_decimal_string_with_indonesian_separators(): void
    {
        $this->assertSame('Rp 15.000.000,00', CurrencyFormatter::rupiah('15000000.00'));
    }

    public function test_formats_an_integer_value(): void
    {
        $this->assertSame('Rp 1.000.000,00', CurrencyFormatter::rupiah(1000000));
    }

    public function test_preserves_cents_from_a_numeric_string(): void
    {
        $this->assertSame('Rp 1.234.567,50', CurrencyFormatter::rupiah('1234567.5'));
    }

    public function test_returns_an_em_dash_for_empty_values(): void
    {
        $this->assertSame('—', CurrencyFormatter::rupiah(null));
        $this->assertSame('—', CurrencyFormatter::rupiah(''));
    }

    public function test_returns_an_em_dash_for_a_non_numeric_value(): void
    {
        $this->assertSame('—', CurrencyFormatter::rupiah('not-a-number'));
    }
}
