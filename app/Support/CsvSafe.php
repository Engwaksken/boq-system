<?php

namespace App\Support;

/**
 * Protects CSV files opened in a spreadsheet: a text cell starting with = + - @
 * (after optional whitespace or control characters) would otherwise run as a
 * formula. Numbers are left as they are so they stay numeric.
 */
final class CsvSafe
{
    public static function cell(mixed $value): mixed
    {
        if (! is_string($value) || $value === '' || is_numeric($value)) {
            return $value;
        }

        return preg_match('/^[\s\x00-\x1F]*[=+@-]/u', $value) ? "'".$value : $value;
    }

    /** @param  array<int, mixed>  $row */
    public static function row(array $row): array
    {
        return array_map([self::class, 'cell'], $row);
    }
}
