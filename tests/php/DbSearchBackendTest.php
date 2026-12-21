<?php

namespace SilverShop\Search\Tests;

use SilverShop\Model\Variation\Variation;
use SilverShop\Page\Product;
use SilverShop\Search\Backend\DbSearchBackend;
use SilverShop\Search\Query\SearchQuery;
use SilverStripe\Dev\SapphireTest;

class DbSearchBackendTest extends SapphireTest
{
    protected static $fixture_file = 'fixtures/products.yml';

    protected static bool $use_draft_site = true;

    protected function setUp(): void
    {
        parent::setUp();
        // A visitor searches the published catalogue (SearchVisibility), so publish the fixtures.
        foreach (Product::get() as $product) {
            $product->publishSingle();
        }
    }

    public function testFullTextMatchesTitleAndContent(): void
    {
        $results = (new DbSearchBackend())->query(new SearchQuery(terms: 'wool'));

        // "Wool Socks", "Wool Hat" (titles) + "Matching wool hat" (content) → socks + hat; not the jacket.
        $this->assertSame(2, $results->total);

        $results = (new DbSearchBackend())->query(new SearchQuery(terms: 'jacket'));
        $this->assertSame(1, $results->total);
    }

    public function testSortByPriceAscending(): void
    {
        $results = (new DbSearchBackend())->query(new SearchQuery(sort: 'price_asc'));

        $this->assertSame(3, $results->total);
        $this->assertSame('Wool Socks', $results->hits->first()->Title, 'cheapest (12.50) first');
    }

    public function testPriceFacetSelectionNarrowsResults(): void
    {
        $results = (new DbSearchBackend())->query(new SearchQuery(filters: ['price' => ['50-100']]));

        $this->assertSame(1, $results->total, 'only the 89.00 jacket is in 50–100');
        $this->assertSame('Rain Jacket', $results->hits->first()->Title);
    }

    public function testResultsCarryFacetData(): void
    {
        $results = (new DbSearchBackend())->query(new SearchQuery());

        $this->assertNotEmpty($results->facets, 'facet data is returned');
        $names = array_column($results->facets, 'name');
        $this->assertContains('price', $names, 'the price facet is present');
        $this->assertContains('category', $names, 'the category facet is present');
    }

    public function testSortByPriceUsesWhatTheCustomerPays(): void
    {
        // The hat (base 22.00) sells only as variations at 5.00, so it is the cheapest.
        $hat = Product::get()->filter('Title', 'Wool Hat')->first();
        foreach ([5, 7] as $price) {
            Variation::create(['ProductID' => $hat->ID, 'Price' => $price])->write();
        }
        $hat->publishRecursive();
        foreach (Variation::get()->filter('ProductID', $hat->ID) as $variation) {
            $variation->publishSingle();
        }

        $results = (new DbSearchBackend())->query(new SearchQuery(sort: 'price_asc'));
        $this->assertSame(['Wool Hat', 'Wool Socks', 'Rain Jacket'], $results->hits->column('Title'));
        $this->assertSame(3, $results->total);

        $results = (new DbSearchBackend())->query(new SearchQuery(sort: 'price_desc'));
        $this->assertSame(['Rain Jacket', 'Wool Socks', 'Wool Hat'], $results->hits->column('Title'));
    }
}
