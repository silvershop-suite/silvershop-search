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
use SilverStripe\Model\List\PaginatedList;
use SilverStripe\Security\InheritedPermissions;
use SilverStripe\Security\Member;
use SilverStripe\Versioned\Versioned;

/**
 * Search finds only what the visitor may see ({@see SearchVisibility}): ShowInSearch, the published stage unless the
 * visitor may view drafts, and canView() — in the results, the total, the pages and the facet counts.
 */
class SearchVisibilityTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected static bool $use_draft_site = true;

    private function category(string $title, array $extra = []): ProductCategory
    {
        $category = ProductCategory::create(['Title' => $title, 'URLSegment' => strtolower($title)] + $extra);
        $category->write();
        $category->publishSingle();

        return $category;
    }

    private function product(string $title, int $parentID, array $extra = [], bool $publish = true): Product
    {
        $product = Product::create(['Title' => $title, 'BasePrice' => 10, 'ParentID' => $parentID] + $extra);
        $product->write();
        if ($publish) {
            $product->publishSingle();
        }

        return $product;
    }

    protected function setUp(): void
    {
        parent::setUp();
        // SapphireTest logs in as an administrator; search as a visitor unless a test logs someone in.
        $this->logOut();
    }

    /**
     * @return array<int, string>
     */
    private function titles(): array
    {
        SearchVisibility::reset();
        $titles = (new DbSearchBackend())->query(new SearchQuery())->hits->column('Title');
        sort($titles);

        return $titles;
    }

    public function testHiddenProductsAreNotFound(): void
    {
        $shop = $this->category('Shop');
        $members = $this->category('Members', ['CanViewType' => InheritedPermissions::LOGGED_IN_USERS]);
        $this->product('Visible', $shop->ID);
        $this->product('Not in search', $shop->ID, ['ShowInSearch' => false]);
        $this->product('Draft only', $shop->ID, [], false);
        $this->product('For members', $shop->ID, ['CanViewType' => InheritedPermissions::LOGGED_IN_USERS]);
        $this->product('In members category', $members->ID);

        $this->assertSame(['Visible'], $this->titles(), 'a visitor finds only the public, published, searchable one');

        $customer = Member::create(['Email' => 'customer@example.com']);
        $customer->write();
        $this->logInAs($customer);
        $this->assertSame(
            ['For members', 'In members category', 'Visible'],
            $this->titles(),
            'a logged-in customer also finds what is restricted to members, not drafts or what is out of search'
        );

        $this->logInWithPermission('ADMIN');
        $this->assertSame(
            ['For members', 'In members category', 'Visible'],
            $this->titles(),
            'a CMS user on the published site finds what is published'
        );
        Versioned::withVersionedMode(function (): void {
            Versioned::set_stage(Versioned::DRAFT);
            $this->assertSame(
                ['Draft only', 'For members', 'In members category', 'Visible'],
                $this->titles(),
                'a CMS user previewing the draft site also finds drafts; ShowInSearch still applies'
            );
            $this->logOut();
            $this->assertSame(['Visible'], $this->titles(), 'a visitor never gets the draft site');
        });
    }

    public function testTotalPagesAndCountsLeaveHiddenProductsOut(): void
    {
        $shop = $this->category('Shop');
        foreach (range(1, 5) as $i) {
            $this->product('Public ' . $i, $shop->ID);
        }
        foreach (range(1, 3) as $i) {
            $this->product('Members ' . $i, $shop->ID, ['CanViewType' => InheritedPermissions::LOGGED_IN_USERS]);
        }

        SearchVisibility::reset();
        $results = (new DbSearchBackend())->query(new SearchQuery());
        $this->assertSame(5, $results->total);

        $pages = PaginatedList::create($results->hits)->setPageLength(2)->setCurrentPage(3);
        $this->assertSame(5, $pages->getTotalItems());
        $this->assertEquals(3, $pages->TotalPages());
        $this->assertCount(1, $pages->toArray(), 'the last page holds the fifth public product, nothing hidden');

        $category = null;
        foreach ($results->facets as $facet) {
            if ($facet['name'] === 'category') {
                $category = $facet['options'][0] ?? null;
            }
        }
        $this->assertNotNull($category);
        $this->assertSame(5, $category['count'], 'the category count leaves the hidden products out');
    }

    public function testProductsInAnOrphanedCategoryAreNotFound(): void
    {
        // Nothing restricts viewing here, so only the page tree is checked (no product is loaded for canView()).
        // By default unpublishing a page unpublishes what is under it; without that, orphans stay behind.
        Config::modify()->set(SiteTree::class, 'enforce_strict_hierarchy', false);
        $shop = $this->category('Shop');
        $gone = $this->category('Gone');
        $sub = $this->category('Sub', ['ParentID' => $gone->ID]);
        $this->product('Kept', $shop->ID);
        $this->product('Under gone', $gone->ID);
        $this->product('Under sub', $sub->ID);
        $gone->deleteFromStage(Versioned::LIVE);
        Versioned::set_stage(Versioned::LIVE);

        $viewable = [];
        foreach (Versioned::get_by_stage(Product::class, Versioned::LIVE)->sort('Title') as $product) {
            if ($product->canView()) {
                $viewable[] = $product->Title;
            }
        }
        $this->assertSame(['Kept', 'Under gone'], $viewable, 'core: a product may lose its own category');
        $this->assertSame($viewable, $this->titles(), 'search finds what canView() allows');
    }

    public function testFilterNarrowsAnyProductList(): void
    {
        $shop = $this->category('Shop');
        $visible = $this->product('Visible', $shop->ID);
        $hidden = $this->product('Hidden', $shop->ID, ['ShowInSearch' => false]);

        $list = SearchVisibility::filter(Product::get()->filter('ID', [$visible->ID, $hidden->ID]));

        $this->assertSame([(int) $visible->ID], array_map('intval', $list->column('ID')));
    }

    public function testCanViewCheckCanBeSwitchedOff(): void
    {
        $shop = $this->category('Shop');
        $this->product('Visible', $shop->ID);
        $this->product('For members', $shop->ID, ['CanViewType' => InheritedPermissions::LOGGED_IN_USERS]);

        Config::modify()->set(SearchVisibility::class, 'check_can_view', false);

        $this->assertSame(['For members', 'Visible'], $this->titles());
    }
}
