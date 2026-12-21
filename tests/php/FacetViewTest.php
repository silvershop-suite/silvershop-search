<?php

namespace SilverShop\Search\Tests;

use SilverShop\Search\View\FacetView;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Dev\SapphireTest;

class FacetViewTest extends SapphireTest
{
    protected $usesDatabase = false;

    private function facetData(): array
    {
        return [[
            'name' => 'color',
            'title' => 'Color',
            'options' => [
                ['value' => '5', 'label' => 'Red', 'count' => 3, 'active' => false, 'swatch' => '#ff0000'],
                ['value' => '8', 'label' => 'Blue', 'count' => 2, 'active' => true],
            ],
        ]];
    }

    public function testCarriesSwatchWhenProvided(): void
    {
        $view = FacetView::build($this->facetData(), new HTTPRequest('GET', '/search'), '/search');

        $options = $view->first()->Options;
        $this->assertSame('#ff0000', $options->first()->Swatch, 'swatch passed through for the colour option');
        $this->assertNull($options->last()->Swatch, 'no swatch on an option that omits it');
    }

    public function testToggleLinkAddsAndRemovesValues(): void
    {
        $request = new HTTPRequest('GET', '/search', ['color' => '8']);

        // '5' not selected → adding it joins the CSV; '8' already selected → removing it drops the param.
        $this->assertStringContainsString('color=8%2C5', FacetView::toggleLink($request, '/search', 'color', '5'));
        $this->assertStringNotContainsString('color=', FacetView::toggleLink($request, '/search', 'color', '8'));
    }

    public function testToggleLinkWritesAListAsTheCommaForm(): void
    {
        $request = new HTTPRequest('GET', '/search', ['color' => ['8', '9'], 'q' => 'shirt']);

        $link = FacetView::toggleLink($request, '/search', 'color', '5');

        $this->assertStringContainsString('color=8%2C9%2C5', $link, 'the list becomes one comma var, plus the new value');
        $this->assertStringContainsString('q=shirt', $link);
        $this->assertStringContainsString(
            'color=9',
            FacetView::toggleLink($request, '/search', 'color', '8'),
            'removing a value from a list keeps the others'
        );
    }
}
