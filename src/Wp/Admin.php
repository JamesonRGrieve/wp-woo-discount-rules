<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooDiscountRules\Wp;

use DateTimeImmutable;
use Exception;
use WC_Product;
use WC_Shipping_Zones;
use WooDiscountRules\Adjustment;
use WooDiscountRules\CouponPolicy;
use WooDiscountRules\Effect;
use WooDiscountRules\Read;
use WooDiscountRules\Rule;
use WooDiscountRules\TierLines;
use WooDiscountRules\WeekTime;
use WP_Post;

/**
 * Rules in the admin (Marketing → Discount rules): the list shows each rule's discount, dates, priority and uses;
 * a rule's screen edits every part of it. A rule is live while published; a draft or a rule switched off does
 * nothing. A rule the form can't accept isn't saved, and the screen says why.
 */
final class Admin
{
    private const DOMAIN = 'wp-woo-discount-rules';
    private const NONCE = 'wcdr_rule';
    private const ERROR = 'wcdr_error_';

    public static function register(): void
    {
        add_filter('manage_' . Rules::POST_TYPE . '_posts_columns', self::columns(...));
        add_action('manage_' . Rules::POST_TYPE . '_posts_custom_column', self::column(...), 10, 2);
        add_action('add_meta_boxes_' . Rules::POST_TYPE, self::metaBoxes(...));
        add_action('save_post_' . Rules::POST_TYPE, self::save(...), 10, 2);
        add_action('admin_notices', self::notice(...));
        add_action('admin_enqueue_scripts', self::scripts(...));
    }

    /** @return array<string, string> */
    public static function columns(mixed $columns): array
    {
        return [
            'cb' => '<input type="checkbox">',
            'title' => __('Rule', self::DOMAIN),
            'wcdr_discount' => __('Discount', self::DOMAIN),
            'wcdr_dates' => __('Dates', self::DOMAIN),
            'wcdr_priority' => __('Priority', self::DOMAIN),
            'wcdr_used' => __('Used', self::DOMAIN),
        ];
    }

    public static function column(mixed $column, mixed $id): void
    {
        if (!is_int($id)) {
            return;
        }
        $rule = Rules::get($id);
        if ($rule === null) {
            return;
        }
        $text = match ($column) {
            'wcdr_discount' => self::summary($rule),
            'wcdr_dates' => self::dates($rule),
            'wcdr_priority' => (string) $rule->priority,
            'wcdr_used' => (string) Rules::uses($id) . ($rule->usageLimit === null ? '' : ' / ' . $rule->usageLimit),
            default => null,
        };
        if ($text !== null) {
            echo esc_html($text);
        }
    }

