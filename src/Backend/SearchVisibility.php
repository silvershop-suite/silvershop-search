<?php

declare(strict_types=1);

namespace SilverShop\Search\Backend;

use Psr\SimpleCache\CacheInterface;
use SilverShop\Page\Product;
use SilverShop\Search\Facet\FacetApplier;
use SilverShop\Search\Query\ListQuery;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Core\ClassInfo;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Extension;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Core\Resettable;
use SilverStripe\ORM\DataList;
use SilverStripe\ORM\DataObject;
use SilverStripe\Security\InheritedPermissions;
use SilverStripe\Security\Member;
use SilverStripe\Security\Permission;
use SilverStripe\Security\Security;
use SilverStripe\SiteConfig\SiteConfig;
use SilverStripe\Versioned\Versioned;

/**
 * Which products a visitor may find. Every backend narrows its product list through {@see self::filter()}, so a
 * product the visitor may not see never shows in the results, the total, the pages or the facet counts:
 *
 *  1. In SQL: `ShowInSearch` (the CMS "Show in search?" box) and the stage: the published (Live) stage, unless the
 *     visitor may view draft content (a CMS user previewing the draft site).
 *  2. `canView()`: products the visitor may not view (for logged-in members or certain groups only, under a restricted
 *     or missing parent, or vetoed by an extension such as an out-of-season product) are excluded by ID in SQL, so the
 *     list stays a lazy DataList and totals, paging and counts agree. Those IDs are worked out over the whole
 *     searchable catalogue (not per query) and cached per stage + visitor + catalogue version for
 *     {@see self::$cache_ttl} seconds. When nothing in the shop can restrict viewing (no page restricted to members or
 *     groups, the site's "Who can view pages" lets this visitor in, no canView() extension or override on a product
 *     class), only products in an orphaned category can fail, and those are found from the page tree without loading a
 *     product.
 *     Otherwise every searchable product's canView() is asked, in chunks, once per cache period.
 */
final class SearchVisibility implements Resettable
{
    use Configurable;

    /**
     * Check canView() (step 2). Off: only ShowInSearch and the stage are applied.
     */
    private static bool $check_can_view = true;

    /**
     * Seconds a visitor's canView() result stays cached. The catalogue version (a product or category added, edited
     * or removed) renews it sooner; this is the backstop for what that can't see, such as a member's groups or a
     * time-based rule. 0 = no expiry (catalogue version and `?flush` only).
     */
    private static int $cache_ttl = 300;

    /**
     * Extensions with a canView() that step 1 already covers (Versioned: the stage). Any other canView() extension on
     * a product class means every product is asked.
     *
     * @var array<int, string>
     */
    private static array $covered_can_view_extensions = [
        Versioned::class,
    ];

    /**
     * Hidden product IDs per stage + member, for the rest of the request (not configuration, hence not private).
     *
     * @var array<string, array<int, int>>
     */
    protected static array $memo = [];

    protected static ?bool $hasCanViewHooks = null;

    /**
     * Narrow a product list to what the visitor may find: ShowInSearch, the stage they may see, canView().
     */
    public static function filter(DataList $products, ?Member $member = null): DataList
    {
        $member ??= Security::getCurrentUser();
        $stage = self::stage($member);

        $products = Versioned::updateListToAlsoIncludeStage($products, $stage)->filter('ShowInSearch', true);
        $hidden = self::hiddenIds($stage, $member);

        return $hidden ? $products->exclude('ID', $hidden) : $products;
    }

    /**
     * Every product the visitor may find.
     */
    public static function products(?Member $member = null): DataList
    {
        return self::filter(Product::get(), $member);
    }

    /**
     * The stage the visitor searches: Live, or the draft stage when the site is read in draft and the visitor may view
     * draft content (or the draft site is not secured).
     */
    public static function stage(?Member $member = null): string
    {
        if (Versioned::get_stage() !== Versioned::DRAFT) {
            return Versioned::LIVE;
        }
        if (!Versioned::get_draft_site_secured()) {
            return Versioned::DRAFT;
        }
        $permissions = Product::config()->get('non_live_permissions')
            ?: Config::inst()->get(Versioned::class, 'non_live_permissions');

        return $member && Permission::checkMember($member, $permissions) ? Versioned::DRAFT : Versioned::LIVE;
    }

