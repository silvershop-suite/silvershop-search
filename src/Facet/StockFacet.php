<?php

declare(strict_types=1);

namespace SilverShop\Search\Facet;

use SilverShop\Cart\ShoppingCart;
use SilverShop\Model\Order;
use SilverShop\Model\OrderAttribute;
use SilverShop\Model\OrderItem;
use SilverShop\Model\Product\OrderItem as ProductOrderItem;
use SilverShop\Model\Variation\OrderItem as VariationOrderItem;
use SilverShop\Model\Variation\Variation;
use SilverShop\Page\Product;
use SilverShop\Search\Query\ListQuery;
use SilverShop\Search\Query\SearchQuery;
use SilverStripe\Core\ClassInfo;
use SilverStripe\Core\Config\Config;
use SilverStripe\ORM\DataList;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\Versioned\Versioned;

/**
 * An "In stock" availability toggle, active only when silvershop/stock is installed (detected by the
 * `hasAvailableStock()` method that module adds to the buyable).
 *
 * For a product list it counts in a fixed number of grouped queries, however many products there are: the products
 * and their variations (IDs only), their warehouse stock (one GROUP BY), and what other shoppers' carts hold (one GROUP
 * BY for products, one for variations). The rule mirrors silvershop/stock's `hasAvailableStock()`: a product is in
 * stock when one of its variations is, or when a warehouse holds it without limit, or when the quantity held minus
 * what other carts reserve is at least one. A module that answers stock's `updateHasAvailableStock` hook (e.g. a
 * digital product that is always available) is asked too: then the products (and variations) are loaded once, in one
 * query each, to ask it. Any other buyable list falls back to asking each record's own `hasAvailableStock()`.
 *
 * No hard dependency on silvershop/stock: the facet reports itself unavailable (and is skipped) when it is absent.
 */
class StockFacet implements SearchFacet
{
    private const IN_STOCK = 'in';

    private const STOCK_EXTENSION = 'SilverShop\\Stock\\Extensions\\ProductStockExtension';

    private const STOCK_RECORD = 'SilverShop\\Stock\\Model\\ProductWarehouseStock';

    private const HOOK = 'updateHasAvailableStock';

    public function getName(): string
    {
        return 'stock';
    }

    public function getTitle(): string
    {
        return _t(self::class . '.TITLE', 'Availability');
    }

    public function isAvailable(): bool
    {
        return Product::singleton()->hasMethod('hasAvailableStock');
    }

    public function apply(DataList $products, array $selected): DataList
    {
        if (!in_array(self::IN_STOCK, array_map('strval', $selected), true)) {
            return $products;
        }

        return $products->filter('ID', $this->inStockIds($products) ?: [-1]);
    }

    public function getOptions(DataList $context, SearchQuery $query): array
    {
        $active = in_array(self::IN_STOCK, array_map('strval', $query->selected($this->getName())), true);
        $count = count($this->inStockIds($context));

        if ($count === 0 && !$active) {
            return [];
        }

        return [[
            'value' => self::IN_STOCK,
            'label' => _t(self::class . '.IN_STOCK', 'In stock'),
            'count' => $count,
            'active' => $active,
        ]];
    }

    /**
     * IDs of the products in $list that are in stock.
     *
     * @return array<int, int>
     */
    private function inStockIds(DataList $list): array
    {
        if ($this->countsInSql($list)) {
            return $this->groupedInStockIds($list);
        }

        $ids = [];
        foreach ($list as $buyable) {
            if ($buyable->hasMethod('hasAvailableStock') && $buyable->hasAvailableStock()) {
                $ids[] = (int) $buyable->ID;
            }
        }

        return $ids;
    }

    /**
     * Whether $list holds products that silvershop/stock tracks (so its tables can be counted directly).
     */
    private function countsInSql(DataList $list): bool
    {
        return class_exists(self::STOCK_RECORD)
            && is_a($list->dataClass(), Product::class, true)
            && DataObject::singleton($list->dataClass())->hasExtension(self::STOCK_EXTENSION);
    }

