<?php

namespace App\Support;

use NumberFormatter;

/**
 * Shared presentation formatter for financial amounts.
 */
final class CurrencyFormatter
{
    /**
     * Format a stored amount as Indonesian Rupiah for display.
     *
     * Empty and non-numeric values render as an em dash rather than "Rp 0,00",
     * which would misrepresent missing data as a real amount.
     */
    public static function rupiah(int|float|string|null $amount): string
    {
        if ($amount === null || $amount === '') {
            return '—';
        }

        if (is_string($amount) && ! is_numeric($amount)) {
            return '—';
        }

        $formatter = new NumberFormatter('id_ID', NumberFormatter::CURRENCY);
        $formatted = $formatter->formatCurrency((float) $amount, 'IDR');

        if ($formatted === false) {
            return '—';
        }

        return str_replace("\u{00A0}", ' ', $formatted);
    }
}
