<?php

declare(strict_types=1);

namespace SilverShop\Search\Query;

use SilverStripe\ORM\Connect\Query;
use SilverStripe\ORM\DataList;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\Versioned\Versioned;

/**
 * A product list's own query (its filters, joins and stage) reused for grouped counts: the IDs as a subquery
 * (`"ProductID" IN (…)`), or a few columns as plain rows. Lets the facets count over a result set in a fixed number of
 * queries, without loading a record per product. Versioned's stage tables are applied, because the query is the
 * list's finalised one.
 *
 * @internal used by the facets and {@see \SilverShop\Search\Backend\SearchVisibility}; not a public API
 */
final class ListQuery
{
    /**
     * The list's query selecting only the given columns, as SQL with its parameters. The order is dropped: callers
     * count or collect, and DISTINCT with an ORDER BY on a column that isn't selected is invalid on MySQL.
     *
     * @param array<string, string> $select alias => SQL expression
     * @param bool $distinct one row per distinct selection, also when the list itself isn't DISTINCT (a join can give a
     *                       record more than one row)
     * @return array{0: string, 1: array<int, mixed>}
     */
    public static function sql(DataList $list, array $select, bool $distinct = false): array
    {
        $query = $list->dataQuery()->query();
        $query->setSelect($select);
        $query->setOrderBy([]);
        if ($distinct) {
            $query->setDistinct(true);
        }
        $parameters = [];
        $sql = $query->sql($parameters);

        return [$sql, $parameters];
    }

    /**
     * The rows of the list with only the given columns: one query, no records loaded.
     *
     * @param array<string, string> $select alias => SQL expression
     */
    public static function rows(DataList $list, array $select): Query
    {
        [$sql, $parameters] = self::sql($list, $select);

        return DB::prepared_query($sql, $parameters);
    }

    /**
     * The IDs of the list's records as a subquery: SQL and parameters for `"X" IN (…)`.
     *
     * @return array{0: string, 1: array<int, mixed>}
     */
    public static function ids(DataList $list): array
    {
        return self::sql($list, ['ID' => self::column($list, 'ID')]);
    }

    /**
     * The Versioned stage the list reads (`Stage` or `Live`), or null when it isn't read by stage (not versioned, or
     * an archive date).
     */
    public static function stage(DataList $list): ?string
    {
        $query = $list->dataQuery();
        if ($query->getQueryParam('Versioned.mode') !== 'stage') {
            return null;
        }
        $stage = $query->getQueryParam('Versioned.stage');

        return is_string($stage) && $stage !== '' ? $stage : null;
    }

    /**
     * Whether records of $class are kept in a draft and a published stage (Versioned with stages), so a list of them
     * can be read by stage.
     *
     * @param class-string<DataObject> $class
     */
    public static function isStaged(string $class): bool
    {
        $record = DataObject::singleton($class);

        return $record->hasExtension(Versioned::class) && $record->hasStages();
    }

    /**
     * A field of the list's class qualified with its table, e.g. `"SilverShop_Product"."BasePrice"`. The stage suffix
     * (`_Live`) is added by the list's query itself.
     */
    public static function column(DataList $list, string $field): string
    {
        $schema = DataObject::getSchema();
        $table = $field === 'ID'
            ? $schema->baseDataTable($list->dataClass())
            : ($schema->tableForField($list->dataClass(), $field) ?? $schema->baseDataTable($list->dataClass()));

        return '"' . $table . '"."' . $field . '"';
    }
}
