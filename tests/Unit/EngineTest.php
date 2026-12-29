<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooDiscountRules\Tests\Unit;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use WooDiscountRules\Adjustment;
use WooDiscountRules\Context;
use WooDiscountRules\CouponPolicy;
use WooDiscountRules\Effect;
use WooDiscountRules\Engine;
use WooDiscountRules\Line;
use WooDiscountRules\Rule;
use WooDiscountRules\Tier;
use WooDiscountRules\WeekTime;

final class EngineTest extends TestCase
{
    private Context $context;
    /** @var list<Line> */
    private array $lines;

    protected function setUp(): void
    {
        $this->context = new Context(new DateTimeImmutable('2026-12-22T12:00:00Z'), 7, ['customer'], ['wholesale']);
        $this->lines = [
            new Line('mug', 10, 0, [3], 2, 20.0),
            new Line('tee', 21, 20, [4], 3, 10.0),
        ];
    }

    public function testProductDiscountTakesAPercentageOffEachTargetedUnit(): void
    {
        $result = Engine::cart(['1' => new Rule('Mugs 25%', Effect::Product, value: 25, categories: [3])], $this->lines, $this->context);

        self::assertSame(['mug' => 10.0], $result->lines);
        self::assertSame(15.0, $result->price($this->lines[0]));
        self::assertSame(['1' => 10.0], $result->rules);
    }

    public function testTheWholeOrderCanHaveAMinimum(): void
    {
        // The mugs are 40 of the cart's 70.
        $rules = static fn(float $order, float $items): array => ['1' => new Rule('Mugs', Effect::Product, value: 25, categories: [3], minSubtotal: $items, minOrder: $order)];
        self::assertSame(['1' => 10.0], Engine::cart($rules(70, 0), $this->lines, $this->context)->rules);
        self::assertSame([], Engine::cart($rules(70.01, 0), $this->lines, $this->context)->rules);
        self::assertSame([], Engine::cart($rules(0, 70), $this->lines, $this->context)->rules, 'the other minimum is that of the targeted items');

        $first = ['0' => new Rule('First', Effect::Order, value: 50, priority: 1)];
        self::assertSame(['0' => 35.0, '1' => 5.0], Engine::cart($first + $rules(70, 0), $this->lines, $this->context)->rules, 'before discounts');

        $free = ['1' => new Rule('Free', Effect::Shipping, value: 100, minOrder: 71)];
        self::assertSame(12.0, Engine::shipping($free, $this->lines, $this->context, 'flat_rate', 'flat_rate:1', 1, 12.0)[0]);
        self::assertSame(['1' => 7.58], Engine::cart(['1' => new Rule('x', Effect::Product, value: 25, minSubtotal: 30.3, minOrder: 30.3)], [new Line('cup', 1, 0, [], 3, 10.1)], $this->context)->rules, 'three at 10.10 are 30.30');
    }

    public function testARuleCanBeForSomeTimesOfTheWeek(): void
    {
        $rules = ['1' => new Rule('Tuesday noon', Effect::Product, value: 25, categories: [3], times: [WeekTime::parse('mon 09:00-10:00'), WeekTime::parse('tue 12:00-13:00')])];

        self::assertSame(['1' => 10.0], Engine::cart($rules, $this->lines, $this->context)->rules);
        self::assertSame([], Engine::cart($rules, $this->lines, new Context(new DateTimeImmutable('2026-12-22T13:00:00Z')))->rules);
    }

    public function testAVariationIsTargetedThroughItsProduct(): void
    {
        $result = Engine::cart(['1' => new Rule('Tees at 8', Effect::Product, Adjustment::FixedPrice, 8, products: [20])], $this->lines, $this->context);

        self::assertSame(['tee' => 6.0], $result->lines);
    }

    public function testATranslationIsTargetedThroughItsOriginal(): void
    {
        $rules = ['1' => new Rule('Mugs 25%', Effect::Catalog, value: 25, products: [10])];

        self::assertSame(15.0, Engine::catalog($rules, 11, 0, [], 20.0, $this->context, [10]));
        self::assertSame(20.0, Engine::catalog($rules, 11, 0, [], 20.0, $this->context));
    }

    public function testOrderAmountIsSpreadAcrossTheLinesAndCapped(): void
    {
        $rules = ['1' => new Rule('10 off', Effect::Order, Adjustment::AmountOff, 10)];
        $result = Engine::cart($rules, $this->lines, $this->context);

        self::assertSame(['mug' => 5.71, 'tee' => 4.29], $result->lines);
        self::assertEqualsWithDelta(10.0, $result->total(), 0.001);

        $capped = Engine::cart(['1' => new Rule('Half off, at most 12', Effect::Order, value: 50, cap: 12)], $this->lines, $this->context);
        self::assertEqualsWithDelta(12.0, $capped->total(), 0.011);
    }

    public function testBuyTwoGetTheCheapestFree(): void
    {
        $lines = [new Line('a', 1, 0, [], 2, 30.0), new Line('b', 2, 0, [], 1, 12.0), new Line('c', 3, 0, [], 1, 18.0)];
        $result = Engine::cart(['1' => new Rule('Buy 2 get 1', Effect::BuyXGetY, value: 100, buy: 2, get: 1)], $lines, $this->context);

        // one round: the two 30s are bought, the cheapest unit (12) is free; 18 is left over
        self::assertSame(['b' => 12.0], $result->lines);
    }

