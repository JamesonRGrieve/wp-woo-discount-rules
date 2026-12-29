<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooDiscountRules\Tests\Unit\Wp;

use DateTimeImmutable;
use WooDiscountRules\Adjustment;
use WooDiscountRules\CouponPolicy;
use WooDiscountRules\Effect;
use WooDiscountRules\Rule;
use WooDiscountRules\Tier;
use WooDiscountRules\WeekTime;
use WooDiscountRules\Wp\Admin;
use WooDiscountRules\Wp\Rules;

final class AdminTest extends ShopTestCase
{
    /** The rules saved here stay for the other tests, so they are for no product those sell. */
    private const NO_PRODUCT = 999_999;

    protected function setUp(): void
    {
        parent::setUp();
        \WC_Install::create_roles(); // the shop's own rights, which installing WordPress alone doesn't give the admin
        wp_roles()->for_site(); // they are only in the database until the roles are read again, as the next request would
    }

    public function testTheFormIsReadAsItIsFilledIn(): void
    {
        $rule = Admin::fromForm([
            'effect' => 'bulk', 'adjustment' => 'percent', 'value' => '7.5', 'enabled' => '1', 'priority' => '3', 'coupons' => 'x',
            'code' => ' SPRING ', 'from' => '2027-03-01T09:00', 'products' => ['12', '0', 'x'], 'tiers' => "5: 10\n\n10: 20",
            'roles' => ['customer', '', 7], 'segments' => 'vip, , trade', 'zones' => ['0', '4', 'x'], 'cap' => '', 'usage_limit' => '9',
            'min_order' => '40.50', 'times' => "fri 17:00-19:00\r\n\r\nsat 22:00-02:00",
        ], 'By the box', 'store:1');

        self::assertEquals(new Rule(
            'By the box',
            Effect::Bulk,
            Adjustment::Percent,
            7.5,
            priority: 3,
            coupons: CouponPolicy::Combine,
            code: 'SPRING',
            from: new DateTimeImmutable('2027-03-01T09:00', wp_timezone()),
            products: [12],
            tiers: [new Tier(5, 10), new Tier(10, 20)],
            roles: ['customer'],
            segments: ['vip', 'trade'],
            zones: [0, 4],
            usageLimit: 9,
            externalId: 'store:1',
            minOrder: 40.5,
            times: [new WeekTime(5, 1020, 120), new WeekTime(6, 1320, 240)],
        ), $rule);
    }

    public function testARuleIsSavedFromItsScreenOrSaysWhyNot(): void
    {
        $id = Rules::save(new Rule('Half price', Effect::Product, Adjustment::Percent, 50, products: [self::NO_PRODUCT]));
        $post = get_post($id);
        self::assertInstanceOf(\WP_Post::class, $post);
        Admin::save($id, $post);
        self::assertSame(50.0, (float) (Rules::get($id)->value ?? 0), 'nobody sent the form');

        wp_set_current_user(1);
        $_POST = ['_wcdr_nonce' => wp_create_nonce('wcdr_rule'), 'wcdr' => ['effect' => 'product', 'value' => '20', 'enabled' => '1', 'products' => [(string) self::NO_PRODUCT], 'tiers' => 'ten: 5']];
        Admin::save($id, $post);
        self::assertStringContainsString('tier line 1', self::printed(Admin::notice(...)));
        self::assertSame('', self::printed(Admin::notice(...)), 'said once');
        self::assertSame(50.0, (float) (Rules::get($id)->value ?? 0));

        $_POST['wcdr'] = ['effect' => 'product', 'value' => '20', 'enabled' => '1', 'products' => [(string) self::NO_PRODUCT]];
        Admin::save($id, $post);
        self::assertSame(20.0, (float) (Rules::get($id)->value ?? 0));
    }

    public function testTheListSaysWhatARuleDoesAndWhen(): void
    {
        update_option('date_format', 'Y-m-d');
        $dated = Rules::save(new Rule('Dated', Effect::Order, Adjustment::Percent, 15, products: [self::NO_PRODUCT], from: new DateTimeImmutable('2027-03-01T12:00:00Z'), until: new DateTimeImmutable('2027-04-01T12:00:00Z'), usageLimit: 8, times: [WeekTime::parse('fri 17:00-19:00')]));
        $weekly = Rules::save(new Rule('Weekly', Effect::Product, value: 5, products: [self::NO_PRODUCT], times: [WeekTime::parse('fri 17:00-19:00')]));
        $always = Rules::save(new Rule('Always', Effect::Product, Adjustment::AmountOff, 5, products: [self::NO_PRODUCT]));
        $shown = static fn(string $column, int $id): string => self::printed(static fn() => Admin::column($column, $id));

        self::assertSame('Order subtotal: 15%', $shown('wcdr_discount', $dated));
        self::assertSame('2027-03-01 – 2027-04-01, fri 17:00-19:00', $shown('wcdr_dates', $dated));
        self::assertSame('fri 17:00-19:00', $shown('wcdr_dates', $weekly));
        self::assertSame('0 / 8', $shown('wcdr_used', $dated));
        self::assertSame('Always', $shown('wcdr_dates', $always));
        self::assertStringContainsString('5.00', $shown('wcdr_discount', $always));
        self::assertSame('', $shown('title', $always));
    }

    private static function printed(callable $print): string
    {
        ob_start();
        $print();

        return html_entity_decode((string) ob_get_clean());
    }
}
