<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooDiscountRules;

/**
 * Applies rules, without WordPress. Rules run by priority (lowest first, then key), each on the prices the
 * earlier ones left. An exclusive rule that applies is the only one that does: exclusive rules are tried first,
 * and the first that discounts anything wins. Order: catalog rules set product prices, cart rules discount the
 * lines, WooCommerce coupons then apply to what is left, and shipping rules discount the rates.
 */
final class Engine
{
    private const PRECISION = 6;

    /**
     * Rules that discount lines, applied to the cart.
     *
     * @param array<array-key, Rule> $rules by key
     * @param list<Line> $lines
     */
    public static function cart(array $rules, array $lines, Context $context): Result
    {
        $candidates = array_filter(self::sorted($rules), static fn(Rule $rule, string|int $key): bool => $rule->effect->onLines() && self::eligible($rule, $context, (string) $key) && self::enoughOrdered($rule, $lines), ARRAY_FILTER_USE_BOTH);
        foreach ($candidates as $key => $rule) {
            if ($rule->exclusive) {
                $totals = self::totals($lines);
                $discounts = self::discounts($rule, $lines, $totals, $context);
                if (array_sum($discounts) > 0) {
                    return self::result([$key => $discounts], $context);
                }
            }
        }
        $totals = self::totals($lines);
        $applied = [];
        foreach ($candidates as $key => $rule) {
            if ($rule->exclusive) {
                continue;
            }
            $discounts = self::discounts($rule, $lines, $totals, $context);
            if (array_sum($discounts) <= 0) {
                continue;
            }
            foreach ($discounts as $lineKey => $amount) {
                $totals[$lineKey] -= $amount;
            }
            $applied[$key] = $discounts;
        }

        return self::result($applied, $context);
    }

    /**
     * A shipping rate's cost after the shipping rules.
     *
     * @param array<array-key, Rule> $rules by key
     * @param list<Line> $lines
     * @return array{float, array<array-key, float>} the new cost, and the discount each rule gave
     */
    public static function shipping(array $rules, array $lines, Context $context, string $methodId, string $rateId, int $zoneId, float $cost): array
    {
        $candidates = array_filter(self::sorted($rules), static fn(Rule $rule, string|int $key): bool => $rule->effect === Effect::Shipping
            && self::eligible($rule, $context, (string) $key)
            && ($rule->methods === [] || in_array($methodId, $rule->methods, true) || in_array($rateId, $rule->methods, true))
            && ($rule->zones === [] || in_array($zoneId, $rule->zones, true))
            && self::enoughOrdered($rule, $lines)
            && self::qualifies($rule, $lines, self::totals($lines)), ARRAY_FILTER_USE_BOTH);
        $exclusive = array_filter($candidates, static fn(Rule $rule): bool => $rule->exclusive);
        foreach ($exclusive as $key => $rule) {
            $discount = self::capped($rule, $cost - $rule->adjustment->apply($cost, $rule->value));
            if ($discount > 0) {
                return [round($cost - $discount, $context->decimals), [$key => round($discount, $context->decimals)]];
            }
        }
        $applied = [];
        foreach ($candidates as $key => $rule) {
            if ($rule->exclusive) {
                continue;
            }
            $discount = self::capped($rule, $cost - $rule->adjustment->apply($cost, $rule->value));
            if ($discount > 0) {
                $cost -= $discount;
                $applied[$key] = round($discount, $context->decimals);
            }
        }

        return [round($cost, $context->decimals), $applied];
    }

    /**
     * A product's price after the catalog rules.
     *
     * @param array<array-key, Rule> $rules by key
     * @param list<int> $categoryIds
     * @param list<int> $same other IDs of the same goods (translations)
     */
    public static function catalog(array $rules, int $productId, int $parentId, array $categoryIds, float $price, Context $context, array $same = []): float
    {
        $line = new Line('catalog', $productId, $parentId, $categoryIds, 1, $price, $same);
        $candidates = array_filter(self::sorted($rules), static fn(Rule $rule, string|int $key): bool => $rule->effect === Effect::Catalog && self::eligible($rule, $context, (string) $key) && self::targets($rule, $line), ARRAY_FILTER_USE_BOTH);
        foreach ($candidates as $rule) {
            if ($rule->exclusive && $rule->adjustment->apply($price, $rule->value) < $price) {
                return round($rule->adjustment->apply($price, $rule->value), $context->decimals);
            }
        }
        foreach ($candidates as $rule) {
            if (!$rule->exclusive) {
                $price = $rule->adjustment->apply($price, $rule->value);
            }
        }

        return round($price, $context->decimals);
    }

