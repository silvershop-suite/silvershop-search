<?php

namespace SilverShop\Search\Tests;

use SilverShop\Page\Product;
use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;

/**
 * Hides products whose title starts with "Secret" from everyone.
 *
 * @extends Extension<Product>
 */
class SearchVisibilityHookTestExtension extends Extension implements TestOnly
{
    public function canView($member = null): ?bool
    {
        return str_starts_with((string) $this->getOwner()->Title, 'Secret') ? false : null;
    }
}
