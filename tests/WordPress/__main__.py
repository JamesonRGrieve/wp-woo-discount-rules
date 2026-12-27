# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 Jameson Grieve
"""Discount rules from the shelf to the order, and how often they may be used, on a real WordPress and WooCommerce.

python3 -I tests/WordPress <site url>, with WP set to the wp command.
"""

import sys

from shop import Shop, Visitor, at, together

SETUP = r"""
use WooDiscountRules\Adjustment;
use WooDiscountRules\Effect;
use WooDiscountRules\Rule;
use WooDiscountRules\Tier;
use WooDiscountRules\Wp\Rules;
$make = static function (string $name, string $price): int {
    $product = new WC_Product_Simple();
    $product->set_name($name);
    $product->set_regular_price($price);
    return $product->save();
};
$ids = ['shelf' => $make('Shelf', '40'), 'pen' => $make('Pen', '10'), 'mug' => $make('Mug', '20'),
    'lamp' => $make('Lamp', '100'), 'rug' => $make('Rug', '50')];
Rules::save(new Rule('Shelf week', Effect::Catalog, Adjustment::Percent, 25, products: [$ids['shelf']]));
Rules::save(new Rule('Pens by the box', Effect::Bulk, Adjustment::Percent, 0, products: [$ids['pen']],
    tiers: [new Tier(5, 10), new Tier(10, 20)]));
Rules::save(new Rule('Third mug free', Effect::BuyXGetY, Adjustment::Percent, 100, products: [$ids['mug']],
    buy: 2, get: 1));
$ids['few'] = Rules::save(new Rule('First two lamps', Effect::Product, Adjustment::Percent, 50,
    products: [$ids['lamp']], usageLimit: 2));
$ids['once'] = Rules::save(new Rule('Once each', Effect::Product, Adjustment::Percent, 50, products: [$ids['rug']],
    customerLimit: 1));
echo wp_json_encode($ids);
"""
DECLINE = r"""
wp_mkdir_p(WP_CONTENT_DIR . '/mu-plugins');
file_put_contents(WP_CONTENT_DIR . '/mu-plugins/decline.php', '<?php add_action(
    "woocommerce_rest_checkout_process_payment_with_context",
    static function () { throw new Exception("Declined"); }, 1);');
"""


def uses(shop: Shop, rule: str) -> int:
    """Read how often a rule was used."""
    return int(shop.php(f"echo WooDiscountRules\\Wp\\Rules::uses({shop.id[rule]});"))


def priced(shop: Shop) -> None:
    """Look at a price on the shelf and in the cart."""
    page = shop.visitor().page(shop.id["shelf"])
    shop.check("a catalog rule shows on the product's page", passed="40.00" in page and "30.00" in page)
    who = shop.visitor()
    who.add(shop.id["shelf"])
    who.add(shop.id["pen"], 4)
    who.add(shop.id["mug"], 3)
    expected = [("Shelf", 1, 3000), ("Pen", 4, 4000), ("Mug", 3, 4000)]
    shop.check("and in the cart, with one mug of three free", passed=who.lines() == expected, found=who.lines())
    who.change(1, 5)
    shop.check("five pens are cheaper", passed=who.lines()[1] == ("Pen", 5, 4500), found=who.lines())
    who.change(1, 10)
    shop.check("ten cheaper still", passed=who.lines()[1] == ("Pen", 10, 8000), found=who.lines())


def lamp(shop: Shop) -> Visitor:
    """Put a lamp in a new visitor's cart."""
    who = shop.visitor()
    who.add(shop.id["lamp"])
    return who


def limited(shop: Shop) -> None:
    """Use a rule that works twice."""
    people = [lamp(shop) for _ in range(4)]
    late = lamp(shop)
    shop.check("a fifth visitor sees it too", passed=late.lines() == [("Lamp", 1, 5000)], found=late.lines())
    prices = [who.lines() for who in people]
    shop.check("everybody sees the discount", passed=prices == [[("Lamp", 1, 5000)]] * 4, found=prices)
    answers = together([who.pay for who in people])
    paid = [at(answer, "order_id") for status, answer in answers if status == 200]
    told = [answer for status, answer in answers if status != 200 and "First two lamps" in str(answer)]
    good = len(paid) == uses(shop, "few") == 2 and len(told) == 2
    said = [(status, at(answer, "order_id") or at(answer, "message") or answer) for status, answer in answers]
    shop.check("only two of four orders at once get it", passed=good, found=(uses(shop, "few"), said))
    status, answer = late.pay()
    passed = status == 409 and "First two lamps" in str(answer)
    shop.check("who saw it and comes too late is told before paying more", passed=passed, found=(status, answer))
    shop.check("and sees the new price", passed=late.lines() == [("Lamp", 1, 10000)], found=late.lines())
    shop.check("at which they can order", passed=late.pay()[0] == 200)
    status, _ = next(who.pay() for who, (code, _) in zip(people, answers, strict=True) if code != 200)
    shop.check("who was refused can order at the full price", passed=status == 200, found=status)
    shop.check("and a new visitor sees that price", passed=lamp(shop).lines() == [("Lamp", 1, 10000)])
    shop.php(f"wc_get_order({paid[0]})->update_status('cancelled');")
    shop.check("a cancelled order gives its use back", passed=uses(shop, "few") == 1, found=uses(shop, "few"))
    shop.php(f"wc_get_order({paid[0]})->update_status('failed');")
    shop.check("only once", passed=uses(shop, "few") == 1, found=uses(shop, "few"))


def declined(shop: Shop) -> None:
    """Have the payment fail, then pay after all."""
    shop.php(DECLINE)
    who = lamp(shop)
    status, answer = who.pay()
    shop.php("unlink(WP_CONTENT_DIR . '/mu-plugins/decline.php');")
    shop.check("a declined payment is no order", passed=status >= 400, found=answer)
    shop.check("its buyer still has the last use", passed=who.lines() == [("Lamp", 1, 5000)], found=who.lines())
    status, answer = who.pay()
    good = status == 200 and uses(shop, "few") == 2
    shop.check("and it counts once when they pay", passed=good, found=(answer, uses(shop, "few")))


def once(shop: Shop) -> None:
    """Use a rule twice with the same email address."""
    who = shop.visitor()
    who.add(shop.id["rug"])
    status, answer = who.pay()
    shop.check("a rule for once each works once", passed=status == 200, found=answer)
    who = shop.visitor()
    who.add(shop.id["rug"])
    shop.check("a guest is a stranger until the checkout", passed=who.lines() == [("Rug", 1, 2500)], found=who.lines())
    status, answer = who.pay()
    told = status == 409 and "Once each" in str(answer)
    shop.check("which knows them by their address and tells them", passed=told, found=(status, answer))
    shop.check("they see the full price", passed=who.lines() == [("Rug", 1, 5000)], found=who.lines())
    status, answer = who.pay()
    number = at(answer, "order_id") or 0
    total = shop.php(f"echo (float) wc_get_order({number})->get_total();") if number else ""
    good = status == 200 and total == "50" and uses(shop, "once") == 1
    shop.check("and pay that", passed=good, found=(status, total))


def main() -> int:
    """Run every check; 1 when one failed."""
    shop = Shop(sys.argv[1], SETUP)
    priced(shop)
    limited(shop)
    declined(shop)
    once(shop)
    return shop.finish("WooDiscountRules", "wp-woo-discount-rules")


if __name__ == "__main__":
    sys.exit(main())
