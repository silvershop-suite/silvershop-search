<?php

namespace SilverShop\Search\Tests;

use SilverStripe\Dev\TestOnly;
use SilverStripe\ORM\DataObject;

/**
 * A minimal buyable exposing the hasAvailableStock() method silvershop/stock would add, so the facet's own
 * filtering can be exercised without pulling in the stock module.
 */
class StockFacetTestBuyable extends DataObject implements TestOnly
{
    private static $table_name = 'Search_StockFacetTestBuyable';

    private static $db = [
        'Title' => 'Varchar',
        'Stocked' => 'Boolean',
    ];

    public function hasAvailableStock(int $require = 1): bool
    {
        return (bool) $this->Stocked;
    }
}
