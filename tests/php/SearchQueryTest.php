<?php

namespace SilverShop\Search\Tests;

use SilverShop\Search\Query\SearchQuery;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Dev\SapphireTest;

class SearchQueryTest extends SapphireTest
{
    protected $usesDatabase = false;

    public function testParsesTermsFacetsSortAndPaging(): void
    {
        $request = new HTTPRequest('GET', '/search', [
            'q' => 'jacket',
            'brand' => '5,8',
            'price' => '25-50',
            'sort' => 'price_asc',
            'start' => '12',
        ]);

        $query = SearchQuery::fromRequest($request, ['brand', 'price'], 12);

        $this->assertSame('jacket', $query->terms);
        $this->assertSame(['5', '8'], $query->selected('brand'), 'comma-separated values split');
        $this->assertSame(['25-50'], $query->selected('price'));
        $this->assertSame('price_asc', $query->sort);
        $this->assertSame(12, $query->start);
        $this->assertTrue($query->hasTerms());
    }

    public function testUnknownFacetAndBlankTerms(): void
    {
        $query = SearchQuery::fromRequest(new HTTPRequest('GET', '/search'), ['brand'], 12);

        $this->assertSame('', $query->terms);
        $this->assertFalse($query->hasTerms());
        $this->assertSame([], $query->selected('brand'), 'no value for an unselected facet');
        $this->assertSame([], $query->selected('colour'), 'no value for an unregistered facet');
    }

    public function testAcceptsFacetValuesSentAsAList(): void
    {
        // A plain HTML form with checkboxes sends brand[]=5&brand[]=8; that used to become the text "Array".
        $request = new HTTPRequest('GET', '/search', [
            'brand' => ['5', '8'],
            'price' => ['0-25', '25-50,50-100', ''],
            'colour' => ['3', '3'],
        ]);

        $query = SearchQuery::fromRequest($request, ['brand', 'price', 'colour'], 12);

        $this->assertSame(['5', '8'], $query->selected('brand'), 'a list gives the same values as brand=5,8');
        $this->assertSame(['0-25', '25-50', '50-100'], $query->selected('price'), 'list items may be comma lists');
        $this->assertSame(['3'], $query->selected('colour'), 'a value given twice counts once');
    }

    public function testAListForASingleValueVarIsIgnored(): void
    {
        $request = new HTTPRequest('GET', '/search', ['q' => ['shirt'], 'sort' => ['x'], 'start' => ['5']]);

        $query = SearchQuery::fromRequest($request, [], 12);

        $this->assertSame('', $query->terms, 'q[]= is not the text "Array"');
        $this->assertSame('', $query->sort);
        $this->assertSame(0, $query->start);
    }

    public function testValuesNormalisesEveryForm(): void
    {
        $this->assertSame([], SearchQuery::values(null));
        $this->assertSame([], SearchQuery::values(' , '));
        $this->assertSame(['5', '8'], SearchQuery::values(' 5, 8 '));
        $this->assertSame(['5', '8', '9'], SearchQuery::values(['5,8', ['9']]));
    }
}
