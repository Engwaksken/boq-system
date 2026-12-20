<?php

namespace App\Support;

/**
 * Like-for-like unit basis for comparing prices (config/units.php).
 */
final class Units
{
    /**
     * The family, base unit and factor for a unit, or null when it cannot be
     * converted. A packaged unit (bag, tin…) uses the mass or volume stated in
     * its specification, and says so in 'assumption'.
     *
     * @return array{family: string, base: string, factor: float, assumption: ?string}|null
     */
    public static function basis(?string $unit, ?string $specification = null): ?array
    {
        $key = self::key($unit);
        if ($key === '') {
            return null;
        }

        foreach (config('units.families', []) as $family => $definition) {
            foreach ($definition['units'] as $name => $factor) {
                if (self::key($name) === $key) {
                    return ['family' => $family, 'base' => $definition['base'], 'factor' => (float) $factor, 'assumption' => null];
                }
            }
        }

        if (in_array($key, array_map([self::class, 'key'], config('units.packaged', [])), true)
            && preg_match('/(\d+(?:[.,]\d+)?)\s*(kg|g|t|l|litre|liter|ltr)\b/i', (string) $specification, $m)) {
            $size = (float) str_replace(',', '.', $m[1]);
            $inner = self::basis($m[2]);
            if ($inner && $size > 0) {
                return [
                    'family' => $inner['family'],
                    'base' => $inner['base'],
                    'factor' => $size * $inner['factor'],
                    'assumption' => sprintf('1 %s = %s %s (from the specification)', trim((string) $unit), rtrim(rtrim(number_format($size, 3, '.', ''), '0'), '.'), strtolower($m[2])),
                ];
            }
        }

        return null;
    }

    private static function key(?string $unit): string
    {
        $key = mb_strtolower(trim((string) $unit));
        $key = str_replace(['.', '^2', '^3', 'sq.'], ['', '2', '3', 'sq'], $key);
        $key = preg_replace('/\s+/', ' ', $key) ?? $key;

        // Plural forms: "bags" → "bag", but keep units like "pcs" or "kgs" listed explicitly.
        if (mb_strlen($key) > 3 && str_ends_with($key, 's') && ! str_ends_with($key, 'ss')) {
            $singular = mb_substr($key, 0, -1);
            foreach (config('units.families', []) as $definition) {
                if (array_key_exists($singular, $definition['units'])) {
                    return $singular;
                }
            }
            if (in_array($singular, config('units.packaged', []), true)) {
                return $singular;
            }
        }

        return $key;
    }
}
