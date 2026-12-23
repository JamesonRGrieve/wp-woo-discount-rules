<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooDiscountRules;

/** What a rule discounts. */
enum Effect: string
{
    /** Each unit of the matching items, by the rule's adjustment. */
    case Product = 'product';
    /** The matching items' subtotal: a percentage, or an amount spread across them. */
    case Order = 'order';
    /** Buy `buy` matching units, get `get` units (the cheapest) adjusted. */
    case BuyXGetY = 'buy_x_get_y';
    /** Every matching unit at the tier the matching quantity reaches. */
    case Bulk = 'bulk';
    /** Each matching unit at the tier its own position reaches (units 1–4 at one price, 5–9 at the next…). */
    case Tiered = 'tiered';
    /** The shipping cost, on the rule's methods and zones (100% off is free shipping). */
    case Shipping = 'shipping';
    /** The product's own price, wherever it is shown or sold (a catalog price rule). */
    case Catalog = 'catalog';

    /** Whether it discounts cart lines (rather than shipping or the catalog price). */
    public function onLines(): bool
    {
        return $this !== self::Shipping && $this !== self::Catalog;
    }
}
