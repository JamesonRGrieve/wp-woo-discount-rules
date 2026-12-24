<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooDiscountRules\Wp;

use WC_Cart;
use WC_Order;
use WC_Product;
use WC_Shipping_Rate;
use WC_Shipping_Zones;
use WeakMap;
use WooDiscountRules\Engine;
use WooDiscountRules\Line;
use WooDiscountRules\Result;

/**
 * Applies the cart rules to cart line prices (so WooCommerce coupons then apply to the discounted prices), the
 * shipping rules to the shipping rates, shows each discounted line's old price struck through, and counts the
 * rules an order used (given back when it is cancelled or fails).
 */
final class Cart
{
    public const APPLIED = '_wcdr_applied';
    public const COUNTED = '_wcdr_counted';

    /** @var WeakMap<WC_Product, array{float, float}>|null the price before the rules, and the price they set */
    private static ?WeakMap $prices = null;
    private static ?Result $result = null;
    /** @var array<string, float> */
    private static array $shipping = [];

    public static function register(): void
    {
        add_action('woocommerce_before_calculate_totals', self::apply(...), 30);
        add_filter('woocommerce_package_rates', self::rates(...), 30, 2);
        add_filter('woocommerce_cart_item_price', self::itemPrice(...), 30, 2);
        add_action('woocommerce_checkout_create_order', self::stamp(...));
        add_action('woocommerce_checkout_order_created', self::counted(...));
        add_action('woocommerce_store_api_checkout_order_processed', self::counted(...));
        add_action('woocommerce_order_status_cancelled', self::uncounted(...));
        add_action('woocommerce_order_status_failed', self::uncounted(...));
    }

    public static function apply(mixed $cart): void
    {
        if (!$cart instanceof WC_Cart) {
            return;
        }
        $lines = self::lines($cart);
        self::$result = Engine::cart(Rules::live(), array_values($lines), Shopper::context($cart));
        foreach ($cart->get_cart() as $key => $item) {
            $product = is_array($item) ? $item['data'] ?? null : null;
            $line = $lines[(string) $key] ?? null;
            if ($product instanceof WC_Product && $line !== null && self::$prices !== null) {
                $price = self::$result->price($line);
                self::$prices[$product] = [$line->price, $price];
                $product->set_price((string) $price);
            }
        }
    }

    /**
     * The cart as engine lines, at the prices before the rules.
     *
     * @return array<string, Line> by cart item key
     */
    public static function lines(WC_Cart $cart): array
    {
        self::$prices ??= new WeakMap();
        $lines = [];
        foreach ($cart->get_cart() as $key => $item) {
            $product = is_array($item) ? $item['data'] ?? null : null;
            if (!$product instanceof WC_Product) {
                continue;
            }
            // The shown price: catalog rules included. Once a line is priced here, Catalog leaves it alone.
            $now = (float) $product->get_price();
            [$before, $set] = self::$prices[$product] ?? [$now, null];
            // Another plugin (product options) may have reset the price since: then the current price is the base.
            $base = $set !== null && abs($set - $now) < 0.000001 ? $before : $now;
            $parent = $product->get_parent_id();
            $lines[(string) $key] = new Line(
                (string) $key,
                $product->get_id(),
                $parent,
                Same::categories(array_values(array_map(static fn(mixed $id): int => is_numeric($id) ? (int) $id : 0, wc_get_product_cat_ids($parent > 0 ? $parent : $product->get_id())))),
                is_numeric($item['quantity'] ?? null) ? (int) $item['quantity'] : 0,
                $base,
                Same::products($product->get_id(), $parent),
            );
        }

        return $lines;
    }

    /**
     * @return array<array-key, mixed>
     */
    public static function rates(mixed $rates, mixed $package): array
    {
        $rates = is_array($rates) ? $rates : [];
        $cart = self::cart();
        if ($cart === null || !is_array($package)) {
            return $rates;
        }
        $zone = WC_Shipping_Zones::get_zone_matching_package($package)->get_id();
        $lines = array_values(self::lines($cart));
        $context = Shopper::context($cart);
        self::$shipping = [];
        foreach ($rates as $rate) {
            if (!$rate instanceof WC_Shipping_Rate) {
                continue;
            }
            $cost = (float) $rate->get_cost();
            [$new, $applied] = Engine::shipping(Rules::live(), $lines, $context, $rate->get_method_id(), $rate->get_id(), $zone, $cost);
            if ($applied === []) {
                continue;
            }
            $rate->set_cost((string) $new);
            $ratio = $cost > 0 ? $new / $cost : 0.0;
            $rate->set_taxes(array_map(static fn(mixed $tax): float => (is_numeric($tax) ? (float) $tax : 0.0) * $ratio, $rate->get_taxes()));
            foreach ($applied as $rule => $amount) {
                self::$shipping[(string) $rule] = max(self::$shipping[(string) $rule] ?? 0.0, $amount);
            }
        }

        return $rates;
    }

    /** Whether the cart rules priced this product object (so catalog rules are already in its price). */
    public static function owns(WC_Product $product): bool
    {
        return self::$prices !== null && isset(self::$prices[$product]);
    }

    /** A discounted line's price, with its price before the rules struck through. */
    public static function itemPrice(mixed $html, mixed $item): mixed
    {
        $product = is_array($item) ? $item['data'] ?? null : null;
        if (!$product instanceof WC_Product || self::$prices === null || !isset(self::$prices[$product])) {
            return $html;
        }
        [$before, $after] = self::$prices[$product];

        return $after < $before ? wc_format_sale_price((string) wc_get_price_to_display($product, ['price' => $before]), (string) wc_get_price_to_display($product, ['price' => $after])) : $html;
    }

    /** Records on the order which rules it used and what each gave. */
    public static function stamp(mixed $order): void
    {
        if (!$order instanceof WC_Order) {
            return;
        }
        $applied = self::$result === null ? [] : self::$result->rules;
        foreach (self::$shipping as $rule => $amount) {
            $applied[$rule] = ($applied[$rule] ?? 0.0) + $amount;
        }
        if ($applied !== []) {
            $order->update_meta_data(self::APPLIED, (string) wp_json_encode($applied));
        }
    }

    public static function counted(mixed $order): void
    {
        if ($order instanceof WC_Order && $order->get_meta(self::COUNTED) === '' && self::rulesOf($order) !== []) {
            Rules::count(self::rulesOf($order), Shopper::key($order->get_customer_id(), $order->get_billing_email()));
            $order->update_meta_data(self::COUNTED, '1');
            $order->save_meta_data();
        }
    }

    public static function uncounted(mixed $orderId): void
    {
        $order = is_int($orderId) || is_string($orderId) ? wc_get_order((int) $orderId) : null;
        if ($order instanceof WC_Order && $order->get_meta(self::COUNTED) === '1') {
            Rules::count(self::rulesOf($order), Shopper::key($order->get_customer_id(), $order->get_billing_email()), -1);
            $order->update_meta_data(self::COUNTED, '0');
            $order->save_meta_data();
        }
    }

    /** @return list<string> */
    private static function rulesOf(WC_Order $order): array
    {
        $raw = $order->get_meta(self::APPLIED);
        $applied = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($applied) ? array_map(strval(...), array_keys($applied)) : [];
    }

    private static function cart(): ?WC_Cart
    {
        /** @var WC_Cart|null $cart */
        $cart = function_exists('WC') ? WC()->cart : null;

        return $cart;
    }
}
