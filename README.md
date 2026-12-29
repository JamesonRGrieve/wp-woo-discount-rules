# wp-woo-discount-rules

Discount rules beyond plain coupons for WooCommerce, enforced exactly as the source store enforced them.

A companion to [wp-woo-idempotent-importer](https://github.com/JamesonRGrieve/wp-woo-idempotent-importer):
the importer mirrors stores from Shopify, BigCommerce, Squarespace, Wix, Magento, Lightspeed, Ecwid, Etsy and
Square into WooCommerce, and must enforce everything the source store enforced. Where WooCommerce can't hold
a concern natively, a companion plugin like this one holds it, one plugin per concern.

## Scope

- Automatic (codeless) discounts and buy-X-get-Y.
- Minimum quantity; per-customer and once-per-customer limits.
- Shipping discounts and free shipping limited to products, methods or zones.
- Capped and stepped discounts; customer-group and segment targeting; schedules.
- Catalog price rules, tiered and bulk pricing.

## What it does

A **rule** discounts one of:

| Effect | Discounts |
|---|---|
| Each item | every unit of the targeted items: % off, an amount off, or a fixed price |
| Order subtotal | the targeted items' subtotal: % off, or an amount spread across them |
| Buy X get Y | for every X units bought, the Y cheapest units on offer (100% off is free) |
| Bulk pricing | every targeted unit at the tier the quantity reaches |
| Tiered pricing | each unit at the tier its own position reaches (units 1–9 at one price, 10+ at the next) |
| Shipping | the shipping rates on chosen methods and zones (100% off is free shipping) |
| Catalog price | the product's own price, shown as a sale price everywhere |

Each rule can be limited to products and categories (with exclusions), to customers by role, account or
segment, to dates and times of the week, to a minimum quantity or subtotal of the targeted items or a minimum for the
whole order, to a coupon code on the cart, and to a number of uses in
all and per customer; a cap limits its discount per order.

**How rules combine:** catalog rules set product prices; cart rules then apply by priority (lowest first), each
to the prices the earlier ones left; WooCommerce coupons apply last, to the discounted prices. A rule can stand
aside while a coupon is applied. An exclusive rule that applies is the only one that does. Uses are counted
before an order is paid, so a rule is never used more often than its limit, even by orders at the same moment; they
are given back when the order is cancelled or fails. When a discount in somebody's cart runs out before they order, they
are told, and can order at the new price.

Rules are edited under **Marketing → Discount rules** (a rule is live while published and switched on). Cart lines
show their price before the rules struck through.

## PHP API

```php
use WooDiscountRules\Adjustment;
use WooDiscountRules\Effect;
use WooDiscountRules\Rule;
use WooDiscountRules\Tier;
use WooDiscountRules\WeekTime;
use WooDiscountRules\Wp\Rules;

// A rule mirrored from another system: found again by its external ID; unchanged, it writes nothing.
$id = Rules::upsert('shopify:gid://shopify/DiscountAutomaticNode/1', new Rule(
    'Buy 2 tees, get 1 free',
    Effect::BuyXGetY,
    value: 100,
    buy: 2,
    get: 1,
    categories: [$tees],
    customerLimit: 1,
    externalId: 'shopify:gid://shopify/DiscountAutomaticNode/1',
));
Rules::upsert('magento:catalogrule:4', new Rule('Wholesale', Effect::Catalog, value: 15, segments: ['wholesale'], externalId: 'magento:catalogrule:4'));
Rules::upsert('bigcommerce:bulk:12', new Rule('Mug bulk', Effect::Bulk, Adjustment::FixedPrice, products: [$mug],
    tiers: [new Tier(10, 9.5), new Tier(50, 8)], externalId: 'bigcommerce:bulk:12'));

// Fridays from 17:00 to 19:00 and Saturday nights, on orders of 40 or more.
Rules::upsert('square:rule:7', new Rule('Happy hour', Effect::Product, value: 20, externalId: 'square:rule:7',
    minOrder: 40, times: [WeekTime::parse('fri 17:00-19:00'), WeekTime::parse('sat 22:00-02:00')]));

Rules::remove('shopify:gid://shopify/DiscountAutomaticNode/1');  // gone from the source
Rules::setSegments($userId, ['wholesale']);                     // segments rules can target
Rules::get($id);                                                // the rule, or null
Rules::live();                                                  // published rules, by ID
```

`Rule` refuses what can't be enforced (a percentage over 100, buy X get Y without X and Y, bulk pricing without
tiers, a catalog rule with a code or a minimum order, dates that end before they start). The engine (`Engine::cart`,
`Engine::shipping`, `Engine::catalog`) works without WordPress.

## Status

The rule model, engine, cart, shipping and catalog pricing, use counting and the admin screens are built, with
unit tests. It has not yet been run end to end on a real WooCommerce store.

## Development

```
composer install   # also wires the pre-commit hook
bash tools/ci.sh <result dir>   # the whole gate, in podman: format, types, tests, coverage, ratchets, audit
```

## License

AGPL-3.0-or-later.
