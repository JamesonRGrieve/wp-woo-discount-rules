<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooDiscountRules\Wp;

use InvalidArgumentException;
use WooDiscountRules\Rule;
use WP_Post;
use wpdb;

/**
 * The plugin's PHP API, and where rules are kept: a `wcdr_rule` post per rule (published = live), its rule as
 * JSON meta, its external ID beside it, and its use counts. Saving is idempotent: a rule saved as it already is
 * writes nothing.
 *
 * ```php
 * use WooDiscountRules\Effect;
 * use WooDiscountRules\Rule;
 * use WooDiscountRules\Wp\Rules;
 *
 * $id = Rules::upsert('shopify:gid://shopify/DiscountAutomaticNode/1', new Rule(
 *     'Buy 2 get 1 free',
 *     Effect::BuyXGetY,
 *     value: 100,
 *     buy: 2,
 *     get: 1,
 *     categories: [$tees],
 *     externalId: 'shopify:gid://shopify/DiscountAutomaticNode/1',
 * ));
 * Rules::remove('shopify:gid://shopify/DiscountAutomaticNode/1');   // gone from the source
 * Rules::setSegments($userId, ['wholesale']);                      // a customer's segments
 * ```
 */
final class Rules
{
    public const POST_TYPE = 'wcdr_rule';
    public const DATA = '_wcdr_rule';
    public const EXTERNAL = '_wcdr_external';
    public const USED = '_wcdr_used';
    public const USED_BY = '_wcdr_used_by';
    public const SEGMENTS = 'wcdr_segments';
    /** Bumped on every rule change, so cached variation price ranges are rebuilt. */
    public const VERSION = 'wcdr_version';

    private const DOMAIN = 'wp-woo-discount-rules';
    private const LOCK_SECONDS = 10;

    /** @var array<array-key, Rule>|null */
    private static ?array $live = null;

    public static function register(): void
    {
        register_post_type(self::POST_TYPE, [
            'labels' => [
                'name' => __('Discount rules', self::DOMAIN),
                'singular_name' => __('Discount rule', self::DOMAIN),
                'add_new_item' => __('Add discount rule', self::DOMAIN),
                'edit_item' => __('Edit discount rule', self::DOMAIN),
                'search_items' => __('Search discount rules', self::DOMAIN),
                'not_found' => __('No discount rules yet.', self::DOMAIN),
            ],
            'public' => false,
            'show_ui' => true,
            'show_in_menu' => 'woocommerce-marketing',
            'supports' => ['title'],
            'capability_type' => 'shop_coupon',
            'map_meta_cap' => true,
        ]);
    }

    public static function get(int $id): ?Rule
    {
        $post = get_post($id);

        return $post instanceof WP_Post && $post->post_type === self::POST_TYPE ? Rule::fromJson(get_post_meta($id, self::DATA, true)) : null;
    }

    /**
     * The published rules, by post ID (as a string key).
     *
     * @return array<array-key, Rule>
     */
    public static function live(): array
    {
        if (self::$live === null) {
            self::$live = [];
            foreach (self::ids([], 'publish') as $id) {
                $rule = self::get($id);
                if ($rule !== null) {
                    self::$live[(string) $id] = $rule;
                }
            }
        }

        return self::$live;
    }

    /** The rule mirrored with this external ID, if any (in any status but the trash). */
    public static function find(string $externalId): ?int
    {
        return self::ids([self::EXTERNAL => $externalId], 'any')[0] ?? null;
    }

    /** Creates the rule (published), or with $id updates it; returns its ID. Writes nothing when it is already so. */
    public static function save(Rule $rule, ?int $id = null): int
    {
        $current = $id === null ? null : self::get($id);
        $post = $id === null ? null : get_post($id);
        if ($id !== null && $current !== null && $current->equals($rule) && $post instanceof WP_Post && $post->post_title === $rule->name) {
            return $id;
        }
        $fields = ['post_title' => $rule->name, 'menu_order' => $rule->priority];
        if (!$post instanceof WP_Post || $post->post_type !== self::POST_TYPE) {
            $id = wp_insert_post(['post_type' => self::POST_TYPE, 'post_status' => 'publish', ...$fields]);
        } elseif ($post->post_title !== $rule->name || $post->menu_order !== $rule->priority) {
            wp_update_post(['ID' => $post->ID, ...$fields]);
            $id = $post->ID;
        } else {
            $id = $post->ID;
        }
        if ($id < 1) {
            throw new InvalidArgumentException('The rule could not be saved.');
        }
        update_post_meta($id, self::DATA, wp_slash($rule->toJson()));
        if ($rule->externalId === null) {
            delete_post_meta($id, self::EXTERNAL);
        } else {
            update_post_meta($id, self::EXTERNAL, $rule->externalId);
        }
        self::changed();

        return $id;
    }

    /**
     * Creates or updates the rule mirrored with this external ID; returns its ID. Writes nothing when it is already so.
     *
     * @api
     */
    public static function upsert(string $externalId, Rule $rule): int
    {
        return self::save($rule, self::find($externalId));
    }

    /**
     * Trashes the rule mirrored with this external ID; returns whether there was one.
     *
     * @api
     */
    public static function remove(string $externalId): bool
    {
        $id = self::find($externalId);
        if ($id === null) {
            return false;
        }
        wp_trash_post($id);
        self::changed();

        return true;
    }

