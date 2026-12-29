<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooDiscountRules\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use WooDiscountRules\Adjustment;
use WooDiscountRules\Effect;
use WooDiscountRules\Rule;
use WooDiscountRules\Tier;
use WooDiscountRules\TierLines;
use WooDiscountRules\WeekTime;

final class RuleTest extends TestCase
{
    public function testRoundTripsThroughJson(): void
    {
        $rule = new Rule(
            'Spring tees',
            Effect::Tiered,
            Adjustment::AmountOff,
            enabled: false,
            priority: 3,
            code: 'SPRING',
            from: new DateTimeImmutable('2027-03-01T00:00:00-05:00'),
            until: new DateTimeImmutable('2027-04-01T00:00:00Z'),
            categories: [4, 4],
            tiers: [new Tier(5, 2.5), new Tier(2, 1)],
            roles: ['customer'],
            segments: ['vip'],
            cap: 30,
            customerLimit: 1,
            externalId: 'shopify:gid://shopify/DiscountAutomaticNode/1',
            minOrder: 40.5,
            times: [new WeekTime(5, 1020, 120)],
        );

        $copy = Rule::fromJson($rule->toJson());

        self::assertNotNull($copy);
        self::assertTrue($rule->equals($copy));
        self::assertSame([2, 5], array_map(static fn(Tier $tier): int => $tier->min, $copy->tiers), 'tiers are kept in order');
        self::assertSame('2027-03-01T05:00:00Z', $copy->toArray()['from']);
        self::assertSame([4], $copy->toArray()['categories']);
        self::assertSame(40.5, $copy->minOrder);
        self::assertSame(['fri 17:00-19:00'], $copy->toArray()['times']);
        self::assertSame(1.0, $copy->tierValue(4));
        self::assertNull($copy->tierValue(1));
    }

    public function testRefusesRulesThatCantBeEnforced(): void
    {
        foreach ([
            static fn() => new Rule(' ', Effect::Product),
            static fn() => new Rule('x', Effect::Product, value: 120),
            static fn() => new Rule('x', Effect::Order, Adjustment::FixedPrice, 5),
            static fn() => new Rule('x', Effect::BuyXGetY, buy: 2),
            static fn() => new Rule('x', Effect::Bulk),
            static fn() => new Rule('x', Effect::Bulk, tiers: [new Tier(2, 5), new Tier(2, 6)]),
            static fn() => new Rule('x', Effect::Catalog, code: 'SALE'),
            static fn() => new Rule('x', Effect::Product, from: new DateTimeImmutable('2027-01-02'), until: new DateTimeImmutable('2027-01-01')),
            static fn() => new Rule('x', Effect::Product, usageLimit: 0),
            static fn() => new Rule('x', Effect::Product, cap: 0),
            static fn() => new Rule('x', Effect::Catalog, minOrder: 5),
            static fn() => new Rule('x', Effect::Product, minOrder: -1),
            static fn() => new Tier(0, 1),
            static fn() => new WeekTime(8, 0, 60),
            static fn() => new WeekTime(1, 1440, 60),
            static fn() => new WeekTime(1, 0, 1441),
            static fn() => WeekTime::parse('friday evening'),
            static fn() => WeekTime::parse('fri 17:00-24:00'),
        ] as $make) {
            try {
                $make();
                self::fail('accepted a rule that cannot be enforced');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testRejectsStoredValuesThatArentARule(): void
    {
        self::assertNull(Rule::fromJson(''));
        self::assertNull(Rule::fromJson('[1'));
        self::assertNull(Rule::fromJson('{"name": "x"}'));
        self::assertNull(Rule::fromJson('{"name": "x", "effect": "bulk"}'));
        self::assertNull(Rule::fromJson('{"name": "x", "effect": "order", "times": ["sometimes"]}'), 'not a rule that always applies');
    }

    public function testTiersReadAndWriteAsLines(): void
    {
        $tiers = TierLines::parse("10: 15\n\n 50 : 20.5 ");

        self::assertSame("10: 15\n50: 20.5", TierLines::format($tiers));

        $this->expectException(InvalidArgumentException::class);
        TierLines::parse('ten: 15');
    }

    public function testTimesOfTheWeek(): void
    {
        $times = WeekTime::parseLines("FRI 17:00 - 19:00\n\nsun 22:00-02:00\nwed 00:00-00:00");
        self::assertSame(['fri 17:00-19:00', 'sun 22:00-02:00', 'wed 00:00-00:00'], array_map(static fn(WeekTime $time): string => $time->format(), $times));
        [$friday, $night, $wednesday] = $times;
        $at = static fn(WeekTime $time, string $moment): bool => $time->has(new DateTimeImmutable($moment, new DateTimeZone('America/Edmonton')));

        // 1 January 2027 is a Friday.
        self::assertSame([false, true, true, false, false], [$at($friday, '2027-01-01 16:59'), $at($friday, '2027-01-01 17:00'), $at($friday, '2027-01-08 18:59:59'), $at($friday, '2027-01-01 19:00'), $at($friday, '2027-01-02 17:30')]);
        self::assertSame([true, true, false], [$at($night, '2027-01-03 23:00'), $at($night, '2027-01-04 01:59'), $at($night, '2027-01-04 02:00')], 'past midnight, into the next week');
        self::assertSame([true, true, false], [$at($wednesday, '2027-01-06 00:00'), $at($wednesday, '2027-01-06 23:59'), $at($wednesday, '2027-01-07 00:00')], 'the whole day');
    }

    public function testAdjustmentsStayBetweenZeroAndThePrice(): void
    {
        self::assertSame(0.0, Adjustment::AmountOff->apply(5.0, 8));
        self::assertSame(5.0, Adjustment::FixedPrice->apply(5.0, 8));
        self::assertSame(0.0, Adjustment::Percent->apply(5.0, 100));
    }
}
