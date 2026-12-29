<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooDiscountRules;

/** What the rules take off a cart. */
final readonly class Result
{
    /**
     * @param array<array-key, float> $lines discount on each line's total, by line key
     * @param array<array-key, float> $rules discount each applied rule gave, by rule key
     */
    public function __construct(
        public array $lines = [],
        public array $rules = [],
    ) {}

    public function total(): float
    {
        return array_sum($this->lines);
    }

    /** The line's unit price after the rules. */
    public function price(Line $line): float
    {
        return $line->quantity > 0 ? max(0.0, $line->price - ($this->lines[$line->key] ?? 0.0) / (float) $line->quantity) : $line->price;
    }
}
