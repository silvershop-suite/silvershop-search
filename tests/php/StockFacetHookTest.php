<?php

namespace SilverShop\Search\Tests;

use SilverShop\Page\Product;
use SilverShop\Search\Facet\StockFacet;
use SilverStripe\Dev\SapphireTest;

/**
 * A module that answers silvershop/stock's `updateHasAvailableStock` hook (e.g. a digital product that is always
 * available) is asked by the grouped stock count too.
 */
class StockFacetHookTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected static bool $use_draft_site = true;

    protected static $required_extensions = [
        Product::class => [StockFacetHookTestExtension::class],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists('SilverShop\\Stock\\Model\\ProductWarehouseStock')) {
            $this->markTestSkipped('silvershop/stock is not installed');
        }
    }

    public function testTheHookAnswersForTheProductsItKnows(): void
    {
        foreach (['Digital album', 'Vinyl album'] as $title) {
            Product::create(['Title' => $title, 'BasePrice' => 10])->write();
        }

        $found = (new StockFacet())->apply(Product::get(), ['in'])->column('Title');

        $this->assertSame(['Digital album'], $found, 'no stock records, but the hook says the digital one is available');
    }
}
