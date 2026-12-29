<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooDiscountRules;

use DateTimeImmutable;

/** Who is buying, when, with which coupons, and how often each rule has been used. */
final readonly class Context
{
    /** @var list<string> */
    public array $coupons;

    /**
     * @param DateTimeImmutable $now in the shop's time zone, whose clock a rule's times of the week go by
     * @param list<string> $roles
     * @param list<string> $segments
     * @param list<string> $coupons codes on the cart
     * @param array<array-key, int> $used each rule's uses so far, by rule key
     * @param array<array-key, int> $usedByCustomer this customer's uses of each rule, by rule key
     */
    public function __construct(
        public DateTimeImmutable $now,
        public int $customerId = 0,
        public array $roles = [],
        public array $segments = [],
        array $coupons = [],
        public array $used = [],
        public array $usedByCustomer = [],
        public int $decimals = 2,
    ) {
        $this->coupons = array_values(array_unique(array_map(strtolower(...), $coupons)));
    }
}
