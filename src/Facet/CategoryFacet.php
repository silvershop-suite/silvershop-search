<?php

declare(strict_types=1);

namespace SilverShop\Search\Facet;

use SilverShop\Page\Product;
use SilverShop\Page\ProductCategory;
use SilverShop\Search\Query\ListQuery;
use SilverShop\Search\Query\SearchQuery;
use SilverStripe\ORM\DataList;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\Versioned\Versioned;

/**
 * Intrinsic category facet. Works on SilverShop core alone — matching products in a category and its descendants via
 * core's `AllChildCategoryIDs()` + the `ParentID`-OR-`ProductCategories` filter — and transparently uses
 * silvershop-suite/category-index's flat `EffectiveCategories` index (one JOIN) when that module is installed, which is
 * faster. Either way the counts take a fixed number of queries per sidebar, not one per category. Facet values are
 * category URL segments.
 *
 * Ships in the search core (not in category-index) so category faceting is available to every shop; category-index
 * is a drop-in performance upgrade, not a prerequisite.
 */
class CategoryFacet implements SearchFacet
{
    public function getName(): string
    {
        return 'category';
    }

    public function getTitle(): string
    {
        return _t(self::class . '.TITLE', 'Category');
    }

    public function isAvailable(): bool
    {
        return true;
    }

    public function apply(DataList $products, array $selected): DataList
    {
        if (!$selected) {
            return $products;
        }

        $categories = ProductCategory::get()->filter('URLSegment', $selected)->toArray();
        if (!$categories) {
            // A selected segment that matches no category should yield no products, not be ignored.
            return $products->filter('ID', [-1]);
        }

        return $this->applyCategories($products, $categories);
    }

    public function getOptions(DataList $context, SearchQuery $query): array
    {
        $selected = array_map('strval', $query->selected($this->getName()));

        // The categories in the stage the products are read from, so an unpublished category isn't offered.
        $categories = ProductCategory::get();
        $stage = ListQuery::stage($context);
        if ($stage !== null) {
            $categories = Versioned::updateListToAlsoIncludeStage($categories, $stage);
        }
        /** @var array<int, ProductCategory> $categories */
        $categories = $categories->toArray();

        // Every category counted in a fixed number of grouped queries, however many categories and products there
        // are: one GROUP BY over the flat EffectiveCategories index when silvershop-suite/category-index is installed,
        // else the context's memberships (primary + additional categories) tallied up the category tree in PHP.
        $counts = $this->hasIndex()
            ? $this->countFromIndex($context)
            : $this->countFromTree($context, $categories);

        $options = [];
        foreach ($categories as $category) {
            $value = (string) $category->URLSegment;
            if ($value === '') {
                continue;
            }
            $count = (int) ($counts[(int) $category->ID] ?? 0);
            $active = in_array($value, $selected, true);
            if ($count === 0 && !$active) {
                continue;
            }
            $options[] = [
                'value' => $value,
                'label' => $category->Title,
                'count' => $count,
                'active' => $active,
            ];
        }

        return $options;
    }

    /**
     * Distinct context-product count per category from the flat EffectiveCategories index (each product is in it once
     * per category it belongs to, ancestors included): one grouped query, no products loaded.
     *
     * @return array<int, int> categoryID => distinct product count
     */
    private function countFromIndex(DataList $context): array
    {
        $relation = DataObject::getSchema()->manyManyComponent(Product::class, 'EffectiveCategories');
        [$ids, $parameters] = ListQuery::ids($context);
        $sql = sprintf(
            'SELECT "m"."%2$s" AS "CategoryID", COUNT(DISTINCT "m"."%1$s") AS "Total" FROM "%3$s" AS "m"'
            . ' WHERE "m"."%1$s" IN (%4$s) GROUP BY "m"."%2$s"',
            $relation['parentField'],
            $relation['childField'],
            $relation['join'],
            $ids
        );

        $counts = [];
        foreach (DB::prepared_query($sql, $parameters) as $row) {
            $counts[(int) $row['CategoryID']] = (int) $row['Total'];
        }

        return $counts;
    }

