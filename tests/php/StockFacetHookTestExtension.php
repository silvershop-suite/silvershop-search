<?php

namespace SilverShop\Search\Tests;

use SilverShop\Page\Product;
use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;

/**
 * Declares products whose title starts with "Digital" always available, as silvershop-suite/downloads does.
 *
 * @extends Extension<Product>
 */
class StockFacetHookTestExtension extends Extension implements TestOnly
{
    public function updateHasAvailableStock(&$available, int $require = 1): void
    {
        if (str_starts_with((string) $this->getOwner()->Title, 'Digital')) {
            $available = true;
        }
    }
}