    public function testBuyFromOneSetGetFromAnotherHalfOff(): void
    {
        $rule = new Rule('Buy a mug, a tee half off', Effect::BuyXGetY, value: 50, products: [10], buy: 1, get: 1, getProducts: [21], maxApplications: 1);
        $result = Engine::cart(['1' => $rule], $this->lines, $this->context);

        self::assertSame(['tee' => 5.0], $result->lines);
    }

    public function testBulkPricesEveryUnitAtTheTierReached(): void
    {
        $rule = new Rule('Bulk', Effect::Bulk, products: [21], tiers: [new Tier(3, 20), new Tier(10, 30)]);

        self::assertSame(['tee' => 6.0], Engine::cart(['1' => $rule], $this->lines, $this->context)->lines);
    }

    public function testTieredPricesEachUnitByItsPosition(): void
    {
        $rule = new Rule('Tiered', Effect::Tiered, Adjustment::AmountOff, products: [21], tiers: [new Tier(2, 1), new Tier(3, 4)]);

        // unit 1 full price, unit 2 1 off, unit 3 4 off
        self::assertSame(['tee' => 5.0], Engine::cart(['1' => $rule], $this->lines, $this->context)->lines);
    }

    public function testMinimumsScheduleAndCustomerTargeting(): void
    {
        $min = new Rule('Min 3 mugs', Effect::Product, value: 10, products: [10], minQuantity: 3);
        $later = new Rule('Later', Effect::Product, value: 10, from: new DateTimeImmutable('2027-01-01T00:00:00Z'));
        $vip = new Rule('VIP', Effect::Product, value: 10, roles: ['vip']);
        $wholesale = new Rule('Wholesale', Effect::Product, value: 10, products: [10], segments: ['wholesale']);

        self::assertSame([], Engine::cart(['1' => $min, '2' => $later, '3' => $vip], $this->lines, $this->context)->rules);
        self::assertSame(['4' => 4.0], Engine::cart(['4' => $wholesale], $this->lines, $this->context)->rules);
    }

    public function testCodesCouponsAndLimits(): void
    {
        $coded = new Rule('Coded', Effect::Product, value: 10, products: [10], code: 'MUGS');
        $alone = new Rule('Alone', Effect::Product, value: 10, products: [10], coupons: CouponPolicy::NotWithCoupons);
        $limited = new Rule('Once', Effect::Product, value: 10, products: [10], customerLimit: 1);

        self::assertSame([], Engine::cart(['1' => $coded], $this->lines, $this->context)->rules);
        $withCode = new Context($this->context->now, 7, coupons: ['mugs']);
        self::assertSame(['1' => 4.0], Engine::cart(['1' => $coded], $this->lines, $withCode)->rules);
        self::assertSame(['2' => 4.0], Engine::cart(['2' => $alone], $this->lines, $this->context)->rules);
        self::assertSame([], Engine::cart(['2' => $alone], $this->lines, new Context($this->context->now, coupons: ['other']))->rules);
        self::assertSame([], Engine::cart(['3' => $limited], $this->lines, new Context($this->context->now, 7, usedByCustomer: ['3' => 1]))->rules);
    }

    public function testRulesStackByPriorityAndAnExclusiveRuleStandsAlone(): void
    {
        $first = new Rule('10%', Effect::Product, value: 10, products: [10], priority: 1);
        $second = new Rule('5 off', Effect::Product, Adjustment::AmountOff, 5, products: [10], priority: 2);
        $stacked = Engine::cart(['b' => $second, 'a' => $first], $this->lines, $this->context);

        // 20 → 18 → 13 per mug
        self::assertSame(['mug' => 14.0], $stacked->lines);

        $exclusive = new Rule('Only me', Effect::Product, value: 50, products: [21], exclusive: true, priority: 9);
        self::assertSame(['c' => 15.0], Engine::cart(['a' => $first, 'b' => $second, 'c' => $exclusive], $this->lines, $this->context)->rules);
    }

    public function testShippingOnMethodsAndZones(): void
    {
        $free = new Rule('Free shipping over 50', Effect::Shipping, value: 100, minSubtotal: 50, methods: ['flat_rate'], zones: [2]);

        self::assertSame([0.0, ['1' => 15.0]], Engine::shipping(['1' => $free], $this->lines, $this->context, 'flat_rate', 'flat_rate:4', 2, 15.0));
        self::assertSame([15.0, []], Engine::shipping(['1' => $free], $this->lines, $this->context, 'flat_rate', 'flat_rate:4', 3, 15.0));
        self::assertSame([15.0, []], Engine::shipping(['1' => $free], [$this->lines[1]], $this->context, 'flat_rate', 'flat_rate:4', 2, 15.0));
    }

    public function testCatalogPrice(): void
    {
        $rules = ['1' => new Rule('Sale', Effect::Catalog, value: 20, categories: [4]), '2' => new Rule('Shipping', Effect::Shipping, value: 100)];

        self::assertSame(8.0, Engine::catalog($rules, 21, 20, [4], 10.0, $this->context));
        self::assertSame(20.0, Engine::catalog($rules, 10, 0, [3], 20.0, $this->context));
    }
}
