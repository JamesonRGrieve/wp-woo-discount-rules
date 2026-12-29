<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooDiscountRules;

use DateTimeImmutable;
use DateTimeZone;
use Exception;
use InvalidArgumentException;
use JsonException;

/**
 * One discount rule: what it discounts and by how much, which items it targets, who may have it, when, and how
 * often. Lists left empty mean "any": no products and no categories target every item; no roles, customers and
 * segments let every customer have it.
 */
final readonly class Rule
{
    private const DATE = 'Y-m-d\TH:i:s\Z';

    /** @var list<Tier> */
    public array $tiers;

    /**
     * @param list<int> $products targeted products or variations (a product also targets its variations)
     * @param list<int> $categories targeted product categories
     * @param list<int> $excludeProducts never targeted
     * @param list<int> $getProducts BuyXGetY: the items got (empty: the targeted items)
     * @param list<int> $getCategories BuyXGetY: the categories got
     * @param list<Tier> $tiers Bulk and Tiered: ascending, from distinct minimums
     * @param list<string> $roles any of these user roles
     * @param list<int> $customers any of these customers
     * @param list<string> $segments any of these customer segments (see Wp\Rules::setSegments)
     * @param list<string> $methods Shipping: method IDs (`flat_rate`) or rate IDs (`flat_rate:3`); empty for all
     * @param list<int> $zones Shipping: zone IDs (0 is "Locations not covered"); empty for all
     * @param float $minSubtotal what the targeted items come to at least, at the prices earlier rules left
     * @param float $minOrder what the whole cart comes to at least, before cart rules and coupons
     * @param list<WeekTime> $times only in these times of the week, by the shop's clock; empty for always
     */
    public function __construct(
        public string $name,
        public Effect $effect,
        public Adjustment $adjustment = Adjustment::Percent,
        public float $value = 0.0,
        public bool $enabled = true,
        public int $priority = 10,
        public bool $exclusive = false,
        public CouponPolicy $coupons = CouponPolicy::Combine,
        public ?string $code = null,
        public ?DateTimeImmutable $from = null,
        public ?DateTimeImmutable $until = null,
        public array $products = [],
        public array $categories = [],
        public array $excludeProducts = [],
        public int $minQuantity = 0,
        public float $minSubtotal = 0.0,
        public int $buy = 0,
        public int $get = 0,
        public array $getProducts = [],
        public array $getCategories = [],
        public ?int $maxApplications = null,
        array $tiers = [],
        public array $roles = [],
        public array $customers = [],
        public array $segments = [],
        public array $methods = [],
        public array $zones = [],
        public ?float $cap = null,
        public ?int $usageLimit = null,
        public ?int $customerLimit = null,
        public ?string $externalId = null,
        public float $minOrder = 0.0,
        public array $times = [],
    ) {
        if (trim($name) === '') {
            throw new InvalidArgumentException('A rule needs a name.');
        }
        if ($value < 0 || ($adjustment === Adjustment::Percent && $value > 100)) {
            throw new InvalidArgumentException("A rule's value is 0 or more, and at most 100 for a percentage; got {$value}.");
        }
        if ($effect === Effect::Order && $adjustment === Adjustment::FixedPrice) {
            throw new InvalidArgumentException('An order discount is a percentage or an amount off, not a fixed price.');
        }
        if ($effect === Effect::BuyXGetY && ($buy < 1 || $get < 1)) {
            throw new InvalidArgumentException('Buy X get Y needs X and Y of at least 1.');
        }
        if (in_array($effect, [Effect::Bulk, Effect::Tiered], true)) {
            if ($tiers === []) {
                throw new InvalidArgumentException('Bulk and tiered pricing need tiers.');
            }
            usort($tiers, static fn(Tier $a, Tier $b): int => $a->min <=> $b->min);
            $mins = array_map(static fn(Tier $tier): int => $tier->min, $tiers);
            if (count(array_unique($mins)) !== count($mins)) {
                throw new InvalidArgumentException('Two tiers start at the same quantity.');
            }
            foreach ($tiers as $tier) {
                if ($adjustment === Adjustment::Percent && $tier->value > 100) {
                    throw new InvalidArgumentException('A tier percentage is at most 100.');
                }
            }
        }
        if ($effect === Effect::Catalog && $code !== null) {
            throw new InvalidArgumentException('A catalog price rule applies everywhere, so it has no code.');
        }
        if ($code !== null && trim($code) === '') {
            throw new InvalidArgumentException('A code is null or not empty.');
        }
        if ($from !== null && $until !== null && $from >= $until) {
            throw new InvalidArgumentException('A rule ends after it starts.');
        }
        foreach (['minQuantity' => $minQuantity, 'maxApplications' => $maxApplications ?? 1, 'usageLimit' => $usageLimit ?? 1, 'customerLimit' => $customerLimit ?? 1] as $field => $number) {
            if ($number < ($field === 'minQuantity' ? 0 : 1)) {
                throw new InvalidArgumentException("{$field} is out of range: {$number}.");
            }
        }
        if ($effect === Effect::Catalog && $minOrder > 0) {
            throw new InvalidArgumentException('A catalog price rule applies before there is an order, so it has no minimum for one.');
        }
        if ($minSubtotal < 0 || $minOrder < 0 || ($cap !== null && $cap <= 0)) {
            throw new InvalidArgumentException('A minimum subtotal or order is 0 or more, and a cap more than 0.');
        }
        if ($externalId === '') {
            throw new InvalidArgumentException('An external ID is null or not empty.');
        }
        $this->tiers = $tiers;
    }

    /** The adjustment value for this many units (Bulk, Tiered), or null when below the first tier. */
    public function tierValue(int $units): ?float
    {
        $value = null;
        foreach ($this->tiers as $tier) {
            if ($units >= $tier->min) {
                $value = $tier->value;
            }
        }

        return $value;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $ints = static fn(int ...$ids): array => array_values(array_unique($ids));
        $strings = static fn(string ...$values): array => array_values(array_unique($values));

        return [
            'name' => $this->name,
            'effect' => $this->effect->value,
            'adjustment' => $this->adjustment->value,
            'value' => $this->value,
            'enabled' => $this->enabled,
            'priority' => $this->priority,
            'exclusive' => $this->exclusive,
            'coupons' => $this->coupons->value,
            'code' => $this->code,
            'from' => $this->from?->setTimezone(new DateTimeZone('UTC'))->format(self::DATE),
            'until' => $this->until?->setTimezone(new DateTimeZone('UTC'))->format(self::DATE),
            'products' => $ints(...$this->products),
            'categories' => $ints(...$this->categories),
            'exclude_products' => $ints(...$this->excludeProducts),
            'min_quantity' => $this->minQuantity,
            'min_subtotal' => $this->minSubtotal,
            'buy' => $this->buy,
            'get' => $this->get,
            'get_products' => $ints(...$this->getProducts),
            'get_categories' => $ints(...$this->getCategories),
            'max_applications' => $this->maxApplications,
            'tiers' => array_map(static fn(Tier $tier): array => ['min' => $tier->min, 'value' => $tier->value], $this->tiers),
            'roles' => $strings(...$this->roles),
            'customers' => $ints(...$this->customers),
            'segments' => $strings(...$this->segments),
            'methods' => $strings(...$this->methods),
            'zones' => $ints(...$this->zones),
            'cap' => $this->cap,
            'usage_limit' => $this->usageLimit,
            'customer_limit' => $this->customerLimit,
            'external_id' => $this->externalId,
            'min_order' => $this->minOrder,
            'times' => $strings(...array_map(static fn(WeekTime $time): string => $time->format(), $this->times)),
        ];
    }

    public function toJson(): string
    {
        return json_encode($this->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    public function equals(self $other): bool
    {
        return $this->toJson() === $other->toJson();
    }

    /** The rule stored by toJson(), or null when the value isn't one. */
    public static function fromJson(mixed $json): ?self
    {
        try {
            $data = is_string($json) && $json !== '' ? json_decode($json, true, 8, JSON_THROW_ON_ERROR) : null;
        } catch (JsonException) {
            return null;
        }

        if (!is_array($data)) {
            return null;
        }

        return self::fromArray($data);
    }

    /** @param array<mixed> $data */
    public static function fromArray(array $data): ?self
    {
        $effect = Effect::tryFrom(self::string($data, 'effect') ?? '');
        $name = self::string($data, 'name');
        if ($effect === null || $name === null) {
            return null;
        }
        $tiers = [];
        foreach (array_map(self::tier(...), Read::array($data['tiers'] ?? null)) as [$min, $value]) {
            if ($min === null || $value === null) {
                return null;
            }
            $tiers[] = [$min, $value];
        }
        try {
            return new self(
                $name,
                $effect,
                Adjustment::tryFrom(self::string($data, 'adjustment') ?? '') ?? Adjustment::Percent,
                self::float($data, 'value') ?? 0.0,
                ($data['enabled'] ?? true) !== false,
                self::int($data, 'priority') ?? 10,
                ($data['exclusive'] ?? false) === true,
                CouponPolicy::tryFrom(self::string($data, 'coupons') ?? '') ?? CouponPolicy::Combine,
                self::string($data, 'code'),
                self::date($data, 'from'),
                self::date($data, 'until'),
                self::ints($data, 'products'),
                self::ints($data, 'categories'),
                self::ints($data, 'exclude_products'),
                self::int($data, 'min_quantity') ?? 0,
                self::float($data, 'min_subtotal') ?? 0.0,
                self::int($data, 'buy') ?? 0,
                self::int($data, 'get') ?? 0,
                self::ints($data, 'get_products'),
                self::ints($data, 'get_categories'),
                self::int($data, 'max_applications'),
                array_map(static fn(array $tier): Tier => new Tier($tier[0], $tier[1]), $tiers),
                self::strings($data, 'roles'),
                self::ints($data, 'customers'),
                self::strings($data, 'segments'),
                self::strings($data, 'methods'),
                self::ints($data, 'zones'),
                self::float($data, 'cap'),
                self::int($data, 'usage_limit'),
                self::int($data, 'customer_limit'),
                self::string($data, 'external_id'),
                self::float($data, 'min_order') ?? 0.0,
                array_map(WeekTime::parse(...), self::strings($data, 'times')),
            );
        } catch (Exception) {
            return null;
        }
    }

    /** @return array{int|null, float|null} a tier's quantity and value */
    private static function tier(mixed $tier): array
    {
        $data = Read::array($tier);

        return [Read::whole($data['min'] ?? null), Read::float($data['value'] ?? null)];
    }

    /** @param array<mixed> $data */
    private static function string(array $data, string $key): ?string
    {
        $value = Read::string($data[$key] ?? null);

        return $value === '' ? null : $value;
    }

    /** @param array<mixed> $data */
    private static function int(array $data, string $key): ?int
    {
        return Read::whole($data[$key] ?? null);
    }

    /** @param array<mixed> $data */
    private static function float(array $data, string $key): ?float
    {
        return Read::float($data[$key] ?? null);
    }

    /** @param array<mixed> $data */
    private static function date(array $data, string $key): ?DateTimeImmutable
    {
        $value = self::string($data, $key);

        return $value === null ? null : new DateTimeImmutable($value);
    }

    /**
     * @param array<mixed> $data
     * @return list<int>
     */
    private static function ints(array $data, string $key): array
    {
        return array_values(Read::ints($data[$key] ?? null));
    }

    /**
     * @param array<mixed> $data
     * @return list<string>
     */
    private static function strings(array $data, string $key): array
    {
        return array_values(Read::strings($data[$key] ?? null));
    }
}
