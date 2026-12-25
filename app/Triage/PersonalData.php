<?php

namespace App\Triage;

use RuntimeException;

/**
 * Hides email addresses and phone numbers. Names, addresses and other numbers stay readable.
 */
final class PersonalData
{
    private const array PATTERNS = [
        // Every part keeps what it matched (++), so a long text can neither slow this down nor make it fail.
        '/(?<![\p{L}\p{N}._%+\'-])[\p{L}\p{N}._%+\'-]++@[\p{L}\p{N}-]++(?:\.[\p{L}\p{N}-]++)++/u' => '[email]',
        // Starts with +, ( or 0 and has 7 to 16 digits, but is not a date like 01.12.2026.
        '~(?<![\p{L}\p{N}])(?!\d{2}([./-])\d{2}\1\d{4})(?:\+|\(|0)(?:[\h()./–-]{0,3}\d){6,15}(?![\p{L}\p{N}])~u' => '[phone]',
        // 555-123-4567
        '/(?<![\p{L}\p{N}])\d{3}[\h.-]\d{3}[\h.-]\d{4}(?![\p{L}\p{N}])/u' => '[phone]',
    ];

    public static function mask(string $text): string
    {
        return preg_replace(array_keys(self::PATTERNS), array_values(self::PATTERNS), $text)
            ?? throw new RuntimeException('The text could not be masked: '.preg_last_error_msg());
    }
}