    /**
     * The in-stock products of $products in grouped queries (see the class description).
     *
     * @return array<int, int>
     */
    private function groupedInStockIds(DataList $products): array
    {
        $productClass = [];
        foreach (ListQuery::rows($products, [
            'ID' => ListQuery::column($products, 'ID'),
            'ClassName' => ListQuery::column($products, 'ClassName'),
        ]) as $row) {
            $productClass[(int) $row['ID']] = (string) $row['ClassName'];
        }
        if (!$productClass) {
            return [];
        }
        $productIds = ListQuery::ids($products);

        // Their variations, in the stage the products are read from.
        $variations = Variation::get();
        $stage = ListQuery::stage($products);
        if ($stage !== null && ListQuery::isStaged(Variation::class)) {
            $variations = Versioned::updateListToAlsoIncludeStage($variations, $stage);
        }
        $variations = $variations->where([
            ListQuery::column($variations, 'ProductID') . ' IN (' . $productIds[0] . ')' => $productIds[1],
        ]);
        $variationsOf = [];
        $variationClass = [];
        foreach (ListQuery::rows($variations, [
            'ID' => ListQuery::column($variations, 'ID'),
            'ProductID' => ListQuery::column($variations, 'ProductID'),
            'ClassName' => ListQuery::column($variations, 'ClassName'),
        ]) as $row) {
            $variationsOf[(int) $row['ProductID']][] = (int) $row['ID'];
            $variationClass[(int) $row['ID']] = (string) $row['ClassName'];
        }
        $variationIds = $variationClass ? ListQuery::ids($variations) : null;

        $stock = $this->stockLevels($productIds, $variationIds);
        $reservedProducts = $this->reserved(false, $productIds);
        $reservedVariations = $variationIds ? $this->reserved(true, $variationIds) : [];
        $productAnswers = $this->hookAnswers($products);
        $variationAnswers = $variationIds ? $this->hookAnswers($variations) : [];

        $held = static function (string $class, int $id, int $reserved) use ($stock): bool {
            $level = $stock[$class . ':' . $id] ?? null;

            return $level !== null && ($level['unlimited'] || $level['quantity'] - $reserved >= 1);
        };

        $ids = [];
        foreach ($productClass as $id => $class) {
            $available = $productAnswers[$id] ?? null;
            if ($available === null) {
                $available = false;
                foreach ($variationsOf[$id] ?? [] as $variationId) {
                    $variationAvailable = $variationAnswers[$variationId]
                        ?? $held($variationClass[$variationId], $variationId, $reservedVariations[$variationId] ?? 0);
                    if ($variationAvailable) {
                        $available = true;
                        break;
                    }
                }
                $available = $available || $held($class, $id, $reservedProducts[$id] ?? 0);
            }
            if ($available) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * Warehouse stock per buyable, summed over the warehouses: "Class:ID" => quantity and whether one holds it without
     * limit (the Unlimited box, or the -1 quantity when the shop doesn't use that box). One grouped query.
     *
     * @param array{0: string, 1: array<int, mixed>} $productIds
     * @param array{0: string, 1: array<int, mixed>}|null $variationIds
     * @return array<string, array{quantity: int, unlimited: bool}>
     */
    private function stockLevels(array $productIds, ?array $variationIds): array
    {
        $record = self::STOCK_RECORD;
        $unlimited = $record::config()->get('use_unlimited_checkbox')
            ? '"s"."Unlimited" = 1'
            : '"s"."Quantity" = \'-1\'';
        $where = '"s"."ProductID" IN (' . $productIds[0] . ')';
        $parameters = $productIds[1];
        if ($variationIds) {
            $where .= ' OR "s"."ProductID" IN (' . $variationIds[0] . ')';
            $parameters = array_merge($parameters, $variationIds[1]);
        }
        $sql = sprintf(
            'SELECT "s"."ProductClass" AS "Class", "s"."ProductID" AS "ID", SUM("s"."Quantity") AS "Quantity",'
            . ' MAX(CASE WHEN %s THEN 1 ELSE 0 END) AS "Unlimited"'
            . ' FROM "%s" AS "s" WHERE %s GROUP BY "s"."ProductClass", "s"."ProductID"',
            $unlimited,
            DataObject::getSchema()->tableName($record),
            $where
        );

        $levels = [];
        foreach (DB::prepared_query($sql, $parameters) as $row) {
            $levels[$row['Class'] . ':' . (int) $row['ID']] = [
                'quantity' => (int) $row['Quantity'],
                'unlimited' => (bool) $row['Unlimited'],
            ];
        }

        return $levels;
    }

    /**
     * Quantity per buyable held in other shoppers' carts (silvershop/stock's `getTotalStockInCarts()`, for all of them
     * in one grouped query): products by the product order items' ProductID, variations by ProductVariationID.
     *
     * @param array{0: string, 1: array<int, mixed>} $ids
     * @return array<int, int> buyable ID => quantity reserved
     */
    private function reserved(bool $variations, array $ids): array
    {
        $schema = DataObject::getSchema();
        $joinTable = $schema->tableName($variations ? VariationOrderItem::class : ProductOrderItem::class);
        $idColumn = $variations ? 'ProductVariationID' : 'ProductID';

        $where = '"o"."Status" = ? AND "o"."ID" != ?';
        $parameters = ['Cart', $this->currentCartId()];
        $maxAge = (int) Config::inst()->get(self::STOCK_EXTENSION, 'pending_cart_max_age_mins');
        if ($maxAge > 0) {
            $where .= ' AND "o"."LastEdited" >= ?';
            $parameters[] = date('Y-m-d H:i:s', (int) strtotime('-' . $maxAge . ' minutes'));
        }
        $parameters = array_merge($parameters, $ids[1]);

        $sql = sprintf(
            'SELECT "j"."%2$s" AS "BuyableID", SUM("i"."Quantity") AS "Reserved" FROM "%3$s" AS "i"'
            . ' INNER JOIN "%1$s" AS "j" ON "j"."ID" = "i"."ID"'
            . ' INNER JOIN "%4$s" AS "a" ON "a"."ID" = "i"."ID"'
            . ' INNER JOIN "%5$s" AS "o" ON "o"."ID" = "a"."OrderID"'
            . ' WHERE %6$s AND "j"."%2$s" IN (%7$s) GROUP BY "j"."%2$s"',
            $joinTable,
            $idColumn,
            $schema->tableName(OrderItem::class),
            $schema->tableName(OrderAttribute::class),
            $schema->tableName(Order::class),
            $where,
            $ids[0]
        );

        $reserved = [];
        foreach (DB::prepared_query($sql, $parameters) as $row) {
            $reserved[(int) $row['BuyableID']] = (int) $row['Reserved'];
        }

        return $reserved;
    }

    private function currentCartId(): int
    {
        try {
            return (int) ShoppingCart::curr()?->ID;
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * What extensions answer to stock's `updateHasAvailableStock` hook, per record ID (only the records they answer
     * for). Empty without such an extension; with one, the records are loaded in one query to ask it.
     *
     * @return array<int, bool>
     */
    private function hookAnswers(DataList $buyables): array
    {
        if (!$this->hasHook($buyables->dataClass())) {
            return [];
        }

        $answers = [];
        foreach ($buyables as $buyable) {
            $available = null;
            $require = 1;
            $buyable->extend(self::HOOK, $available, $require);
            if ($available !== null) {
                $answers[(int) $buyable->ID] = (bool) $available;
            }
        }

        return $answers;
    }

    private function hasHook(string $baseClass): bool
    {
        foreach (ClassInfo::subclassesFor($baseClass) as $class) {
            foreach (DataObject::singleton($class)->getExtensionInstances() as $extension) {
                if (method_exists($extension, self::HOOK)) {
                    return true;
                }
            }
        }

        return false;
    }
}
