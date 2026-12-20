<?php

namespace App\Services;

use App\Models\HardwarePrice;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Finds catalogue prices that look like the same material from the same
 * supplier and place (similar name, same unit), so a person can confirm before
 * a near-duplicate is created. Exact repeats are already caught on import.
 */
class PriceDuplicateFinder
{
    private const MIN_SIMILARITY = 82.0;

    /** @return Collection<int, array{price: HardwarePrice, similarity: int}> */
    public function similarTo(array $attributes, ?int $organisationId, ?int $ignoreId = null, int $limit = 3): Collection
    {
        $name = self::normalise((string) ($attributes['item_name'] ?? ''));
        if (mb_strlen($name) < 3) {
            return collect();
        }

        $firstWord = Str::before($name, ' ');

        return HardwarePrice::query()
            ->ownedBy($organisationId)
            ->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))
            ->where('item_name', 'like', '%'.addcslashes($firstWord, '%_\\').'%')
            ->limit(200)
            ->get()
            ->filter(fn (HardwarePrice $price) => self::sameText($price->unit, $attributes['unit'] ?? null)
                && self::sameText($price->supplier, $attributes['supplier'] ?? null)
                && self::sameText($price->location, $attributes['location'] ?? null))
            ->map(function (HardwarePrice $price) use ($name) {
                similar_text($name, self::normalise($price->item_name), $percent);

                return ['price' => $price, 'similarity' => (int) round($percent)];
            })
            ->filter(fn ($match) => $match['similarity'] >= self::MIN_SIMILARITY)
            ->sortByDesc('similarity')
            ->take($limit)
            ->values();
    }

    public static function normalise(string $text): string
    {
        $text = mb_strtolower($text);
        $text = preg_replace('/[^\p{L}\p{N}.]+/u', ' ', $text) ?? $text;

        return trim(preg_replace('/\s+/', ' ', $text) ?? $text);
    }

    private static function sameText(?string $a, ?string $b): bool
    {
        return self::normalise((string) $a) === self::normalise((string) $b);
    }
}
