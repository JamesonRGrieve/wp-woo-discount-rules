<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooDiscountRules\Wp;

use DateTimeImmutable;
use WC_Cart;
use WC_Customer;
use WooDiscountRules\Context;
use WooDiscountRules\Read;

/** The engine's Context for the current visitor: who they are, their coupons, and how often they used each rule. */
final class Shopper
{
    public static function context(?WC_Cart $cart = null): Context
    {
        $userId = get_current_user_id();
        $user = wp_get_current_user();
        $customer = self::key();
        $held = array_fill_keys(Cart::heldHere(), 1);

        return new Context(
            new DateTimeImmutable('now', wp_timezone()),
            $userId,
            array_values(array_filter($user->roles, is_string(...))),
            Rules::segments($userId),
            array_values(Read::strings($cart?->get_applied_coupons())),
            self::without(Rules::used(), $held),
            self::without(Rules::usedBy($customer), $held),
            wc_get_price_decimals(),
        );
    }

    /**
     * @param array<array-key, int> $used
     * @param array<array-key, int> $held
     * @return array<array-key, int>
     */
    private static function without(array $used, array $held): array
    {
        foreach ($used as $rule => $uses) {
            $used[$rule] = max(0, $uses - ($held[$rule] ?? 0));
        }

        return $used;
    }

    /** Who the customer is for per-customer limits: their account, else their billing email; null while unknown. */
    public static function key(int $userId = -1, string $email = ''): ?string
    {
        $userId = $userId < 0 ? get_current_user_id() : $userId;
        if ($userId > 0) {
            return 'u:' . $userId;
        }
        if ($email === '' && function_exists('WC')) {
            /** @var WC_Customer|null $customer */
            $customer = WC()->customer;
            $email = $customer instanceof WC_Customer ? $customer->get_billing_email() : '';
        }

        return $email === '' ? null : 'e:' . hash('sha256', strtolower(trim($email)));
    }
}
