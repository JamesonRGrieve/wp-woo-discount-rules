<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooDiscountRules;

/**
 * How a rule combines with WooCommerce coupons. Rules always apply first; coupons then apply to the discounted
 * prices.
 */
enum CouponPolicy: string
{
    /** Applies alongside any coupons. */
    case Combine = 'combine';
    /** Doesn't apply while any coupon (other than the rule's own code) is on the cart. */
    case NotWithCoupons = 'not_with_coupons';
}
