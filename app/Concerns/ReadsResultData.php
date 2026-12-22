<?php

namespace App\Concerns;

/**
 * Reads the fields a node reports in a result's data, keeping each only when it has the type and
 * size its column takes. A wrong type made the row's save throw inside its completion handler, and
 * the backup it described stayed "running" for good (audit A-55).
 */
trait ReadsResultData
{
    private static function resultCount(mixed $value): ?int
    {
        return is_int($value) && $value >= 0 ? $value : null;
    }

    private static function resultText(mixed $value, int $maxLength): ?string
    {
        return is_string($value) && mb_strlen($value) <= $maxLength ? $value : null;
    }

    /**
     * @return array<array-key, mixed>|null
     */
    private static function resultArray(mixed $value): ?array
    {
        return is_array($value) ? $value : null;
    }

    /**
     * @return list<string>|null
     */
    private static function resultStrings(mixed $value): ?array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            return null;
        }

        foreach ($value as $item) {
            if (! is_string($item)) {
                return null;
            }
        }

        return $value;
    }
}
