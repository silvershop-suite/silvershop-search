<?php

declare(strict_types=1);

namespace SilverShop\Search\Extension;

use SilverShop\Search\Facet\FacetApplier;
use SilverShop\Search\Facet\FacetRegistry;
use SilverShop\Search\Query\SearchQuery;
use SilverShop\Search\View\FacetView;
use SilverStripe\Control\Controller;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Core\Extension;
use SilverStripe\Model\List\ArrayList;
use SilverStripe\ORM\DataList;

/**
 * Faceted navigation on category pages. Applied to both ProductCategory (its `updateProductsShowable` hook narrows
 * the listing by the request's facet selections — bookmarkable `/category/?brand=…&price=…`, theme-agnostic) and to
 * ProductCategoryController (exposes `$SearchFacets` for an opt-in sidebar: add it to the category template).
 *
 * The same registered facets drive the category page, the search results page and brand pages, so refinement behaves
 * consistently everywhere.
 */
class ProductCategoryFacetExtension extends Extension
{
    /**
     * Guards against re-entrancy: {@see SearchFacets()} calls ProductsShowable() to get the unfiltered base for
     * counting, which must not itself be narrowed. Runtime state, not configuration (hence not private).
     */
    protected static bool $suspend = false;

    /**
     * {@see SearchFacets()} per owner, for the rest of the request: templates ask for it more than once, and building it
     * costs the cache key (a few queries) or the whole counting pass. Keyed by owner because Silverstripe shares one
     * extension instance between all owners. False: no facets.
     *
     * @var \WeakMap<object, ArrayList|false>|null
     */
    private ?\WeakMap $facets = null;

    /**
     * Narrow the category's product listing by the active facet selections (core model hook). Handles the plain-core
     * path, where core builds the list itself and then calls this.
     */
    public function updateProductsShowable(&$products): void
    {
        $this->narrow($products);
    }

    /**
     * Also narrow a list that another module supplied up front via core's `overrideProductsShowable` hook (e.g.
     * silvershop-suite/category-index's EffectiveCategories index). Core returns that override immediately, skipping
     * `updateProductsShowable`, so without this the facet selections would be silently ignored on category pages
     * whenever such a module is installed. This extension is ordered to run after the supplier (see _config), so the
     * override is already set when we narrow it. No-op when nothing supplied an override.
     *
     * @param mixed $override
     */
    public function overrideProductsShowable(&$override, $recursive): void
    {
        $this->narrow($override);
    }

    /**
     * Apply the request's facet selections to a product DataList in place. Guarded against re-entrancy (sidebar
     * counting) and against being called with a non-list / outside a request.
     *
     * @param mixed $products
     */
    private function narrow(&$products): void
    {
        if (self::$suspend || !$products instanceof DataList) {
            return;
        }

        $request = Controller::curr()?->getRequest();
        if (!$request instanceof HTTPRequest) {
            return;
        }

        $products = FacetApplier::applyProducts($products, $this->queryFrom($request));
    }

    /**
     * Facet sidebar data for the current category (counts against the whole category, before narrowing). Returns null
     * off a category controller or when there are no facets. Opt-in: reference `$SearchFacets` in the category template.
     * Built once per page (owner) and request.
     */
    public function SearchFacets(): ?ArrayList
    {
        $owner = $this->getOwner();
        $this->facets ??= new \WeakMap();
        if (!isset($this->facets[$owner])) {
            $this->facets[$owner] = $this->buildFacets() ?? false;
        }

        return $this->facets[$owner] ?: null;
    }

    private function buildFacets(): ?ArrayList
    {
        $category = $this->owner->hasMethod('data') ? $this->owner->data() : null;
        if (!$category || !$category->hasMethod('ProductsShowable')) {
            return null;
        }

        self::$suspend = true;
        try {
            $base = $category->ProductsShowable();
        } finally {
            self::$suspend = false;
        }

        if (!$base instanceof DataList) {
            return null;
        }

        $request = $this->owner->getRequest();
        $facets = FacetApplier::facetData($base, $this->queryFrom($request));

        return FacetView::build($facets, $request, (string) $category->Link());
    }

    private function queryFrom(HTTPRequest $request): SearchQuery
    {
        return SearchQuery::fromRequest($request, (new FacetRegistry())->names());
    }
}
