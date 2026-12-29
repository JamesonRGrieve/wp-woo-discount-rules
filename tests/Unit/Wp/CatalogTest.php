<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooDiscountRules\Tests\Unit\Wp;

use DateTimeImmutable;
use WooDiscountRules\Effect;
use WooDiscountRules\Rule;
use WooDiscountRules\Wp\Catalog;
use WooDiscountRules\Wp\Rules;

final class CatalogTest extends ShopTestCase
{
    /** WooCommerce keeps a variable product's price range under this key for a month. */
    public function testCachedPriceRangesEndWithTheRule(): void
    {
        $mug = self::product('Dated mug', '20');
        $rule = static fn(string $name, ?string $from, ?string $until): int => Rules::upsert("test:{$name}", new Rule(
            $name,
            Effect::Catalog,
            value: 10,
            from: $from === null ? null : new DateTimeImmutable($from),
            until: $until === null ? null : new DateTimeImmutable($until),
            products: [$mug],
            externalId: "test:{$name}",
        ));
        $live = $rule('live', '-1 day', '+1 day');
        $rule('over', null, '-1 day');
        $rule('coming', '+1 day', null);

        $hash = Catalog::hash(['theirs']);

        self::assertSame('theirs', $hash[0]);
        $key = $hash[1] ?? null;
        self::assertIsString($key);
        self::assertSame((string) $live, explode(':', $key)[2], 'only the rule that applies now');
        self::assertSame('18', (string) (wc_get_product($mug) ?: self::fail('the mug'))->get_price());

        foreach (['live', 'over', 'coming'] as $name) {
            Rules::remove("test:{$name}");
        }
        self::assertSame(['theirs'], Catalog::hash(['theirs']), 'no catalog rules, no key');
    }
}
