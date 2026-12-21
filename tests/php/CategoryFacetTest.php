<?php

namespace SilverShop\Search\Tests;

use SilverShop\Page\Product;
use SilverShop\Page\ProductCategory;
use SilverShop\Search\Facet\CategoryFacet;
use SilverShop\Search\Query\SearchQuery;
use SilverStripe\Dev\SapphireTest;

/**
 * Exercises the core-native path (silvershop-suite/category-index is not installed in this module's tests, so the facet
 * walks ParentID/descendants via core). The faster index path is covered by live verification on an installed site.
 */
class CategoryFacetTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected static bool $use_draft_site = true;

    private function seed(): void
    {
        $mens = ProductCategory::create(['Title' => 'Mens', 'URLSegment' => 'mens']);
        $mens->write();
        $jackets = ProductCategory::create(['Title' => 'Jackets', 'URLSegment' => 'jackets', 'ParentID' => $mens->ID]);
        $jackets->write();
        $hats = ProductCategory::create(['Title' => 'Hats', 'URLSegment' => 'hats', 'ParentID' => $mens->ID]);
        $hats->write();

        Product::create(['Title' => 'Rain Jacket', 'BasePrice' => 89, 'ParentID' => $jackets->ID])->write();
        Product::create(['Title' => 'Sun Hat', 'BasePrice' => 19, 'ParentID' => $hats->ID])->write();
        Product::create(['Title' => 'Mens Thing', 'BasePrice' => 29, 'ParentID' => $mens->ID])->write();
    }

    public function testApplyMatchesCategoryAndDescendants(): void
    {
        $this->seed();
        $facet = new CategoryFacet();

        $this->assertSame(3, $facet->apply(Product::get(), ['mens'])->count(), 'a parent category includes descendants');
        $this->assertSame(1, $facet->apply(Product::get(), ['jackets'])->count());
        $this->assertSame(2, $facet->apply(Product::get(), ['jackets', 'hats'])->count(), 'multiple categories OR-ed');
    }

    public function testUnknownSegmentYieldsNoProducts(): void
    {
        $this->seed();

        $this->assertSame(0, (new CategoryFacet())->apply(Product::get(), ['ghost'])->count());
    }

    public function testApplyWithNoSelectionIsUnfiltered(): void
    {
        $this->seed();

        $this->assertSame(3, (new CategoryFacet())->apply(Product::get(), [])->count());
    }

    public function testOptionsCarryCountsAndActiveFlag(): void
    {
        $this->seed();

        $options = (new CategoryFacet())->getOptions(Product::get(), new SearchQuery(filters: ['category' => ['jackets']]));
        $byValue = [];
        foreach ($options as $option) {
            $byValue[$option['value']] = $option;
        }

        $this->assertSame(3, $byValue['mens']['count'], 'parent counts its whole subtree');
        $this->assertSame(1, $byValue['jackets']['count']);
        $this->assertTrue($byValue['jackets']['active']);
        $this->assertFalse($byValue['mens']['active']);
    }

    public function testAdditionalCategoriesCountForTheirTree(): void
    {
        $this->seed();
        $hats = ProductCategory::get()->filter('URLSegment', 'hats')->first();
        $sale = ProductCategory::create(['Title' => 'Sale', 'URLSegment' => 'sale']);
        $sale->write();
        $jacket = Product::get()->filter('Title', 'Rain Jacket')->first();
        $jacket->ProductCategories()->add($sale);
        $jacket->ProductCategories()->add($hats);

        $byValue = [];
        foreach ((new CategoryFacet())->getOptions(Product::get(), new SearchQuery()) as $option) {
            $byValue[$option['value']] = $option['count'];
        }

        $this->assertSame(1, $byValue['sale'], 'an additional category counts the product');
        $this->assertSame(2, $byValue['hats'], 'the jacket also counts in Hats, once');
        $this->assertSame(3, $byValue['mens'], 'still three distinct products in the whole tree');
        // The counts match what the filter finds.
        foreach ($byValue as $segment => $count) {
            $this->assertSame($count, (new CategoryFacet())->apply(Product::get(), [$segment])->count(), $segment);
        }
    }

    public function testCountsTakeTheSameNumberOfQueriesForThreeOrThirtyCategories(): void
    {
        $this->assertSame(
            $this->countQueries(3),
            $this->countQueries(30),
            'the category counts take a fixed number of queries, not one per category'
        );
    }

    private function countQueries(int $categories): int
    {
        foreach (ProductCategory::get() as $category) {
            $category->delete();
        }
        foreach (Product::get() as $product) {
            $product->delete();
        }
        $parentID = 0;
        for ($i = 1; $i <= $categories; $i++) {
            // Every third category starts a new tree, the others nest under the one before.
            $category = ProductCategory::create([
                'Title' => 'C' . $i,
                'URLSegment' => 'c' . $i,
                'ParentID' => $i % 3 === 1 ? 0 : $parentID,
            ]);
            $category->write();
            $parentID = (int) $category->ID;
            $product = Product::create(['Title' => 'P' . $i, 'BasePrice' => 10, 'ParentID' => $category->ID]);
            $product->write();
            $product->ProductCategories()->add(ProductCategory::get()->sort('ID')->first());
        }

        $facet = new CategoryFacet();
        $options = $facet->getOptions(Product::get(), new SearchQuery());
        $this->assertCount($categories, $options, 'every category is counted');

        return QueryCounter::count(fn () => $facet->getOptions(Product::get(), new SearchQuery()));
    }
}
