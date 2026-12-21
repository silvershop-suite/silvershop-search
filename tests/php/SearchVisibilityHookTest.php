<?php

namespace SilverShop\Search\Tests;

use SilverShop\Page\Product;
use SilverShop\Page\ProductCategory;
use SilverShop\Search\Backend\DbSearchBackend;
use SilverShop\Search\Backend\SearchVisibility;
use SilverShop\Search\Query\SearchQuery;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Security\InheritedPermissions;
use SilverStripe\Security\Member;
use SilverStripe\Versioned\Versioned;

/**
 * A module's canView() veto (here: a test extension; in the suite e.g. timed-availability's out-of-season products)
 * keeps a product out of search, its total and its counts.
 */
class SearchVisibilityHookTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected static bool $use_draft_site = true;

    protected static $required_extensions = [
        Product::class => [SearchVisibilityHookTestExtension::class],
    ];

    public function testAnExtensionsCanViewVetoIsHonoured(): void
    {
        foreach (['Shirt', 'Secret shirt', 'Socks'] as $title) {
            $product = Product::create(['Title' => $title, 'BasePrice' => 10]);
            $product->write();
            $product->publishSingle();
        }
        $this->logInWithPermission('ADMIN');
        SearchVisibility::reset();

        $results = (new DbSearchBackend())->query(new SearchQuery(terms: 'shirt'));

        $this->assertSame(['Shirt'], $results->hits->column('Title'));
        $this->assertSame(1, $results->total);
    }

    private function category(string $title, int $parentID = 0, array $extra = []): ProductCategory
    {
        $category = ProductCategory::create(['Title' => $title, 'ParentID' => $parentID] + $extra);
        $category->write();
        $category->publishSingle();

        return $category;
    }

    private function product(string $title, int $parentID = 0, array $extra = []): void
    {
        $product = Product::create(['Title' => $title, 'BasePrice' => 10, 'ParentID' => $parentID] + $extra);
        $product->write();
        $product->publishSingle();
    }

    /**
     * The check works out a category's answer once for all its products. It must give what canView() gives on each
     * product itself.
     */
    public function testItAnswersAsCanViewDoesOnEveryProduct(): void
    {
        Config::modify()->set(SiteTree::class, 'enforce_strict_hierarchy', false);
        $forMembers = ['CanViewType' => InheritedPermissions::LOGGED_IN_USERS];
        $forAnyone = ['CanViewType' => InheritedPermissions::ANYONE];

        $shop = $this->category('Shop');
        $members = $this->category('Members', 0, $forMembers);
        $membersSub = $this->category('Members sub', $members->ID);
        $gone = $this->category('Gone');
        $goneSub = $this->category('Gone sub', $gone->ID);

        $this->product('Without category');
        foreach ([$shop, $members, $membersSub, $gone, $goneSub] as $category) {
            $this->product('In ' . $category->Title, $category->ID);
            $this->product('Secret in ' . $category->Title, $category->ID);
            $this->product('Members only in ' . $category->Title, $category->ID, $forMembers);
            $this->product('Anyone in ' . $category->Title, $category->ID, $forAnyone);
        }
        $gone->deleteFromStage(Versioned::LIVE);
        Versioned::set_stage(Versioned::LIVE);

        $customer = Member::create(['Email' => 'customer@example.com']);
        $customer->write();
        $admin = $this->createMemberWithPermission('ADMIN');

        $found = [];
        foreach (['visitor' => null, 'customer' => $customer, 'admin' => $admin] as $who => $member) {
            $member ? $this->logInAs($member) : $this->logOut();
            SearchVisibility::reset();

            $viewable = [];
            foreach (Versioned::get_by_stage(Product::class, Versioned::LIVE)->sort('Title') as $product) {
                if ($product->canView($member)) {
                    $viewable[] = $product->Title;
                }
            }
            $found[$who] = SearchVisibility::products($member)->sort('Title')->column('Title');
            $this->assertSame($viewable, $found[$who], $who);
        }

        $this->assertContains('In Gone', $found['visitor'], 'core: a product may lose its own category');
        $this->assertNotContains('In Gone sub', $found['visitor'], 'its category is orphaned');
        $this->assertNotContains('In Members sub', $found['visitor']);
        $this->assertContains('In Members sub', $found['customer']);
        $this->assertContains('In Gone sub', $found['admin']);
        $this->assertNotContains('Secret in Shop', $found['admin'], "the extension's veto counts for everyone");
    }

    public function testMoreProductsDoNotMeanMoreQueries(): void
    {
        $this->logOut();
        $shop = $this->category('Shop');
        $sub = $this->category('Sub', $shop->ID);
        $queries = function (): int {
            // Once before counting: writing a page empties caches that have nothing to do with this check.
            SearchVisibility::products()->column('ID');
            SearchVisibility::reset();

            return QueryCounter::count(fn () => SearchVisibility::products()->column('ID'));
        };

        foreach (range(1, 3) as $i) {
            $this->product('Few ' . $i, $sub->ID);
        }
        $few = $queries();
        foreach (range(1, 20) as $i) {
            $this->product('Many ' . $i, $sub->ID);
        }

        // Not compared exactly: a query more or less can come from a cache elsewhere. Asked per product it is 20 more.
        $this->assertLessThan($few + 10, $queries());
    }
}
