<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooDiscountRules;

/** Values whose type nobody promises (stored options and meta, requests, filters), read with a type: one of another type counts as absent. */
final class Read
{
    public static function string(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    /** Text, or a number, true or false as PHP writes them. */
    public static function scalar(mixed $value): ?string
    {
        return is_scalar($value) ? (string) $value : null;
    }

    /** An integer that is one already. */
    public static function whole(mixed $value): ?int
    {
        return is_int($value) ? $value : null;
    }

    /** A whole number, from a number or its text; 0 for anything else. */
    public static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    /** A number that is one already, not one written as text. */
    public static function float(mixed $value): ?float
    {
        return is_int($value) || is_float($value) ? (float) $value : null;
    }

    /** @return array<array-key, mixed> the array, or an empty one */
    public static function array(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    /** @return array<array-key, int> the integers among an array's values, under their own keys */
    public static function ints(mixed $value): array
    {
        return array_filter(self::array($value), static fn(mixed $item): bool => is_int($item));
    }

    /** @return array<array-key, string> the texts among an array's values, under their own keys */
    public static function strings(mixed $value): array
    {
        return array_filter(self::array($value), static fn(mixed $item): bool => is_string($item));
    }

    /** @return array<array-key, array<array-key, mixed>> the arrays among an array's values, under their own keys */
    public static function rows(mixed $value): array
    {
        return array_filter(self::array($value), static fn(mixed $item): bool => is_array($item));
    }
}
