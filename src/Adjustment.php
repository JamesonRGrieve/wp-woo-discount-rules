<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooDiscountRules;

/** How a rule changes a price. */
enum Adjustment: string
{
    /** Takes a percentage off (100 makes it free). */
    case Percent = 'percent';
    /** Takes an amount off. */
    case AmountOff = 'amount_off';
    /** Sets the price (never raises it). */
    case FixedPrice = 'fixed_price';

    /** The new price: never below zero, never above the price it started from. */
    public function apply(float $price, float $value): float
    {
        $new = match ($this) {
            self::Percent => $price * (1.0 - min(100.0, $value) / 100.0),
            self::AmountOff => $price - $value,
            self::FixedPrice => $value,
        };

        return max(0.0, min($price, $new));
    }
}
