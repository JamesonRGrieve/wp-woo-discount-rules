<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooDiscountRules\Wp;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use WC_Cart;
use WC_Order;
use WC_Product;
use WC_Session;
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
    private const DOMAIN = 'wp-woo-discount-rules';
    public const APPLIED = '_wcdr_applied';
    public const COUNTED = '_wcdr_counted';
    private const SHOWN = 'wcdr_shown';

    /** @var WeakMap<WC_Product, array{float, float}>|null the price before the rules, and the price they set */
    private static ?WeakMap $prices = null;
    private static ?Result $result = null;
    /** @var array<string, float> */
    private static array $shipping = [];
    /** The name of a discount that this visitor's cart still had when they last saw it, and that is used up now. */
    private static ?string $lost = null;

    public static function register(): void
    {
        add_action('woocommerce_before_calculate_totals', self::apply(...), 30);
        add_action('woocommerce_cart_emptied', self::forget(...));
        add_filter('woocommerce_package_rates', self::rates(...), 30, 2);
        add_filter('woocommerce_cart_item_price', self::itemPrice(...), 30, 2);
        add_action('woocommerce_checkout_create_order', self::stamp(...));
        // The block checkout makes its order without that one.
        add_action('woocommerce_store_api_checkout_update_order_meta', self::stamp(...));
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
        self::compare(self::$result);
    }

    /** Compares the rules in the cart with those it had at the visitor's last request, which showed them the prices. */
    private static function compare(Result $result): void
    {
        /** @var WC_Session|null $session */
        $session = WC()->session;
        if ($session === null) {
            return;
        }
        $shown = self::text($session->get(self::SHOWN));
        $now = implode(',', array_keys($result->rules));
        foreach (array_diff(explode(',', $shown), explode(',', $now)) as $rule) {
            self::$lost = Rules::usedUp($rule, Shopper::key()) ?? self::$lost;
        }
        if ($shown !== $now) {
            $session->set(self::SHOWN, $now);
        }
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    private static function forget(): void
    {
        /** @var WC_Session|null $session */
        $session = WC()->session;
        $session?->set(self::SHOWN, null);
        self::$lost = null;
    }

    /**
     * The cart as engine lines, at the prices before the rules.
     *
     * @return array<string, Line> by cart item key
     */
    public static function lines(WC_Cart $cart): array
    {
        self::$prices ??= self::none();
        $lines = [];
        foreach ($cart->get_cart() as $key => $item) {
            $product = is_array($item) ? $item['data'] ?? null : null;
            if (!is_array($item) || !$product instanceof WC_Product) {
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
        if ($applied === []) {
            $order->delete_meta_data(self::APPLIED);
        } else {
            $order->update_meta_data(self::APPLIED, (string) wp_json_encode($applied));
        }
    }

    /**
     * Before payment: the order takes a use of each rule in it, and gives back those of rules no longer in it. Nobody pays
     * more than they were shown without a word: when a discount ran out since, they are told, and can order again.
     *
     * @throws RouteException when a rule has none left for this customer, or the uses can't be counted at this moment
     */
    public static function counted(mixed $order): void
    {
        if (!$order instanceof WC_Order) {
            return;
        }
        if (self::$lost !== null) {
            throw self::ranOut(self::$lost);
        }
        try {
            self::count($order);
        } catch (Busy) {
            throw new RouteException('wcdr_busy', esc_html__('Many orders are being placed at this moment. Please try again.', self::DOMAIN), 409);
        }
    }

    /** What the order holds is written on it after each change, so that it stays right when a later one is refused. */
    private static function count(WC_Order $order): void
    {
        [$held, $by] = self::holds($order);
        $rules = self::rulesOf($order);
        $customer = Shopper::key($order->get_customer_id(), $order->get_billing_email());
        if ($by !== $customer) {
            Rules::giveBack($held, $by);
            $held = [];
            self::hold($order, $held, $customer);
        }
        $refused = Rules::take(array_values(array_diff($rules, $held)), $customer);
        if ($refused !== null) {
            throw self::ranOut($refused);
        }
        self::hold($order, array_values(array_unique([...$held, ...$rules])), $customer);
        Rules::giveBack(array_values(array_diff($held, $rules)), $customer);
        self::hold($order, $rules, $customer);
    }

    /** What to tell them. With that they know, and their next try is not stopped for it. */
    private static function ranOut(string $name): RouteException
    {
        self::forget();

        return new RouteException('wcdr_used_up', esc_html(sprintf(
            /* translators: %s: name of the discount */
            __('The discount "%s" can\'t be used any more. Please check your cart\'s new total and try again.', self::DOMAIN),
            $name,
        )), 409);
    }

    /** A cancelled or failed order gives its uses back (once). */
    public static function uncounted(mixed $orderId): void
    {
        $order = is_int($orderId) || is_string($orderId) ? wc_get_order((int) $orderId) : null;
        if ($order instanceof WC_Order) {
            [$held, $by] = self::holds($order);
            try {
                Rules::giveBack($held, $by);
                self::hold($order, [], $by);
            } catch (Busy) {
                wc_get_logger()->error("The discounts' use counts were busy; order {$order->get_id()} still holds its uses.", ['source' => 'wp-woo-discount-rules']);
            }
        }
    }

    /**
     * The uses held by the order this visitor is still paying for: they are theirs, not somebody else's.
     *
     * @return list<string> rule IDs
     */
    public static function heldHere(): array
    {
        /** @var WC_Session|null $session */
        $session = WC()->session;
        $held = [];
        // The classic checkout's order, and the block checkout's.
        foreach (['order_awaiting_payment', 'store_api_draft_order'] as $key) {
            $id = $session?->get($key);
            $order = is_numeric($id) && (int) $id > 0 ? wc_get_order((int) $id) : null;
            if ($order instanceof WC_Order && $order->has_status(['pending', 'failed', 'checkout-draft'])) {
                $held = [...$held, ...self::holds($order)[0]];
            }
        }

        return $held;
    }

    /** @param list<string> $rules */
    private static function hold(WC_Order $order, array $rules, ?string $customer): void
    {
        if ($rules === [] && $order->get_meta(self::COUNTED) === '') {
            return;
        }
        $order->update_meta_data(self::COUNTED, (string) wp_json_encode(['rules' => $rules, 'customer' => $customer]));
        $order->save_meta_data();
    }

    /**
     * The rules an order holds a use of, and the customer they are counted for. An order from before they were written on
     * it says only '1' (counted) or '0' (given back).
     *
     * @return array{list<string>, string|null}
     */
    private static function holds(WC_Order $order): array
    {
        if ($order->get_meta(self::COUNTED) === '1') {
            return [self::rulesOf($order), Shopper::key($order->get_customer_id(), $order->get_billing_email())];
        }
        $held = self::recorded($order, self::COUNTED);
        $rules = is_array($held['rules'] ?? null) ? $held['rules'] : [];
        $customer = $held['customer'] ?? null;

        return [array_values(array_filter($rules, is_string(...))), is_string($customer) ? $customer : null];
    }

    /** @return list<string> */
    private static function rulesOf(WC_Order $order): array
    {
        return array_map(strval(...), array_keys(self::recorded($order, self::APPLIED)));
    }

    /** @return array<array-key, mixed> what the order says under a key; nothing when it is not there */
    private static function recorded(WC_Order $order, string $key): array
    {
        $raw = $order->get_meta($key);
        $recorded = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($recorded) ? $recorded : [];
    }

    /** @return WeakMap<WC_Product, array{float, float}> */
    private static function none(): WeakMap
    {
        /** @var WeakMap<WC_Product, array{float, float}> $none */
        $none = new WeakMap();

        return $none;
    }

    private static function cart(): ?WC_Cart
    {
        /** @var WC_Cart|null $cart */
        $cart = function_exists('WC') ? WC()->cart : null;

        return $cart;
    }
}
