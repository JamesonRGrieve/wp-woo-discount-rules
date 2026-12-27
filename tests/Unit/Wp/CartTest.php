<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooDiscountRules\Tests\Unit\Wp;

use WooDiscountRules\Adjustment;
use WooDiscountRules\Effect;
use WooDiscountRules\Rule;
use WooDiscountRules\Tier;
use WooDiscountRules\Wp\Cart;
use WooDiscountRules\Wp\Rules;

final class CartTest extends ShopTestCase
{
    /** @return array{int, int} a lamp of 100 at half price, and its rule */
    private static function lamp(?int $limit = null, ?int $customerLimit = null): array
    {
        $lamp = self::product('Lamp', '100');

        return [$lamp, Rules::save(new Rule('Half price', Effect::Product, Adjustment::Percent, 50, products: [$lamp], usageLimit: $limit, customerLimit: $customerLimit))];
    }

    public function testTiersFollowTheQuantity(): void
    {
        $pen = self::product('Pen', '10');
        Rules::save(new Rule('By the box', Effect::Bulk, Adjustment::Percent, 0, products: [$pen], tiers: [new Tier(5, 10), new Tier(10, 20)]));
        self::add($pen, 5);
        self::assertSame([['Pen', 5, 45.0]], self::lines());
        self::cart()->set_quantity((string) array_key_first(self::cart()->get_cart()), 10);
        self::assertSame([['Pen', 10, 80.0]], self::lines(), 'and is not taken off the lower price');
    }

    public function testAnOrderCountsAUseAndGivesItBackOnce(): void
    {
        [$lamp, $rule] = self::lamp(limit: 1);
        self::add($lamp);
        $order = self::placed();
        self::assertSame(1, Rules::uses($rule));
        Cart::counted($order);
        self::assertSame(1, Rules::uses($rule), 'the same order again');

        self::cart()->empty_cart();
        self::add($lamp);
        self::assertSame([['Lamp', 1, 100.0]], self::lines());

        $order->update_status('cancelled');
        $order->update_status('failed');
        self::assertSame(0, Rules::uses($rule));
    }

    public function testTheLastUseIsTheirsWhileTheyPay(): void
    {
        [$lamp, $rule] = self::lamp(limit: 1);
        self::add($lamp);
        $order = self::placed();
        self::session()->set('order_awaiting_payment', $order->get_id());

        self::assertSame([['Lamp', 1, 50.0]], self::lines());
        self::placed();
        self::assertSame(1, Rules::uses($rule));
    }

    public function testSomebodyElseTookTheLastUse(): void
    {
        [$lamp, $rule] = self::lamp(limit: 1);
        self::add($lamp);
        self::cart()->calculate_totals();
        Rules::take([(string) $rule], 'somebody@example.com');

        $answer = \WC_Checkout::instance()->create_order(['billing_email' => 'alex@example.com', 'payment_method' => 'bacs']);
        self::assertInstanceOf(\WP_Error::class, $answer);
        self::assertStringContainsString('Half price', $answer->get_error_message());
        self::assertSame(1, Rules::uses($rule));
        self::assertEquals(100, self::placed()->get_total(), 'who was told once is not stopped again');
    }

    public function testWhoSawADiscountThatRanOutIsToldBeforeTheyPayMore(): void
    {
        [$lamp, $rule] = self::lamp(limit: 1);
        self::add($lamp);
        self::assertSame([['Lamp', 1, 50.0]], self::lines());
        Rules::take([(string) $rule], 'somebody@example.com');

        $told = self::order();
        self::assertIsString($told);
        self::assertStringContainsString('Half price', $told);
        self::assertSame([['Lamp', 1, 100.0]], self::lines());
        self::assertEquals(100, self::placed()->get_total(), 'who knows the new price can order');
        self::assertSame(1, Rules::uses($rule));
    }

    public function testWhoTakesTheDiscountedProductOutIsToldNothing(): void
    {
        [$lamp, $rule] = self::lamp(limit: 1);
        self::add($lamp);
        self::add(self::product('Pen', '10'));
        self::assertSame([['Lamp', 1, 50.0], ['Pen', 1, 10.0]], self::lines());
        self::cart()->remove_cart_item((string) array_key_first(self::cart()->get_cart()));

        self::assertEquals(10, self::placed()->get_total());
        self::assertSame(0, Rules::uses($rule));
    }

    public function testTheBlockCheckoutCountsToo(): void
    {
        [$lamp, $rule] = self::lamp(limit: 2);
        self::add($lamp);
        self::cart()->calculate_totals();
        $order = wc_create_order();
        self::assertInstanceOf(\WC_Order::class, $order);
        do_action('woocommerce_store_api_checkout_update_order_meta', $order);
        do_action('woocommerce_store_api_checkout_order_processed', $order);

        self::assertSame(1, Rules::uses($rule));
    }

    public static function use(int $rule): ?string
    {
        return Rules::take([(string) $rule], null);
    }

    public function testAtTheSameMomentNoMoreUsesAreTakenThanThereAre(): void
    {
        [, $rule] = self::lamp(limit: 2);
        $answers = Together::run(6, [self::class, 'use'], [$rule]);

        self::assertCount(2, array_keys($answers, null, true));
        self::assertCount(4, array_keys($answers, 'Half price', true));
        wp_cache_delete($rule, 'post_meta');
        self::assertSame(2, Rules::uses($rule));
    }
}
