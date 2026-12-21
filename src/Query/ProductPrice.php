<?php

declare(strict_types=1);

namespace SilverShop\Search\Query;

use SilverShop\Model\Variation\Variation;
use SilverShop\Page\Product;
use SilverStripe\ORM\DataList;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DataQuery;
use SilverStripe\Versioned\Versioned;

/**
 * The price a customer pays for a product, as an SQL expression over a product list, so the price facet and the price
 * sort work on it in the database (no product loaded):
 *
 *  - a product with priced variations: its lowest variation price, as core's `PriceRange()` shows it ("from €8"):
 *    variations with a price above zero (any price when `Product.allow_zero_price` is on);
 *  - a product whose variations all take the product's price (core's "Price variations from base", when the shop's
 *    core has it), or that has no priced variation: its own `BasePrice`.
 *
 * Limits (what only PHP knows): prices are in the shop's base currency (no currency conversion or per-currency
 * price), and `updateSellingPrice` modifiers such as discounts or sale prices are not applied.
 */
final class ProductPrice
{
    /**
     * Alias of the selected price when a list is sorted by it ({@see self::sort()}).
     */
    public const SORT_ALIAS = 'SearchProductPrice';

    /**
     * The SQL expression of the price per product row of $products. Its tables follow the list's stage (draft or
     * published).
     */
    public static function expression(DataList $products): string
    {
        $schema = DataObject::getSchema();
        $basePrice = ListQuery::column($products, 'BasePrice');
        if (!$schema->hasManyComponent(Product::class, 'Variations')) {
            return $basePrice;
        }

        // Core keeps variations versioned without stages (one table); a staged setup reads the products' stage.
        $variationTable = (string) $schema->tableForField(Variation::class, 'Price');
        if (ListQuery::stage($products) === Versioned::LIVE && ListQuery::isStaged(Variation::class)) {
            $variationTable .= '_' . Versioned::LIVE;
        }
        $priced = Product::config()->get('allow_zero_price') ? '' : ' AND "ssv"."Price" > 0';
        $lowest = sprintf(
            '(SELECT MIN("ssv"."Price") FROM "%s" AS "ssv" WHERE "ssv"."ProductID" = %s%s)',
            $variationTable,
            ListQuery::column($products, 'ID'),
            $priced
        );
        $price = 'COALESCE(' . $lowest . ', ' . $basePrice . ')';

        if ($schema->fieldSpec(Product::class, 'PriceVariationsFromBase')) {
            $flat = ListQuery::column($products, 'PriceVariationsFromBase');
            $price = 'CASE WHEN ' . $flat . ' = 1 THEN ' . $basePrice . ' ELSE ' . $price . ' END';
        }

        return $price;
    }

    /**
     * $products sorted by the price the customer pays, cheapest first ('ASC') or dearest first ('DESC').
     *
     * @template T of DataObject
     * @param DataList<T> $products
     * @return DataList<T>
     */
    public static function sort(DataList $products, string $direction = 'ASC'): DataList
    {
        $direction = strtoupper($direction) === 'DESC' ? 'DESC' : 'ASC';
        $expression = self::expression($products);

        return $products
            ->alterDataQuery(static function (DataQuery $query) use ($expression): void {
                $query->selectField($expression, self::SORT_ALIAS);
            })
            ->orderBy('"' . self::SORT_ALIAS . '" ' . $direction);
    }
}
