<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooDiscountRules;

use InvalidArgumentException;

/** From `min` units on, the rule's adjustment by `value`. */
final readonly class Tier
{
    public function __construct(
        public int $min,
        public float $value,
    ) {
        if ($min < 1) {
            throw new InvalidArgumentException("A tier starts at 1 unit or more, got {$min}.");
        }
        if ($value < 0) {
            throw new InvalidArgumentException('A tier value is not negative.');
        }
    }
}