    public static function scripts(): void
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if ($screen !== null && $screen->post_type === Rules::POST_TYPE) {
            wp_enqueue_script('wc-enhanced-select');
            wp_enqueue_style('woocommerce_admin_styles');
        }
    }

    public static function metaBoxes(): void
    {
        add_meta_box('wcdr-rule', __('Rule', self::DOMAIN), self::box(...), Rules::POST_TYPE, 'normal', 'high');
    }

    public static function box(WP_Post $post): void
    {
        $rule = Rules::get($post->ID) ?? new Rule('-', Effect::Product);
        wp_nonce_field(self::NONCE, '_wcdr_nonce');
        echo '<p class="description">' . esc_html__('Rules apply before coupons: coupons then apply to the discounted prices. Lower priorities apply first, each to the prices the earlier ones left. An exclusive rule that applies is the only one that does.', self::DOMAIN) . '</p>';
        echo '<table class="form-table" role="presentation"><tbody>';
        self::row(__('Discount', self::DOMAIN), self::select('effect', self::effects(), $rule->effect->value)
            . ' ' . self::select('adjustment', self::adjustments(), $rule->adjustment->value)
            . ' ' . self::number('value', $rule->value, '0.01'));
        self::row(__('Live', self::DOMAIN), self::check('enabled', $rule->enabled, __('On', self::DOMAIN))
            . ' ' . self::check('exclusive', $rule->exclusive, __('Exclusive', self::DOMAIN))
            . ' <label>' . esc_html__('Priority', self::DOMAIN) . ' ' . self::number('priority', $rule->priority, '1') . '</label>');
        self::row(__('Dates', self::DOMAIN), '<label>' . esc_html__('From', self::DOMAIN) . ' ' . self::date('from', $rule->from) . '</label> <label>' . esc_html__('Until', self::DOMAIN) . ' ' . self::date('until', $rule->until) . '</label>');
        self::row(__('Times of the week', self::DOMAIN), '<textarea name="wcdr[times]" rows="3" cols="30" class="code">' . esc_textarea(implode("\n", array_map(static fn(WeekTime $time): string => $time->format(), $rule->times))) . '</textarea>'
            . '<p class="description">' . esc_html__('Only then, by the shop\'s clock: one a line, e.g. "fri 17:00-19:00". Days are mon, tue, wed, thu, fri, sat, sun. Empty: always.', self::DOMAIN) . '</p>');
        self::row(__('Coupons', self::DOMAIN), self::select('coupons', [
            CouponPolicy::Combine->value => __('Applies alongside coupons', self::DOMAIN),
            CouponPolicy::NotWithCoupons->value => __('Not while a coupon is applied', self::DOMAIN),
        ], $rule->coupons->value) . ' <label>' . esc_html__('Only with code', self::DOMAIN) . ' ' . self::text('code', $rule->code ?? '') . '</label>'
            . '<p class="description">' . esc_html__('With a code, the rule applies only while a coupon with that code is on the cart.', self::DOMAIN) . '</p>');
        self::row(__('Products', self::DOMAIN), self::products('products', $rule->products));
        self::row(__('Categories', self::DOMAIN), self::categories('categories', $rule->categories)
            . '<p class="description">' . esc_html__('No products and no categories: every item.', self::DOMAIN) . '</p>');
        self::row(__('Never these products', self::DOMAIN), self::products('exclude_products', $rule->excludeProducts));
        self::row(__('Minimums', self::DOMAIN), '<label>' . esc_html__('Quantity', self::DOMAIN) . ' ' . self::number('min_quantity', $rule->minQuantity, '1') . '</label> <label>' . esc_html__('Subtotal', self::DOMAIN) . ' ' . self::number('min_subtotal', $rule->minSubtotal, '0.01') . '</label> <label>' . esc_html__('Whole order', self::DOMAIN) . ' ' . self::number('min_order', $rule->minOrder, '0.01') . '</label>'
            . '<p class="description">' . esc_html__('Quantity and subtotal count the targeted items. The whole order counts everything in the cart, before discounts.', self::DOMAIN) . '</p>');
        self::row(__('Buy X get Y', self::DOMAIN), '<label>' . esc_html__('Buy', self::DOMAIN) . ' ' . self::number('buy', $rule->buy, '1') . '</label> <label>' . esc_html__('Get', self::DOMAIN) . ' ' . self::number('get', $rule->get, '1') . '</label> <label>' . esc_html__('At most, per order', self::DOMAIN) . ' ' . self::number('max_applications', $rule->maxApplications, '1') . '</label>'
            . '<p class="description">' . esc_html__('The units got are the cheapest. Leave the items got empty to get from the targeted items.', self::DOMAIN) . '</p>'
            . self::products('get_products', $rule->getProducts) . ' ' . self::categories('get_categories', $rule->getCategories));
        self::row(__('Tiers', self::DOMAIN), '<textarea name="wcdr[tiers]" rows="4" cols="30" class="code">' . esc_textarea(TierLines::format($rule->tiers)) . '</textarea>'
            . '<p class="description">' . esc_html__('Bulk and tiered pricing: one tier a line, "from quantity: value", e.g. "10: 15".', self::DOMAIN) . '</p>');
        self::row(__('Customers', self::DOMAIN), self::roles($rule->roles) . ' ' . self::customers($rule->customers)
            . ' <label>' . esc_html__('Segments', self::DOMAIN) . ' ' . self::text('segments', implode(', ', $rule->segments)) . '</label>'
            . '<p class="description">' . esc_html__('Any of these roles, customers or segments. All empty: everyone.', self::DOMAIN) . '</p>');
        self::row(__('Shipping', self::DOMAIN), self::methods($rule->methods) . ' ' . self::zones($rule->zones)
            . '<p class="description">' . esc_html__('Shipping discounts: on these methods and zones (empty: all). 100% off is free shipping.', self::DOMAIN) . '</p>');
        self::row(__('Limits', self::DOMAIN), '<label>' . esc_html__('Largest discount per order', self::DOMAIN) . ' ' . self::number('cap', $rule->cap, '0.01') . '</label> <label>' . esc_html__('Uses in all', self::DOMAIN) . ' ' . self::number('usage_limit', $rule->usageLimit, '1') . '</label> <label>' . esc_html__('Uses per customer', self::DOMAIN) . ' ' . self::number('customer_limit', $rule->customerLimit, '1') . '</label>'
            /* translators: %d: how many orders used the rule */
            . '<p class="description">' . esc_html(sprintf(__('Used by %d orders so far.', self::DOMAIN), Rules::uses($post->ID))) . '</p>');
        if ($rule->externalId !== null) {
            self::row(__('Mirrored from', self::DOMAIN), '<code>' . esc_html($rule->externalId) . '</code>');
        }
        echo '</tbody></table>';
    }

    public static function save(mixed $id, mixed $post): void
    {
        if (!is_int($id) || !$post instanceof WP_Post || !isset($_POST['_wcdr_nonce']) || !is_string($_POST['_wcdr_nonce'])
            || wp_verify_nonce(sanitize_key($_POST['_wcdr_nonce']), self::NONCE) === false || !current_user_can('edit_post', $id)) {
            return;
        }
        $form = Read::array(wp_unslash($_POST['wcdr'] ?? []));
        $current = Rules::get($id);
        try {
            $rule = self::fromForm($form, $post->post_title, $current?->externalId);
        } catch (Exception $e) {
            set_transient(self::ERROR . get_current_user_id(), $e->getMessage(), 60);

            return;
        }
        remove_action('save_post_' . Rules::POST_TYPE, self::save(...));
        Rules::save($rule, $id);
    }

    public static function notice(): void
    {
        $error = Read::string(get_transient(self::ERROR . get_current_user_id()));
        if ($error !== null) {
            delete_transient(self::ERROR . get_current_user_id());
            /* translators: %s: why the rule was refused */
            echo '<div class="notice notice-error"><p>' . esc_html(sprintf(__('The rule was not saved: %s', self::DOMAIN), $error)) . '</p></div>';
        }
    }

    /**
     * @param array<mixed> $form
     */
    public static function fromForm(array $form, string $name, ?string $externalId): Rule
    {
        $string = static fn(string $key): string => sanitize_text_field(Read::string($form[$key] ?? null) ?? '');
        $number = static fn(string $key): ?float => is_numeric($form[$key] ?? null) ? (float) $form[$key] : null;
        $int = static fn(string $key): ?int => is_numeric($form[$key] ?? null) ? (int) $form[$key] : null;
        $ints = static fn(string $key): array => array_values(array_filter(array_map(Read::int(...), Read::array($form[$key] ?? null)), static fn(int $v): bool => $v > 0));
        $strings = static fn(string $key): array => array_values(array_filter(array_map(sanitize_text_field(...), Read::strings($form[$key] ?? null)), static fn(string $v): bool => $v !== ''));
        $date = static function (string $key) use ($string): ?DateTimeImmutable {
            $value = $string($key);

            return $value === '' ? null : new DateTimeImmutable($value, wp_timezone());
        };
        $code = $string('code');
        $tiers = TierLines::parse(sanitize_textarea_field(Read::string($form['tiers'] ?? null) ?? ''));
        $zones = array_values(array_map(static fn(mixed $v): int => is_numeric($v) ? (int) $v : -1, Read::array($form['zones'] ?? null)));

        return new Rule(
            trim($name) === '' ? __('Untitled rule', self::DOMAIN) : $name,
            Effect::tryFrom($string('effect')) ?? Effect::Product,
            Adjustment::tryFrom($string('adjustment')) ?? Adjustment::Percent,
            $number('value') ?? 0.0,
            isset($form['enabled']),
            $int('priority') ?? 10,
            isset($form['exclusive']),
            CouponPolicy::tryFrom($string('coupons')) ?? CouponPolicy::Combine,
            $code === '' ? null : $code,
            $date('from'),
            $date('until'),
            $ints('products'),
            $ints('categories'),
            $ints('exclude_products'),
            $int('min_quantity') ?? 0,
            $number('min_subtotal') ?? 0.0,
            $int('buy') ?? 0,
            $int('get') ?? 0,
            $ints('get_products'),
            $ints('get_categories'),
            $int('max_applications'),
            $tiers,
            $strings('roles'),
            $ints('customers'),
            array_values(array_filter(array_map(trim(...), explode(',', $string('segments'))), static fn(string $v): bool => $v !== '')),
            $strings('methods'),
            array_values(array_filter($zones, static fn(int $v): bool => $v >= 0)),
            $number('cap'),
            $int('usage_limit'),
            $int('customer_limit'),
            $externalId,
            $number('min_order') ?? 0.0,
            WeekTime::parseLines(sanitize_textarea_field(Read::string($form['times'] ?? null) ?? '')),
        );
    }

    private static function summary(Rule $rule): string
    {
        $value = $rule->adjustment === Adjustment::Percent ? (string) $rule->value . '%' : html_entity_decode(wp_strip_all_tags(wc_price($rule->value)));

        return self::effects()[$rule->effect->value] . ($rule->tiers === [] ? ': ' . $value : '') . ($rule->enabled ? '' : ' (' . __('off', self::DOMAIN) . ')');
    }

    private static function dates(Rule $rule): string
    {
        $option = Read::string(get_option('date_format', 'Y-m-d')) ?? '';
        $format = $option !== '' ? $option : 'Y-m-d';
        $shown = static fn(?DateTimeImmutable $at): string => $at === null ? '' : (string) wp_date($format, $at->getTimestamp());
        $from = $shown($rule->from);
        $until = $shown($rule->until);

        $times = implode(', ', array_map(static fn(WeekTime $time): string => $time->format(), $rule->times));
        $dates = trim($from . ' – ' . $until, ' –');
        if ($times !== '') {
            return $dates === '' ? $times : $dates . ', ' . $times;
        }

        return $dates === '' ? __('Always', self::DOMAIN) : $dates;
    }

    /** @return array<string, string> */
    private static function effects(): array
    {
        return [
            Effect::Product->value => __('Each item', self::DOMAIN),
            Effect::Order->value => __('Order subtotal', self::DOMAIN),
            Effect::BuyXGetY->value => __('Buy X get Y', self::DOMAIN),
            Effect::Bulk->value => __('Bulk pricing', self::DOMAIN),
            Effect::Tiered->value => __('Tiered pricing', self::DOMAIN),
            Effect::Shipping->value => __('Shipping', self::DOMAIN),
            Effect::Catalog->value => __('Catalog price', self::DOMAIN),
        ];
    }

    /** @return array<string, string> */
    private static function adjustments(): array
    {
        return [
            Adjustment::Percent->value => __('% off', self::DOMAIN),
            Adjustment::AmountOff->value => __('amount off', self::DOMAIN),
            Adjustment::FixedPrice->value => __('fixed price', self::DOMAIN),
        ];
    }

    private static function row(string $label, string $field): void
    {
        echo '<tr><th scope="row">' . esc_html($label) . '</th><td>' . $field . '</td></tr>'; // fields are escaped where built
    }

    /** @param array<array-key, string> $options */
    private static function select(string $name, array $options, string $current): string
    {
        $html = '<select name="wcdr[' . esc_attr($name) . ']">';
        foreach ($options as $value => $label) {
            $html .= '<option value="' . esc_attr((string) $value) . '"' . selected((string) $value, $current, false) . '>' . esc_html($label) . '</option>';
        }

        return $html . '</select>';
    }

    /**
     * @param array<array-key, string> $options
     * @param list<string> $chosen
     */
    private static function multi(string $name, array $options, array $chosen, string $placeholder): string
    {
        $html = '<select multiple class="wc-enhanced-select" style="min-width:16em" name="wcdr[' . esc_attr($name) . '][]" data-placeholder="' . esc_attr($placeholder) . '" aria-label="' . esc_attr($placeholder) . '">';
        foreach ($options as $value => $label) {
            $html .= '<option value="' . esc_attr((string) $value) . '"' . (in_array((string) $value, $chosen, true) ? ' selected' : '') . '>' . esc_html($label) . '</option>';
        }

        return $html . '</select>';
    }

    private static function number(string $name, int|float|null $value, string $step): string
    {
        return '<input type="number" min="0" step="' . esc_attr($step) . '" class="small-text" name="wcdr[' . esc_attr($name) . ']" value="' . esc_attr($value === null ? '' : (string) $value) . '">';
    }

    private static function text(string $name, string $value): string
    {
        return '<input type="text" class="regular-text" name="wcdr[' . esc_attr($name) . ']" value="' . esc_attr($value) . '">';
    }

    private static function check(string $name, bool $checked, string $label): string
    {
        return '<label><input type="checkbox" name="wcdr[' . esc_attr($name) . ']" value="1"' . checked($checked, true, false) . '> ' . esc_html($label) . '</label>';
    }

    private static function date(string $name, ?DateTimeImmutable $value): string
    {
        $local = $value?->setTimezone(wp_timezone())->format('Y-m-d\TH:i') ?? '';

        return '<input type="datetime-local" name="wcdr[' . esc_attr($name) . ']" value="' . esc_attr($local) . '">';
    }

    /** @param list<int> $ids */
    private static function products(string $name, array $ids): string
    {
        $html = '<select multiple class="wc-product-search" style="min-width:20em" name="wcdr[' . esc_attr($name) . '][]" data-action="woocommerce_json_search_products_and_variations" data-placeholder="' . esc_attr__('Search for a product…', self::DOMAIN) . '" aria-label="' . esc_attr__('Products', self::DOMAIN) . '">';
        foreach ($ids as $id) {
            $product = wc_get_product($id);
            if ($product instanceof WC_Product) {
                $html .= '<option value="' . esc_attr((string) $id) . '" selected>' . esc_html(wp_strip_all_tags($product->get_formatted_name())) . '</option>';
            }
        }

        return $html . '</select>';
    }

    /** @param list<int> $ids */
    private static function categories(string $name, array $ids): string
    {
        $terms = get_terms(['taxonomy' => 'product_cat', 'hide_empty' => false]);
        $options = [];
        foreach (is_array($terms) ? $terms : [] as $term) {
            $options[(string) $term->term_id] = $term->name;
        }

        return self::multi($name, $options, array_map(strval(...), $ids), __('Categories', self::DOMAIN));
    }

    /** @param list<string> $chosen */
    private static function roles(array $chosen): string
    {
        $options = [];
        foreach (wp_roles()->get_names() as $role => $label) {
            $options[(string) $role] = translate_user_role($label);
        }

        return self::multi('roles', $options, $chosen, __('Roles', self::DOMAIN));
    }

    /** @param list<int> $ids */
    private static function customers(array $ids): string
    {
        $html = '<select multiple class="wc-customer-search" style="min-width:16em" name="wcdr[customers][]" data-placeholder="' . esc_attr__('Customers', self::DOMAIN) . '" aria-label="' . esc_attr__('Customers', self::DOMAIN) . '">';
        foreach ($ids as $id) {
            $user = get_userdata($id);
            if ($user !== false) {
                $html .= '<option value="' . esc_attr((string) $id) . '" selected>' . esc_html($user->display_name . ' (' . $user->user_email . ')') . '</option>';
            }
        }

        return $html . '</select>';
    }

    /** @param list<string> $chosen */
    private static function methods(array $chosen): string
    {
        $options = [];
        foreach (WC()->shipping()->get_shipping_methods() as $id => $method) {
            $options[(string) $id] = $method->get_method_title();
        }

        return self::multi('methods', $options, $chosen, __('Shipping methods', self::DOMAIN));
    }

    /** @param list<int> $chosen */
    private static function zones(array $chosen): string
    {
        $options = ['0' => __('Locations not covered by your other zones', self::DOMAIN)];
        foreach (Read::rows(WC_Shipping_Zones::get_zones()) as $zone) {
            $name = Read::string($zone['zone_name'] ?? null);
            $id = Read::scalar($zone['id'] ?? null);
            if ($name !== null && is_numeric($id)) {
                $options[(int) $id] = $name;
            }
        }

        return self::multi('zones', $options, array_map(strval(...), $chosen), __('Shipping zones', self::DOMAIN));
    }
}