    /**
     * Forget the per-request results and the cached ones (between tests, and when the catalogue is rebuilt).
     */
    public static function reset(): void
    {
        self::$memo = [];
        self::$hasCanViewHooks = null;
        self::cache()->clear();
    }

    /**
     * IDs of the searchable products in $stage that $member may not view.
     *
     * @return array<int, int>
     */
    private static function hiddenIds(string $stage, ?Member $member): array
    {
        if (!self::config()->get('check_can_view')) {
            return [];
        }

        $memoKey = $stage . ':' . (int) $member?->ID;
        if (array_key_exists($memoKey, self::$memo)) {
            return self::$memo[$memoKey];
        }

        $cache = self::cache();
        $key = 'hidden_' . md5((string) json_encode([$stage, (int) $member?->ID, FacetApplier::catalogueVersion()]));
        $hit = $cache->get($key);
        if (is_array($hit)) {
            return self::$memo[$memoKey] = array_map('intval', $hit);
        }

        // In the searched stage, so canView() reads the parent pages from the same stage as the products.
        $ids = Versioned::withVersionedMode(function () use ($stage, $member): array {
            Versioned::set_stage($stage);

            return self::findHiddenIds($stage, $member);
        });

        $ttl = (int) self::config()->get('cache_ttl');
        $cache->set($key, $ids, $ttl > 0 ? $ttl : null);

        return self::$memo[$memoKey] = $ids;
    }

    /**
     * @return array<int, int>
     */
    private static function findHiddenIds(string $stage, ?Member $member): array
    {
        $searchable = Versioned::get_by_stage(Product::class, $stage)->filter('ShowInSearch', true);
        if (self::mayRestrict($stage, $member)) {
            return self::deniedIds($searchable, $member);
        }
        if ($member && Permission::checkMember($member, ['ADMIN', 'SITETREE_VIEW_ALL'])) {
            // canView() lets these see everything, orphaned categories included, when no extension says otherwise.
            return [];
        }

        return self::orphanIds($searchable, $stage);
    }

    /**
     * Whether anything besides an orphaned category can make a product unviewable for $member.
     */
    private static function mayRestrict(string $stage, ?Member $member): bool
    {
        if (self::hasCanViewHooks()) {
            return true;
        }
        if (!SiteConfig::current_site_config()->canViewPages($member)) {
            return true;
        }

        return Versioned::get_by_stage(SiteTree::class, $stage)
            ->filter('CanViewType', [
                InheritedPermissions::LOGGED_IN_USERS,
                InheritedPermissions::ONLY_THESE_USERS,
                InheritedPermissions::ONLY_THESE_MEMBERS,
            ])
            ->exists();
    }

    /**
     * Whether a product class overrides canView() or carries an extension with a canView() that step 1 doesn't cover.
     */
    private static function hasCanViewHooks(): bool
    {
        if (self::$hasCanViewHooks !== null) {
            return self::$hasCanViewHooks;
        }

        $covered = array_map('strval', (array) self::config()->get('covered_can_view_extensions'));
        foreach (ClassInfo::subclassesFor(Product::class) as $class) {
            if (self::overridesCanView($class)) {
                return self::$hasCanViewHooks = true;
            }
            foreach (DataObject::singleton($class)->getExtensionInstances() as $extension) {
                if (method_exists($extension, 'canView') && !self::isCovered($extension, $covered)) {
                    return self::$hasCanViewHooks = true;
                }
            }
        }

        return self::$hasCanViewHooks = false;
    }

    /**
     * @param class-string<Product> $class
     */
    private static function overridesCanView(string $class): bool
    {
        return (new \ReflectionMethod($class, 'canView'))->getDeclaringClass()->getName() !== SiteTree::class;
    }