    /** Whether the rule may apply for this customer, now: on, in its dates and times, theirs, its code present, its limits not reached. */
    public static function eligible(Rule $rule, Context $context, string $key): bool
    {
        if (!$rule->enabled || ($rule->from !== null && $context->now < $rule->from) || ($rule->until !== null && $context->now >= $rule->until)) {
            return false;
        }
        if ($rule->times !== [] && array_filter($rule->times, static fn(WeekTime $time): bool => $time->has($context->now)) === []) {
            return false;
        }
        if (($rule->roles !== [] || $rule->customers !== [] || $rule->segments !== [])
            && array_intersect($rule->roles, $context->roles) === []
            && !in_array($context->customerId, $rule->customers, true)
            && array_intersect($rule->segments, $context->segments) === []) {
            return false;
        }
        $code = $rule->code === null ? null : strtolower($rule->code);
        if ($code !== null && !in_array($code, $context->coupons, true)) {
            return false;
        }
        if ($rule->coupons === CouponPolicy::NotWithCoupons && array_diff($context->coupons, $code === null ? [] : [$code]) !== []) {
            return false;
        }
        return ($rule->usageLimit === null || ($context->used[$key] ?? 0) < $rule->usageLimit)
            && ($rule->customerLimit === null || ($context->usedByCustomer[$key] ?? 0) < $rule->customerLimit);
    }

    /** Whether the rule targets this line. */
    public static function targets(Rule $rule, Line $line): bool
    {
        if (self::listed($line, $rule->excludeProducts)) {
            return false;
        }

        return ($rule->products === [] && $rule->categories === []) || self::listed($line, $rule->products) || array_intersect($line->categoryIds, $rule->categories) !== [];
    }

    /**
     * The rule's discount on each matching line, from the totals the earlier rules left.
     *
     * @param list<Line> $lines
     * @param array<array-key, float> $totals
     * @return array<array-key, float>
     */
    private static function discounts(Rule $rule, array $lines, array $totals, Context $context): array
    {
        $matching = array_values(array_filter($lines, static fn(Line $line): bool => $line->quantity > 0 && self::targets($rule, $line)));
        if ($matching === [] || !self::qualifies($rule, $matching, $totals)) {
            return [];
        }
        $unit = static fn(Line $line): float => $totals[$line->key] / (float) $line->quantity;
        $discounts = [];
        switch ($rule->effect) {
            case Effect::Product:
                foreach ($matching as $line) {
                    $discounts[$line->key] = ($unit($line) - $rule->adjustment->apply($unit($line), $rule->value)) * (float) $line->quantity;
                }
                break;
            case Effect::Order:
                $subtotal = array_sum(array_map(static fn(Line $line): float => $totals[$line->key], $matching));
                $off = $subtotal - $rule->adjustment->apply($subtotal, $rule->value);
                foreach ($matching as $line) {
                    $discounts[$line->key] = $subtotal > 0 ? $off * $totals[$line->key] / $subtotal : 0.0;
                }
                break;
            case Effect::Bulk:
                $value = $rule->tierValue(array_sum(array_map(static fn(Line $line): int => $line->quantity, $matching)));
                foreach ($value === null ? [] : $matching as $line) {
                    $discounts[$line->key] = ($unit($line) - $rule->adjustment->apply($unit($line), (float) $value)) * (float) $line->quantity;
                }
                break;
            case Effect::Tiered:
                $position = 0;
                foreach ($matching as $line) {
                    $discounts[$line->key] = 0.0;
                    for ($i = 0; $i < $line->quantity; ++$i) {
                        $value = $rule->tierValue(++$position);
                        if ($value !== null) {
                            $discounts[$line->key] += $unit($line) - $rule->adjustment->apply($unit($line), $value);
                        }
                    }
                }
                break;
            case Effect::BuyXGetY:
                $discounts = self::buyXGetY($rule, $lines, $matching, $unit);
                break;
            case Effect::Shipping:
            case Effect::Catalog:
                return [];
        }
        $total = array_sum($discounts);
        $scale = $rule->cap !== null && $total > $rule->cap ? $rule->cap / $total : 1.0;
        foreach ($discounts as $key => $amount) {
            $discounts[$key] = min($totals[$key], round($amount * $scale, $context->decimals + 2));
            if ($discounts[$key] <= 0) {
                unset($discounts[$key]);
            }
        }

        return $discounts;
    }

    /**
     * Buy X get Y: each round takes `buy` of the dearest buyable units and then `get` of the cheapest units on
     * offer that are left, and adjusts the latter.
     *
     * @param list<Line> $lines
     * @param list<Line> $matching
     * @param callable(Line): float $unit
     * @return array<array-key, float>
     */
    private static function buyXGetY(Rule $rule, array $lines, array $matching, callable $unit): array
    {
        $same = $rule->getProducts === [] && $rule->getCategories === [];
        $getRule = $same ? $rule : new Rule($rule->name, Effect::Product, products: $rule->getProducts, categories: $rule->getCategories, excludeProducts: $rule->excludeProducts);
        $offered = $same ? $matching : array_values(array_filter($lines, static fn(Line $line): bool => $line->quantity > 0 && self::targets($getRule, $line)));
        $buyable = self::units($matching, true, $unit);
        $cheapest = self::units($offered, false, $unit);
        $used = [];
        $discounts = [];
        $rounds = 0;
        while ($rule->maxApplications === null || $rounds < $rule->maxApplications) {
            $bought = self::take($buyable, $used, $rule->buy, array_column($cheapest, 0));
            $got = self::take($cheapest, $used + array_fill_keys($bought, true), $rule->get, []);
            if (count($bought) < $rule->buy || count($got) < $rule->get) {
                break;
            }
            foreach ([...$bought, ...$got] as $id) {
                $used[$id] = true;
            }
            foreach ($cheapest as [$id, $lineKey, $price]) {
                if (in_array($id, $got, true)) {
                    $discounts[$lineKey] = ($discounts[$lineKey] ?? 0.0) + $price - $rule->adjustment->apply($price, $rule->value);
                }
            }
            ++$rounds;
        }

        return $discounts;
    }

