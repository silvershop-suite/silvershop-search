<?php

declare(strict_types=1);

namespace SilverShop\Search\Facet;

use SilverShop\Search\Query\ListQuery;
use SilverShop\Search\Query\ProductPrice;
use SilverShop\Search\Query\SearchQuery;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\ORM\DataList;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\FieldType\DBField;

/**
 * Intrinsic price-range facet over the price a customer pays ({@see ProductPrice}: the lowest variation price for a
 * product with priced variations, as core's price range shows it, else the product's BasePrice), filtered and counted
 * in the database. Buckets are configurable; values are encoded "min-max" ("100-" for an open top bucket). Multiple
 * selected buckets are OR'd. Ships in the search core because price is core catalog data with no owning optional
 * module. Not applied: currency conversion and selling-price modifiers such as discounts (see {@see ProductPrice}).
 */
class PriceFacet implements SearchFacet
{
    use Configurable;

    /**
     * Price buckets as [min, max] (max null/omitted = open-ended top bucket).
     *
     * @var array<int, array<int, int|float|null>>
     */
    private static array $buckets = [
        [0, 25],
        [25, 50],
        [50, 100],
        [100, null],
    ];

    public function getName(): string
    {
        return 'price';
    }

    public function getTitle(): string
    {
        return _t(self::class . '.TITLE', 'Price');
    }

    public function isAvailable(): bool
    {
        return true;
    }

    public function apply(DataList $products, array $selected): DataList
    {
        $price = ProductPrice::expression($products);
        $clauses = [];
        $params = [];
        foreach ($selected as $value) {
            [$min, $max] = $this->decode((string) $value);
            if ($min === null) {
                continue;
            }
            if ($max === null) {
                $clauses[] = $price . ' >= ?';
                $params[] = $min;
            } else {
                $clauses[] = '(' . $price . ' >= ? AND ' . $price . ' < ?)';
                $params[] = $min;
                $params[] = $max;
            }
        }

        if (!$clauses) {
            return $products;
        }

        return $products->where(['(' . implode(' OR ', $clauses) . ')' => $params]);
    }

    public function getOptions(DataList $context, SearchQuery $query): array
    {
        $selected = array_map('strval', $query->selected($this->getName()));

        $buckets = [];
        foreach ((array) self::config()->get('buckets') as $bucket) {
            $min = (float) ($bucket[0] ?? 0);
            $max = array_key_exists(1, $bucket) && $bucket[1] !== null ? (float) $bucket[1] : null;
            $buckets[] = [$min, $max];
        }
        $counts = $this->countBuckets($context, $buckets);

        $options = [];
        foreach ($buckets as $i => [$min, $max]) {
            $value = $this->encode($min, $max);
            $count = $counts[$i] ?? 0;
            $active = in_array($value, $selected, true);

            if ($count === 0 && !$active) {
                continue;
            }

            $options[] = [
                'value' => $value,
                'label' => $this->label($min, $max),
                'count' => $count,
                'active' => $active,
            ];
        }

        return $options;
    }

    /**
     * Distinct products per bucket, all buckets in one query: each product's price is worked out once (in a
     * DISTINCT subquery over the context), then tallied per bucket.
     *
     * @param array<int, array{0: float, 1: ?float}> $buckets
     * @return array<int, int> bucket index => product count
     */
    private function countBuckets(DataList $context, array $buckets): array
    {
        if (!$buckets) {
            return [];
        }

        $sums = [];
        $params = [];
        foreach ($buckets as $i => [$min, $max]) {
            if ($max === null) {
                $sums[] = 'SUM(CASE WHEN "p"."Price" >= ? THEN 1 ELSE 0 END) AS "b' . $i . '"';
                $params[] = $min;
            } else {
                $sums[] = 'SUM(CASE WHEN "p"."Price" >= ? AND "p"."Price" < ? THEN 1 ELSE 0 END) AS "b' . $i . '"';
                $params[] = $min;
                $params[] = $max;
            }
        }
        [$inner, $innerParams] = ListQuery::sql($context, [
            'ID' => ListQuery::column($context, 'ID'),
            'Price' => ProductPrice::expression($context),
        ], true);

        $row = DB::prepared_query(
            'SELECT ' . implode(', ', $sums) . ' FROM (' . $inner . ') AS "p"',
            array_merge($params, $innerParams)
        )->record();

        $counts = [];
        foreach (array_keys($buckets) as $i) {
            $counts[$i] = (int) ($row['b' . $i] ?? 0);
        }

        return $counts;
    }

    private function encode(float $min, ?float $max): string
    {
        return $max === null ? $this->num($min) . '-' : $this->num($min) . '-' . $this->num($max);
    }

    /**
     * @return array{0: ?float, 1: ?float} [min, max] (max null = open); [null, null] when unparseable
     */
    private function decode(string $value): array
    {
        if (!str_contains($value, '-')) {
            return [null, null];
        }
        [$min, $max] = explode('-', $value, 2);
        if (!is_numeric($min)) {
            return [null, null];
        }

        return [(float) $min, is_numeric($max) ? (float) $max : null];
    }

    private function label(float $min, ?float $max): string
    {
        if ($min <= 0 && $max !== null) {
            return _t(self::class . '.UNDER', 'Under {max}', ['max' => $this->formatAmount($max)]);
        }
        if ($max === null) {
            return _t(self::class . '.PLUS', '{min} and up', ['min' => $this->formatAmount($min)]);
        }

        return _t(self::class . '.RANGE', '{min} – {max}', [
            'min' => $this->formatAmount($min),
            'max' => $this->formatAmount($max),
        ]);
    }

    private function formatAmount(float $amount): string
    {
        // Format through the shop's own `Currency` DBField cast — the same one Product.BasePrice uses for the card
        // prices — so the buckets match (symbol, placement, grouping/decimals in the shop locale). When
        // silvershop-suite/currency-format is installed it maps `Currency` to LocaleCurrency (e.g. "€ 25,00");
        // otherwise it is silvershop's ShopCurrency. Either way the sidebar matches the grid, instead of core
        // DBCurrency's "$". 'Currency' resolves (via Injector) to DBCurrency or a shop subclass, all of which expose
        // Nice().
        /** @var \SilverStripe\ORM\FieldType\DBCurrency $field */
        $field = DBField::create_field('Currency', $amount);

        return $field->Nice();
    }

    /**
     * Compact numeric string (no trailing .0) for URL values.
     */
    private function num(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
}
