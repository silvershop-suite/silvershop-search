<?php

namespace SilverShop\Search\Tests;

use SilverShop\Page\Product;
use SilverShop\Search\SearchPage;
use SilverShop\Search\SearchPageController;
use SilverShop\Search\View\FacetView;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\Session;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\i18n\i18n;
use SilverStripe\Model\ArrayData;
use SilverStripe\Model\List\ArrayList;
use SilverStripe\Model\List\PaginatedList;
use SilverStripe\ORM\FieldType\DBField;
use SilverStripe\View\SSViewer;

/**
 * The search page: the controller counts the result once, and the module's own template works under a strict content
 * security policy (no style attributes) with its labels translated.
 */
class SearchPageTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected static bool $use_draft_site = true;

    public function testTheTotalIsCountedOnce(): void
    {
        foreach (['Red shirt', 'Blue shirt', 'Green shirt'] as $title) {
            $product = Product::create(['Title' => $title, 'BasePrice' => 10]);
            $product->write();
            $product->publishSingle();
        }
        Config::modify()->set(SearchPage::class, 'products_per_page', 2);
        $page = SearchPage::create(['Title' => 'Search', 'URLSegment' => 'search']);
        $page->write();

        $request = new HTTPRequest('GET', 'search', ['q' => 'shirt']);
        $request->setSession(new Session([]));
        $controller = SearchPageController::create($page);
        $controller->setRequest($request);
        $controller->pushCurrent();
        try {
            $result = $controller->index($request);
        } finally {
            $controller->popCurrent();
        }

        $this->assertSame(3, $result->Total);
        $pages = $result->Results;
        $this->assertInstanceOf(PaginatedList::class, $pages);
        $total = null;
        $queries = QueryCounter::count(function () use ($pages, &$total): void {
            $total = $pages->getTotalItems();
        });
        $this->assertSame(3, $total);
        $this->assertSame(0, $queries, 'the pages take the total the backend counted, not a second COUNT');
        $this->assertEquals(2, $pages->TotalPages());
    }

    private function render(): string
    {
        $request = new HTTPRequest('GET', '/search');
        $facets = FacetView::build([[
            'name' => 'color',
            'title' => 'Colour',
            'options' => [['value' => '5', 'label' => 'Red', 'count' => 2, 'active' => false, 'swatch' => '#c0392b']],
        ]], $request, '/search');
        $products = ArrayList::create();
        foreach (['One', 'Two', 'Three'] as $title) {
            $products->push(ArrayData::create([
                'Title' => $title,
                'Link' => '/' . strtolower($title),
                'Price' => DBField::create_field('Currency', 10),
            ]));
        }

        return (string) SSViewer::create(['type' => 'Layout', SearchPage::class])->process(ArrayData::create([
            'Title' => 'Search',
            'Query' => '',
            'Total' => 3,
            'Facets' => $facets,
            'Results' => PaginatedList::create($products)->setPageLength(2),
        ]));
    }

    public function testTheTemplateNeedsNoInlineStyle(): void
    {
        $html = $this->render();

        $this->assertStringNotContainsString('style=', $html, 'a strict content security policy blocks style attributes');
        $this->assertStringContainsString('fill="#c0392b"', $html, 'the swatch colour is drawn');
        $this->assertStringContainsString('aria-label="Pagination"', $html);
    }

    public function testThePaginationLabelIsTranslated(): void
    {
        $html = i18n::with_locale('nl_NL', fn () => $this->render());

        $this->assertStringContainsString('aria-label="Paginanummers"', $html);
    }
}
