<?php

namespace SilverShop\Search\Tests;

use SilverShop\Model\Order;
use SilverShop\Model\Product\OrderItem;
use SilverShop\Model\Variation\Variation;
use SilverShop\Page\Product;
use SilverShop\Search\Facet\StockFacet;
use SilverShop\Search\Query\SearchQuery;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\ORM\DataObject;

/**
 * The stock facet over real silvershop/stock data: grouped queries that agree with stock's own hasAvailableStock(),
 * and the same number of queries for 3 or 30 products.
 */
class StockFacetGroupedTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected static bool $use_draft_site = true;

    private const WAREHOUSE = 'SilverShop\\Stock\\Model\\ProductWarehouse';

    private const STOCK = 'SilverShop\\Stock\\Model\\ProductWarehouseStock';

    private int $warehouse = 0;

    private int $secondWarehouse = 0;

    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists(self::STOCK)) {
            $this->markTestSkipped('silvershop/stock is not installed');
        }
        $warehouse = self::WAREHOUSE;
        $this->warehouse = (int) $warehouse::create(['Title' => 'Main'])->write();
        $this->secondWarehouse = (int) $warehouse::create(['Title' => 'Second'])->write();
    }

    private function product(string $title): Product
    {
        $product = Product::create(['Title' => $title, 'BasePrice' => 10]);
        $product->write();

        return $product;
    }

    private function variation(Product $product): Variation
    {
        $variation = Variation::create(['ProductID' => $product->ID, 'Price' => 10]);
        $variation->write();

        return $variation;
    }

    private function stock(DataObject $buyable, string $quantity, ?int $warehouse = null): void
    {
        $stock = self::STOCK;
        $stock::create([
            'WarehouseID' => $warehouse ?? $this->warehouse,
            'ProductID' => $buyable->ID,
            'ProductClass' => $buyable->ClassName,
            'Quantity' => $quantity,
        ])->write();
    }

    private function reserveInAnotherCart(Product $product, int $quantity): void
    {
        $order = Order::create(['Status' => 'Cart']);
        $order->write();
        OrderItem::create([
            'OrderID' => $order->ID,
            'ProductID' => $product->ID,
            'ProductVersion' => $product->Version,
            'Quantity' => $quantity,
        ])->write();
    }

    /**
     * @return array<string, Product>
     */
    private function seed(): array
    {
        $products = [];
        foreach (['held', 'none', 'unlimited', 'untracked', 'split', 'reserved', 'varied', 'variedOut'] as $name) {
            $products[$name] = $this->product($name);
        }
        $this->stock($products['held'], '5');
        $this->stock($products['none'], '0');
        $this->stock($products['unlimited'], '-1');
        $this->stock($products['split'], '1');
        $this->stock($products['split'], '1', $this->secondWarehouse);
        $this->stock($products['reserved'], '2');
        $this->reserveInAnotherCart($products['reserved'], 2);
        $this->stock($this->variation($products['varied']), '0');
        $this->stock($this->variation($products['varied']), '3');
        $this->stock($this->variation($products['variedOut']), '0');

        return $products;
    }

    public function testInStockAgreesWithTheStockModule(): void
    {
        $products = $this->seed();

        $expected = [];
        foreach ($products as $name => $product) {
            if ($product->hasAvailableStock()) {
                $expected[] = $name;
            }
        }
        $this->assertEqualsCanonicalizing(['held', 'unlimited', 'split', 'varied'], $expected, 'the fixture is as meant');

        $found = (new StockFacet())->apply(Product::get(), ['in'])->column('Title');
        $this->assertEqualsCanonicalizing($expected, $found);

        $options = (new StockFacet())->getOptions(Product::get(), new SearchQuery());
        $this->assertSame(count($expected), $options[0]['count']);
    }

    public function testCountsTakeTheSameNumberOfQueriesForThreeOrThirtyProducts(): void
    {
        $this->assertSame(
            $this->countQueries(3),
            $this->countQueries(30),
            'the stock counts take a fixed number of queries, not one (or more) per product'
        );
    }

    private function countQueries(int $products): int
    {
        foreach (Product::get() as $product) {
            $product->delete();
        }
        for ($i = 1; $i <= $products; $i++) {
            $product = $this->product('P' . $i);
            if ($i % 2) {
                $this->stock($product, (string) ($i % 4));
            } else {
                $this->stock($this->variation($product), (string) ($i % 3));
                $this->stock($this->variation($product), '0');
            }
        }

        $facet = new StockFacet();
        $facet->getOptions(Product::get(), new SearchQuery());

        return QueryCounter::count(fn () => $facet->getOptions(Product::get(), new SearchQuery()));
    }
}
