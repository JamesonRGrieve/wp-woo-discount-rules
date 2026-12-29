<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooDiscountRules;

/** A cart line as the engine sees it: what it is and its unit price before any rule. */
final readonly class Line
{
    /**
     * @param int $parentId the variable product of a variation, else 0
     * @param list<int> $categoryIds
     * @param list<int> $same other IDs of the same goods (translations)
     */
    public function __construct(
        public string $key,
        public int $productId,
        public int $parentId,
        public array $categoryIds,
        public int $quantity,
        public float $price,
        public array $same = [],
    ) {}

    public function total(): float
    {
        return $this->price * (float) $this->quantity;
    }
}