    /**
     * @param array<int, string> $covered
     */
    private static function isCovered(Extension $extension, array $covered): bool
    {
        foreach ($covered as $class) {
            if ($extension instanceof $class) {
                return true;
            }
        }

        return false;
    }

    /**
     * The searchable products whose canView() says no, asked in chunks so a large catalogue isn't held in memory.
     *
     * @return array<int, int>
     */
    private static function deniedIds(DataList $searchable, ?Member $member): array
    {
        $isAdmin = $member && Permission::checkMember($member, ['ADMIN', 'SITETREE_VIEW_ALL']);
        $ownRule = [];
        $openParents = [];
        $ids = [];
        // The parents are loaded per chunk, not once per product.
        foreach ($searchable->sort('ID')->eagerLoad('Parent')->chunkedFetch(500) as $product) {
            /** @var Product $product */
            $ownRule[$product::class] ??= self::overridesCanView($product::class);
            $parentId = (int) $product->ParentID;
            $inherits = $parentId !== 0 && $product->CanViewType === InheritedPermissions::INHERIT;
            if ($ownRule[$product::class] || !$inherits) {
                $canView = $product->canView($member);
            } else {
                // What SiteTree::canView() does for a page that inherits, with the parent's answer worked out once
                // per parent: otherwise every product asks its whole line of parents again.
                $canView = $product->extendedCan('canView', $member);
                if ($canView === null) {
                    $canView = $isAdmin || (
                        !$product->isOrphaned()
                        && ($openParents[$parentId] ??= $product->Parent()->canView($member))
                    );
                }
            }
            if (!$canView) {
                $ids[] = (int) $product->ID;
            }
        }

        return $ids;
    }

    /**
     * The searchable products in a category that is itself orphaned: a page above it is missing in $stage
     * ({@see SiteTree::isOrphaned()}). A product whose own category is missing can be viewed ({@see
     * Product::isOrphaned()}), so it stays. One query per level of the page tree, no products loaded.
     *
     * @return array<int, int>
     */
    private static function orphanIds(DataList $searchable, string $stage): array
    {
        $parentIds = array_values(array_filter(array_map('intval', $searchable->columnUnique('ParentID'))));
        if (!$parentIds) {
            return [];
        }

        // Walk up the tree level by level: page ID => its parent ID, and the IDs that don't exist in this stage.
        $parentOf = [];
        $missing = [];
        $check = $parentIds;
        while ($check) {
            $pages = Versioned::get_by_stage(SiteTree::class, $stage)->filter('ID', $check);
            $found = [];
            foreach (ListQuery::rows($pages, [
                'ID' => ListQuery::column($pages, 'ID'),
                'ParentID' => ListQuery::column($pages, 'ParentID'),
            ]) as $row) {
                $found[(int) $row['ID']] = (int) $row['ParentID'];
            }
            foreach ($check as $id) {
                if (!array_key_exists($id, $found)) {
                    $missing[$id] = true;
                }
            }
            $parentOf += $found;
            $check = array_values(array_diff(
                array_unique(array_filter($found)),
                array_keys($parentOf),
                array_keys($missing)
            ));
        }

        $broken = array_values(array_filter(
            $parentIds,
            static fn (int $id): bool => !isset($missing[$id]) && self::isBroken($id, $parentOf, $missing)
        ));
        if (!$broken) {
            return [];
        }

        return array_values(array_map('intval', $searchable->filter('ParentID', $broken)->column('ID')));
    }

    /**
     * Whether page $id or a page above it is missing.
     *
     * @param array<int, int> $parentOf
     * @param array<int, bool> $missing
     */
    private static function isBroken(int $id, array $parentOf, array $missing): bool
    {
        $seen = [];
        while ($id !== 0 && !isset($seen[$id])) {
            if (isset($missing[$id]) || !array_key_exists($id, $parentOf)) {
                return true;
            }
            $seen[$id] = true;
            $id = $parentOf[$id];
        }

        return false;
    }

    private static function cache(): CacheInterface
    {
        return Injector::inst()->get(CacheInterface::class . '.silvershopSearchVisibility');
    }
}
