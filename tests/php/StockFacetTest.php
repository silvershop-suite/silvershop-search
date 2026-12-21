<?php

namespace SilverShop\Search\Tests;

use SilverShop\Search\Facet\StockFacet;
use SilverShop\Search\Query\SearchQuery;
use SilverStripe\Dev\SapphireTest;

class StockFacetTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected static $extra_dataobjects = [
        StockFacetTestBuyable::class,
    ];

    private function seed(): void
    {
        StockFacetTestBuyable::create(['Title' => 'A', 'Stocked' => true])->write();
        StockFacetTestBuyable::create(['Title' => 'B', 'Stocked' => true])->write();
        StockFacetTestBuyable::create(['Title' => 'C', 'Stocked' => false])->write();
    }

    public function testApplyKeepsOnlyInStock(): void
    {
        $this->seed();
        $facet = new StockFacet();

        $this->assertSame(2, $facet->apply(StockFacetTestBuyable::get(), ['in'])->count());
        $this->assertSame(3, $facet->apply(StockFacetTestBuyable::get(), [])->count(), 'no selection = unfiltered');
    }

    public function testOptionCountsInStock(): void
    {
        $this->seed();

        $options = (new StockFacet())->getOptions(
            StockFacetTestBuyable::get(),
            new SearchQuery(filters: ['stock' => ['in']])
        );

        $this->assertCount(1, $options);
        $this->assertSame('in', $options[0]['value']);
        $this->assertSame(2, $options[0]['count']);
        $this->assertTrue($options[0]['active']);
    }

    public function testAvailableOnlyWithTheStockModule(): void
    {
        // silvershop/stock adds hasAvailableStock() to Product; without it the facet is dormant.
        $this->assertSame(
            class_exists('SilverShop\\Stock\\Extensions\\ProductStockExtension'),
            (new StockFacet())->isAvailable()
        );
    }
}
