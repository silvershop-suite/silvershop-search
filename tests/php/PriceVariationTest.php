<?php

namespace SilverShop\Search\Tests;

use SilverShop\Model\Variation\Variation;
use SilverShop\Page\Product;
use SilverShop\Search\Facet\PriceFacet;
use SilverShop\Search\Query\ListQuery;
use SilverShop\Search\Query\ProductPrice;
use SilverShop\Search\Query\SearchQuery;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\ORM\DataObject;
use SilverStripe\Versioned\Versioned;

/**
 * The price facet filters and counts on what the customer pays: the lowest variation price for a product with priced
 * variations (as core's price range shows it), else the product's own price.
 */
class PriceVariationTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected static bool $use_draft_site = true;

    protected function setUp(): void
    {
        parent::setUp();
        Config::modify()->set(PriceFacet::class, 'buckets', [[0, 10], [10, 30], [30, 60], [60, null]]);
    }

    /**
     * @param array<int, float|int> $variationPrices
     */
    private function product(string $title, float $basePrice, array $variationPrices = [], array $extra = []): Product
    {
        $product = Product::create(['Title' => $title, 'BasePrice' => $basePrice] + $extra);
        $product->write();
        foreach ($variationPrices as $price) {
            Variation::create(['ProductID' => $product->ID, 'Price' => $price])->write();
        }

        return $product;
    }

    /**
     * @return array<int, string>
     */
    private function titles(array $selected, ?\SilverStripe\ORM\DataList $list = null): array
    {
        $titles = (new PriceFacet())->apply($list ?? Product::get(), $selected)->column('Title');
        sort($titles);

        return $titles;
    }

    private function seed(): void
    {
        $this->product('Socks', 16, [8, 8]);          // every variation 8.00: sells for 8.00
        $this->product('Boots', 50, [70, 40]);        // from 40.00
        $this->product('Belt', 20, [0]);              // no priced variation: its own 20.00
        $this->product('Scarf', 5);                   // no variations: 5.00
        $this->product('Coat', 120, [65]);            // 65.00
    }

    public function testFiltersOnWhatTheCustomerPays(): void
    {
        $this->seed();

        $this->assertSame(['Scarf', 'Socks'], $this->titles(['0-10']), 'Socks (base 16) sells for 8');
        $this->assertSame(['Belt'], $this->titles(['10-30']), 'a variation without its own price is ignored');
        $this->assertSame(['Boots'], $this->titles(['30-60']), 'the lowest variation price counts');
        $this->assertSame(['Coat'], $this->titles(['60-']));
        $this->assertSame(['Boots', 'Scarf', 'Socks'], $this->titles(['0-10', '30-60']), 'buckets are OR-ed');
    }

    public function testCountsMatchTheFilterInOneQuery(): void
    {
        $this->seed();
        $facet = new PriceFacet();

        $counts = [];
        $queries = QueryCounter::count(function () use ($facet, &$counts): void {
            foreach ($facet->getOptions(Product::get(), new SearchQuery()) as $option) {
                $counts[$option['value']] = $option['count'];
            }
        });

        $this->assertSame(['0-10' => 2, '10-30' => 1, '30-60' => 1, '60-' => 1], $counts);
        $this->assertSame(1, $queries, 'all buckets are counted in one query');
        foreach ($counts as $value => $count) {
            $this->assertCount($count, $this->titles([$value]), $value);
        }
    }

    public function testTheLiveSiteReadsThePublishedProducts(): void
    {
        $socks = $this->product('Socks', 16, [8]);
        $socks->publishRecursive();
        $this->product('Draft socks', 16, [8]);

        $live = Versioned::get_by_stage(Product::class, Versioned::LIVE);
        $this->assertSame(['Socks'], $this->titles(['0-10'], $live), 'on the live site it sells for 8');
        $this->assertSame(['Draft socks', 'Socks'], $this->titles(['0-10']), 'the draft site has both');

        if (!ListQuery::isStaged(Variation::class)) {
            // Core keeps one (unstaged) variation table: a price change shows on both sites at once.
            return;
        }
        foreach (Variation::get()->filter('ProductID', $socks->ID) as $variation) {
            $variation->publishSingle();
            $variation->Price = 20;
            $variation->write();
        }
        $this->assertSame(['Socks'], $this->titles(['0-10'], $live), 'the live site keeps the published price');
        $this->assertSame(['Socks'], $this->titles(['10-30']), 'the draft site shows the new price');
    }

    public function testPricedFromBaseUsesTheProductPrice(): void
    {
        if (!DataObject::getSchema()->fieldSpec(Product::class, 'PriceVariationsFromBase')) {
            $this->markTestSkipped('this silvershop/core has no "price variations from base"');
        }
        $this->product('Flat', 25, [5], ['PriceVariationsFromBase' => true]);

        $this->assertSame(['Flat'], $this->titles(['10-30']));
        $this->assertSame([], $this->titles(['0-10']));
    }

    public function testSortUsesTheSamePrice(): void
    {
        $this->seed();

        $this->assertSame(
            ['Scarf', 'Socks', 'Belt', 'Boots', 'Coat'],
            ProductPrice::sort(Product::get(), 'ASC')->column('Title')
        );
        $this->assertSame('Coat', ProductPrice::sort(Product::get(), 'DESC')->first()->Title);
    }
}
