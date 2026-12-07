<?php

// Decimal-safe money arithmetic without the BCMath extension.
//
// All monetary values in the application are DECIMAL(12,2) — at most
// 10 integer digits and 2 fraction digits. Internally every value is
// converted to integer minor units (pesewas), so comparisons and
// subtraction are exact integer operations. No floating-point math
// is ever used for money.
//
// Precision/overflow: DECIMAL(12,2) max is 9,999,999,999.99 →
// 999,999,999,999 cents, far below PHP_INT_MAX (9.2×10^18) on 64-bit.
// The parser accepts up to 10 integer digits + 2 fraction digits,
// matching the column definition.
final class Money
{
    /**
     * Parse a decimal string into integer cents.
     *
     * Accepts: "123", "123.4", "123.45", "-5.25". Up to 6 fraction
     * digits are allowed, but any digits beyond the second must be
     * zero — this accommodates MySQL SUM()/AVG() output such as
     * "100.0000" while still rejecting genuine sub-cent precision.
     * Rejects empty strings, exponent notation, thousands separators,
     * signs other than '-', and values exceeding DECIMAL(12,2)
     * integer precision.
     *
     * @throws InvalidArgumentException on malformed input.
     */
    public static function cents(string $value): int
    {
        $value = trim($value);

        if (!preg_match('/^-?\d{1,10}(\.\d{1,6})?$/', $value)) {
            throw new InvalidArgumentException(
                'Invalid monetary value.'
            );
        }

        $negative = str_starts_with($value, '-');
        $unsigned = $negative ? substr($value, 1) : $value;

        $dot = strpos($unsigned, '.');
        $units = $dot === false
            ? $unsigned
            : substr($unsigned, 0, $dot);
        $frac = $dot === false
            ? ''
            : substr($unsigned, $dot + 1);

        // Digits beyond the cents place must all be zero, otherwise
        // the value carries sub-cent precision we refuse to guess at.
        if (strlen($frac) > 2
            && preg_match('/[1-9]/', substr($frac, 2)) === 1) {
            throw new InvalidArgumentException(
                'Invalid monetary value.'
            );
        }

        $fracCents = str_pad(substr($frac, 0, 2), 2, '0');
        $cents = ((int) $units * 100) + (int) $fracCents;

        return $negative ? -$cents : $cents;
    }

    /**
     * Compare two decimal strings exactly.
     *
     * @return int -1, 0 or 1 (a <=> b in cents).
     * @throws InvalidArgumentException on malformed input.
     */
    public static function compare(string $a, string $b): int
    {
        return self::cents($a) <=> self::cents($b);
    }

    /**
     * Subtract two decimal strings, returning a normalized
     * "units.frac" string with exactly 2 fraction digits.
     *
     * @throws InvalidArgumentException on malformed input.
     */
    public static function sub(string $a, string $b): string
    {
        return self::format(self::cents($a) - self::cents($b));
    }

    /**
     * Format integer cents as a decimal string with exactly 2
     * fraction digits, e.g. 12345 → "123.45", -50 → "-0.50".
     */
    public static function format(int $cents): string
    {
        $sign = $cents < 0 ? '-' : '';
        $abs = abs($cents);

        return $sign
            . intdiv($abs, 100) . '.'
            . str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
    }
}