    /**
     * Distinct context-product count per category without the index, matching {@see applyCategories()}: a product
     * counts for its primary category (ParentID), its additional categories (ProductCategories) and every category
     * above those. Two queries (the context's ParentIDs, its additional memberships), then a walk up the category
     * tree in PHP; no products loaded and no query per category.
     *
     * @param array<int, ProductCategory> $categories
     * @return array<int, int> categoryID => distinct product count
     */
    private function countFromTree(DataList $context, array $categories): array
    {
        $parentOf = [];
        foreach ($categories as $category) {
            $parentOf[(int) $category->ID] = (int) $category->ParentID;
        }
        if (!$parentOf) {
            return [];
        }

        // Each context product's direct categories: its parent page, then its additional categories.
        $direct = [];
        foreach (ListQuery::rows($context, [
            'ID' => ListQuery::column($context, 'ID'),
            'ParentID' => ListQuery::column($context, 'ParentID'),
        ]) as $row) {
            $direct[(int) $row['ID']][(int) $row['ParentID']] = true;
        }
        if (!$direct) {
            return [];
        }

        $relation = DataObject::getSchema()->manyManyComponent(Product::class, 'ProductCategories');
        [$ids, $parameters] = ListQuery::ids($context);
        $sql = sprintf(
            'SELECT "m"."%1$s" AS "ProductID", "m"."%2$s" AS "CategoryID" FROM "%3$s" AS "m" WHERE "m"."%1$s" IN (%4$s)',
            $relation['parentField'],
            $relation['childField'],
            $relation['join'],
            $ids
        );
        foreach (DB::prepared_query($sql, $parameters) as $row) {
            $direct[(int) $row['ProductID']][(int) $row['CategoryID']] = true;
        }

        // A product counts once for each category it is in, directly or below it.
        $lineage = [];
        $counts = [];
        foreach ($direct as $categoryIds) {
            $in = [];
            foreach (array_keys($categoryIds) as $categoryId) {
                $lineage[$categoryId] ??= $this->lineage($categoryId, $parentOf);
                foreach ($lineage[$categoryId] as $id) {
                    $in[$id] = true;
                }
            }
            foreach (array_keys($in) as $id) {
                $counts[$id] = ($counts[$id] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /**
     * A category and the categories above it, up to the first parent that isn't a category ({@see
     * ProductCategory::AllChildCategoryIDs()} walks the same chain down). Empty when $id isn't a category.
     *
     * @param array<int, int> $parentOf categoryID => parent page ID
     * @return array<int, int>
     */
    private function lineage(int $id, array $parentOf): array
    {
        $lineage = [];
        while (array_key_exists($id, $parentOf) && !in_array($id, $lineage, true)) {
            $lineage[] = $id;
            $id = $parentOf[$id];
        }

        return $lineage;
    }

    /**
     * Narrow $products to those in any of $categories (descendants included).
     *
     * @param array<int, ProductCategory> $categories
     */
    private function applyCategories(DataList $products, array $categories): DataList
    {
        if ($this->hasIndex()) {
            // EffectiveCategories already carries every ancestor, so a direct match covers descendants.
            // Resolve the matching product IDs in a STANDALONE query, then narrow $products by primary key.
            // Filtering EffectiveCategories.ID directly on $products would collide with any EffectiveCategories
            // JOIN the base list already carries — a category page's own listing adds one — because Silverstripe
            // reuses the single join and ANDs both category conditions onto one row, matching nothing.
            $ids = array_map(static fn (ProductCategory $c): int => (int) $c->ID, $categories);
            $matchIds = Product::get()->filter('EffectiveCategories.ID', $ids)->columnUnique('ID');

            return $products->filter('ID', $matchIds ?: [-1]);
        }

        // Core-native: expand each category to itself + descendants, then match primary or secondary membership.
        $ids = [];
        foreach ($categories as $category) {
            $ids[] = (int) $category->ID;
            foreach ($category->AllChildCategoryIDs() as $childID) {
                $ids[] = (int) $childID;
            }
        }
        $ids = array_values(array_unique($ids));

        return $products->filterAny([
            'ParentID' => $ids,
            'ProductCategories.ID' => $ids,
        ]);
    }

    /**
     * Whether silvershop-suite/category-index's flat EffectiveCategories relation is present on Product.
     */
    private function hasIndex(): bool
    {
        return array_key_exists('EffectiveCategories', (array) Product::config()->get('many_many'));
    }
}
