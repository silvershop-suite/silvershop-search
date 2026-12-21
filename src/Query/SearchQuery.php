<?php

declare(strict_types=1);

namespace SilverShop\Search\Query;

use SilverStripe\Control\HTTPRequest;

/**
 * Immutable description of one search request: free-text terms, selected facet values, sort and paging. Backends
 * consume it; the facet framework reads selected values from it. Facet values use OR-within / AND-across semantics
 * (several values for one facet widen that facet; different facets narrow together).
 */
class SearchQuery
{
    /**
     * @param array<string, array<int|string>> $filters facet name => selected values
     */
    public function __construct(
        public readonly string $terms = '',
        public readonly array $filters = [],
        public readonly string $sort = '',
        public readonly int $start = 0,
        public readonly int $length = 12,
    ) {
    }

    /**
     * Selected values for one facet (empty when none chosen).
     *
     * @return array<int|string>
     */
    public function selected(string $facet): array
    {
        return array_values((array) ($this->filters[$facet] ?? []));
    }

    public function hasTerms(): bool
    {
        return trim($this->terms) !== '';
    }

    /**
     * Build a query from request vars: `q` (terms), `sort`, `start` (paging), and the selected values per facet name.
     * A facet's values may arrive as one comma-separated var (`?brand=5,8`, the form the facet links use) or as a list
     * (`?brand[]=5&brand[]=8`, what a plain HTML form with checkboxes sends); both, and a mix, give the same selection.
     *
     * @param array<int, string> $facetNames the registered facet names to read values for
     */
    public static function fromRequest(HTTPRequest $request, array $facetNames, int $length = 12): self
    {
        $filters = [];
        foreach ($facetNames as $name) {
            $values = self::values($request->getVar($name));
            if ($values) {
                $filters[$name] = $values;
            }
        }

        return new self(
            self::scalar($request->getVar('q')),
            $filters,
            self::scalar($request->getVar('sort')),
            max(0, (int) self::scalar($request->getVar('start'))),
            $length
        );
    }

    /**
     * One facet's selected values from a request var: a comma-separated string, a list of strings (each may itself be
     * comma-separated) or nothing. Trimmed, without empties and duplicates, in the order given.
     *
     * @return array<int, string>
     */
    public static function values(mixed $raw): array
    {
        $parts = [];
        if (is_array($raw)) {
            array_walk_recursive($raw, static function (mixed $value) use (&$parts): void {
                if (is_scalar($value)) {
                    $parts[] = (string) $value;
                }
            });
        } elseif (is_scalar($raw)) {
            $parts[] = (string) $raw;
        }

        $values = [];
        foreach ($parts as $part) {
            foreach (explode(',', $part) as $value) {
                $value = trim($value);
                if ($value !== '' && !in_array($value, $values, true)) {
                    $values[] = $value;
                }
            }
        }

        return $values;
    }

    /**
     * A single-value var as a string; a list sent for it (`?q[]=x`) counts as not given.
     */
    private static function scalar(mixed $raw): string
    {
        return is_scalar($raw) ? (string) $raw : '';
    }
}
