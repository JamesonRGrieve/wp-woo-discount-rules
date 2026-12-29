<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooDiscountRules\Wp;

use WooDiscountRules\Read;

/**
 * Products that are the same goods under another ID: a product's translations, each a product of its own. A rule
 * for one is a rule for all.
 * A translation plugin answers the filters (wp-woo-polylang does); without one, a product is only itself.
 */
final class Same
{
    /** @return list<int> the variation's other IDs, then its product's */
    public static function products(int $productId, int $parentId = 0): array
    {
        $same = [];
        foreach (array_unique(array_filter([$productId, $parentId])) as $id) {
            $same = [...$same, ...self::ids(apply_filters('wp_woo_same_products', [$id], $id), [$id])];
        }

        return array_values(array_diff(array_unique($same), [$productId, $parentId]));
    }

    /**
     * @param list<int> $ids
     *
     * @return list<int> the categories and their translations
     */
    public static function categories(array $ids): array
    {
        return self::ids(apply_filters('wp_woo_same_categories', $ids), $ids);
    }

    /**
     * @param list<int> $own
     *
     * @return list<int>
     */
    private static function ids(mixed $answer, array $own): array
    {
        return array_values(array_unique([...$own, ...array_values(Read::ints($answer))]));
    }
}
