<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooDiscountRules;

use InvalidArgumentException;

/** Tiers as text, one a line: "from quantity: value" ("10: 15"). Blank lines are skipped. */
final class TierLines
{
    /**
     * @return list<Tier>
     * @throws InvalidArgumentException naming the line that can't be read
     */
    public static function parse(string $text): array
    {
        $tiers = [];
        foreach (preg_split('/\R/', $text) ?: [] as $number => $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (preg_match('/^(\d+)\s*:\s*(\d+(?:\.\d+)?)$/', $line, $match) !== 1) {
                throw new InvalidArgumentException(sprintf('tier line %d, "%s": expected "from quantity: value".', $number + 1, $line));
            }
            $tiers[] = new Tier((int) $match[1], (float) $match[2]);
        }

        return $tiers;
    }

    /** @param list<Tier> $tiers */
    public static function format(array $tiers): string
    {
        return implode("\n", array_map(static fn(Tier $tier): string => $tier->min . ': ' . (string) $tier->value, $tiers));
    }
}
