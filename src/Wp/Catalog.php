<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooDiscountRules\Wp;

use WC_Product;
use WooDiscountRules\Context;
use WooDiscountRules\Effect;
use WooDiscountRules\Engine;
use WooDiscountRules\Read;
use WooDiscountRules\Rule;

/**
 * Catalog price rules: the product's price is lowered wherever it is shown or sold, as a sale price (the regular
 * price struck through). Variable products' cached price ranges are keyed by the rules that apply now and by the
 * customer's roles and segments, so each customer sees their own, and a rule's start or end is seen at once.
 */
final class Catalog
{
    private static ?Context $context = null;

    public static function register(): void
    {
        foreach (['woocommerce_product_get_price', 'woocommerce_product_variation_get_price', 'woocommerce_variation_prices_price'] as $hook) {
            add_filter($hook, self::price(...), 20, 2);
        }
        foreach (['woocommerce_product_get_sale_price', 'woocommerce_product_variation_get_sale_price', 'woocommerce_variation_prices_sale_price'] as $hook) {
            add_filter($hook, self::salePrice(...), 20, 2);
        }
        add_filter('woocommerce_product_is_on_sale', self::onSale(...), 20, 2);
        add_filter('woocommerce_get_variation_prices_hash', self::hash(...));
    }

    public static function price(mixed $price, mixed $product): mixed
    {
        if (!$product instanceof WC_Product || !is_numeric($price) || Cart::owns($product)) {
            return $price;
        }
        $new = self::catalog($product, (float) $price);

        return $new < (float) $price ? (string) $new : $price;
    }

    public static function salePrice(mixed $sale, mixed $product): mixed
    {
        if (!$product instanceof WC_Product || Cart::owns($product)) {
            return $sale;
        }
        $base = $product->get_price('edit');
        if (!is_numeric($base)) {
            return $sale;
        }
        $new = self::catalog($product, (float) $base);

        return $new < (float) $base && (!is_numeric($sale) || $new < (float) $sale) ? (string) $new : $sale;
    }

    public static function onSale(mixed $onSale, mixed $product): mixed
    {
        if ($onSale === true || !$product instanceof WC_Product) {
            return $onSale;
        }
        $base = $product->get_price('edit');

        return is_numeric($base) && self::catalog($product, (float) $base) < (float) $base ? true : $onSale;
    }

    /**
     * @return array<mixed>
     */
    public static function hash(mixed $hash): array
    {
        $hash = is_array($hash) ? $hash : [];
        $rules = self::rules();
        if ($rules !== []) {
            $context = self::context();
            $now = array_keys(array_filter($rules, static fn(Rule $rule, string|int $key): bool => Engine::eligible($rule, $context, (string) $key), ARRAY_FILTER_USE_BOTH));
            $version = Read::scalar(get_option(Rules::VERSION, '')) ?? '';
            $hash[] = 'wcdr:' . $version . ':' . implode(',', $now) . ':' . implode(',', $context->roles) . ':' . implode(',', $context->segments) . ':' . $context->customerId;
        }

        return $hash;
    }

    private static function catalog(WC_Product $product, float $price): float
    {
        $rules = self::rules();
        if ($rules === []) {
            return $price;
        }
        $parent = $product->get_parent_id();
        $categories = array_values(array_map(static fn(mixed $id): int => is_numeric($id) ? (int) $id : 0, wc_get_product_cat_ids($parent > 0 ? $parent : $product->get_id())));

        return Engine::catalog($rules, $product->get_id(), $parent, Same::categories($categories), $price, self::context(), Same::products($product->get_id(), $parent));
    }

    /** @return array<array-key, Rule> */
    private static function rules(): array
    {
        return array_filter(Rules::live(), static fn(Rule $rule): bool => $rule->effect === Effect::Catalog);
    }

    private static function context(): Context
    {
        return self::$context ??= Shopper::context();
    }
}