    /**
     * Every unit of the lines, dearest or cheapest first.
     *
     * @param list<Line> $pool
     * @param callable(Line): float $unit
     * @return list<array{string, string, float}> unit ID, line key, unit price
     */
    private static function units(array $pool, bool $dearestFirst, callable $unit): array
    {
        $list = [];
        foreach ($pool as $line) {
            for ($i = 0; $i < $line->quantity; ++$i) {
                $list[] = [$line->key . '#' . $i, $line->key, $unit($line)];
            }
        }
        usort($list, static fn(array $a, array $b): int => $dearestFirst ? $b[2] <=> $a[2] : $a[2] <=> $b[2]);

        return $list;
    }

    /**
     * Up to $count unit IDs from $pool not yet used, preferring units not in $avoid (so buying doesn't eat the
     * units on offer while others are left).
     *
     * @param list<array{string, string, float}> $pool
     * @param array<string, true> $used
     * @param list<string> $avoid
     * @return list<string>
     */
    private static function take(array $pool, array $used, int $count, array $avoid): array
    {
        $taken = [];
        foreach ([true, false] as $skipAvoided) {
            foreach ($pool as [$id]) {
                if (count($taken) >= $count) {
                    return $taken;
                }
                if (!isset($used[$id]) && !in_array($id, $taken, true) && !($skipAvoided && in_array($id, $avoid, true))) {
                    $taken[] = $id;
                }
            }
        }

        return $taken;
    }

    /**
     * Whether the matching lines reach the rule's minimum quantity and subtotal (and, when it targets items, exist).
     *
     * @param list<Line> $lines
     * @param array<array-key, float> $totals
     */
    private static function qualifies(Rule $rule, array $lines, array $totals): bool
    {
        $matching = array_filter($lines, static fn(Line $line): bool => $line->quantity > 0 && self::targets($rule, $line));
        if ($matching === [] && ($rule->products !== [] || $rule->categories !== [] || $rule->effect->onLines())) {
            return false;
        }

        return array_sum(array_map(static fn(Line $line): int => $line->quantity, $matching)) >= $rule->minQuantity
            && self::reaches(array_sum(array_map(static fn(Line $line): float => $totals[$line->key] ?? $line->total(), $matching)), $rule->minSubtotal);
    }

    /**
     * Whether the whole cart comes to what the rule needs, before any cart rule.
     *
     * @param list<Line> $lines
     */
    private static function enoughOrdered(Rule $rule, array $lines): bool
    {
        return self::reaches(array_sum(self::totals($lines)), $rule->minOrder);
    }

    /** Three items at 10.10 are 30.30, whatever a sum of floats says. */
    private static function reaches(float $sum, float $minimum): bool
    {
        return round($sum - $minimum, self::PRECISION) >= 0.0;
    }

    private static function capped(Rule $rule, float $discount): float
    {
        return $rule->cap === null ? $discount : min($rule->cap, $discount);
    }

    /** @param list<int> $ids */
    private static function listed(Line $line, array $ids): bool
    {
        return array_intersect([$line->productId, $line->parentId, ...$line->same], $ids) !== [];
    }

    /**
     * @param list<Line> $lines
     * @return array<array-key, float>
     */
    private static function totals(array $lines): array
    {
        $totals = [];
        foreach ($lines as $line) {
            $totals[$line->key] = $line->total();
        }

        return $totals;
    }

    /**
     * @param array<array-key, Rule> $rules
     * @return array<array-key, Rule>
     */
    private static function sorted(array $rules): array
    {
        uksort($rules, static fn(string|int $a, string|int $b): int => [$rules[$a]->priority, (string) $a] <=> [$rules[$b]->priority, (string) $b]);

        return $rules;
    }

    /**
     * @param array<array-key, array<array-key, float>> $applied by rule key, each by line key
     */
    private static function result(array $applied, Context $context): Result
    {
        $lines = [];
        $rules = [];
        foreach ($applied as $ruleKey => $discounts) {
            foreach ($discounts as $lineKey => $amount) {
                $lines[$lineKey] = ($lines[$lineKey] ?? 0.0) + $amount;
            }
            $rules[(string) $ruleKey] = round(array_sum($discounts), $context->decimals);
        }

        return new Result(array_map(static fn(float $amount): float => round($amount, $context->decimals), $lines), $rules);
    }
}