    /**
     * Sets a customer's segments (rules can target them); returns whether anything changed.
     *
     * @api
     *
     * @param list<string> $segments
     */
    public static function setSegments(int $userId, array $segments): bool
    {
        $segments = array_values(array_unique($segments));
        sort($segments);
        if ($userId < 1 || self::segments($userId) === $segments) {
            return false;
        }
        if ($segments === []) {
            delete_user_meta($userId, self::SEGMENTS);
        } else {
            update_user_meta($userId, self::SEGMENTS, $segments);
        }
        self::changed();

        return true;
    }

    /** @return list<string> */
    public static function segments(int $userId): array
    {
        $segments = $userId > 0 ? get_user_meta($userId, self::SEGMENTS, true) : [];

        return is_array($segments) ? array_values(array_filter($segments, is_string(...))) : [];
    }

    /**
     * Each live rule's uses so far.
     *
     * @return array<array-key, int>
     */
    public static function used(): array
    {
        $used = [];
        foreach (array_keys(self::live()) as $id) {
            $used[(string) $id] = self::uses((int) $id);
        }

        return $used;
    }

    /**
     * One customer's uses of each live rule.
     *
     * @return array<array-key, int>
     */
    public static function usedBy(?string $customer): array
    {
        $used = [];
        foreach ($customer === null ? [] : array_keys(self::live()) as $id) {
            $used[(string) $id] = self::byCustomer((int) $id)[$customer] ?? 0;
        }

        return $used;
    }

    /** The rule's name when it has no use left, for anybody or for this customer; null when it has, or isn't live. */
    public static function usedUp(string $ruleId, ?string $customer): ?string
    {
        $rule = self::live()[$ruleId] ?? null;
        $mine = $customer === null ? 0 : (self::byCustomer((int) $ruleId)[$customer] ?? 0);

        return $rule !== null && (self::uses((int) $ruleId) >= ($rule->usageLimit ?? PHP_INT_MAX) || $mine >= ($rule->customerLimit ?? PHP_INT_MAX)) ? $rule->name : null;
    }

    /**
     * Counts a use of each rule by the customer: all of them, or none when one has reached its limit.
     *
     * @param list<string> $ruleIds
     * @return string|null the name of the rule that is used up; null when they were counted
     * @throws Busy when others kept the counts for too long; nothing was counted
     */
    public static function take(array $ruleIds, ?string $customer): ?string
    {
        if ($ruleIds === []) {
            return null;
        }

        return self::locked(static function () use ($ruleIds, $customer): ?string {
            foreach ($ruleIds as $ruleId) {
                wp_cache_delete((int) $ruleId, 'post_meta');
                $name = self::usedUp($ruleId, $customer);
                if ($name !== null) {
                    return $name;
                }
            }
            foreach ($ruleIds as $ruleId) {
                self::count((int) $ruleId, $customer, 1);
            }

            return null;
        });
    }

    /**
     * @param list<string> $ruleIds
     * @throws Busy when others kept the counts for too long; nothing was given back
     */
    public static function giveBack(array $ruleIds, ?string $customer): void
    {
        if ($ruleIds === []) {
            return;
        }
        self::locked(static function () use ($ruleIds, $customer): null {
            foreach ($ruleIds as $ruleId) {
                wp_cache_delete((int) $ruleId, 'post_meta');
                self::count((int) $ruleId, $customer, -1);
            }

            return null;
        });
    }

    private static function count(int $id, ?string $customer, int $sign): void
    {
        update_post_meta($id, self::USED, max(0, self::uses($id) + $sign));
        if ($customer !== null) {
            $by = self::byCustomer($id);
            $by[$customer] = max(0, ($by[$customer] ?? 0) + $sign);
            update_post_meta($id, self::USED_BY, wp_slash((string) wp_json_encode(array_filter($by))));
        }
    }

    /**
     * One order at a time: two that count at once would both see the last use as free.
     *
     * @template T
     * @param callable(): T $change
     * @return T
     * @throws Busy
     */
    private static function locked(callable $change): mixed
    {
        global $wpdb;
        $lock = ($wpdb instanceof wpdb ? $wpdb->prefix : '') . 'wcdr_uses';
        if (!Lock::take($lock, self::LOCK_SECONDS)) {
            throw new Busy('Other orders are using the discounts at this moment.');
        }
        try {
            return $change();
        } finally {
            Lock::free($lock);
        }
    }

    /** Forgets the cached rules and invalidates cached prices. */
    public static function changed(): void
    {
        self::$live = null;
        update_option(self::VERSION, (string) microtime(true), true);
    }

    /** How many orders used the rule. */
    public static function uses(int $id): int
    {
        $uses = get_post_meta($id, self::USED, true);

        return is_numeric($uses) ? (int) $uses : 0;
    }

    /** @return array<array-key, int> */
    private static function byCustomer(int $id): array
    {
        $raw = get_post_meta($id, self::USED_BY, true);
        $by = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($by) ? array_filter($by, is_int(...)) : [];
    }

    /**
     * @param array<string, string> $meta
     * @return list<int>
     */
    private static function ids(array $meta, string $status): array
    {
        $clauses = [];
        foreach ($meta as $key => $value) {
            $clauses[] = ['key' => $key, 'value' => $value];
        }
        $ids = get_posts([
            'post_type' => self::POST_TYPE,
            'post_status' => $status,
            'meta_query' => $clauses,
            'fields' => 'ids',
            'orderby' => 'ID',
            'order' => 'ASC',
            'posts_per_page' => -1,
            'no_found_rows' => true,
        ]);

        return array_values(array_filter($ids, is_int(...)));
    }
}
