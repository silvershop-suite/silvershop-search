<?php

namespace SilverShop\Search\Tests;

use SilverStripe\Dev\TestOnly;
use SilverStripe\ORM\Connect\DBConnector;
use SilverStripe\ORM\DB;

/**
 * Counts (and keeps) the queries the database runs while it is installed: it wraps the connection's connector and
 * passes every call through. `QueryCounter::count(fn () => …)` gives the number of queries the callable ran.
 */
class QueryCounter extends DBConnector implements TestOnly
{
    /**
     * @var array<int, string>
     */
    public array $queries = [];

    public function __construct(private DBConnector $inner)
    {
    }

    /**
     * The queries $run makes.
     *
     * @return array<int, string>
     */
    public static function record(callable $run): array
    {
        $database = DB::get_conn();
        $inner = $database->getConnector();
        $counter = new self($inner);
        $database->setConnector($counter);
        try {
            $run();
        } finally {
            $database->setConnector($inner);
        }

        return $counter->queries;
    }

    public static function count(callable $run): int
    {
        return count(self::record($run));
    }

    public function query($sql, $errorLevel = E_USER_ERROR)
    {
        $this->queries[] = (string) $sql;

        return $this->inner->query($sql, $errorLevel);
    }

    public function preparedQuery($sql, $parameters, $errorLevel = E_USER_ERROR)
    {
        $this->queries[] = (string) $sql;

        return $this->inner->preparedQuery($sql, $parameters, $errorLevel);
    }

    public function connect($parameters, $selectDB = false)
    {
        return $this->inner->connect($parameters, $selectDB);
    }

    public function getVersion()
    {
        return $this->inner->getVersion();
    }

    public function escapeString($value)
    {
        return $this->inner->escapeString($value);
    }

    public function quoteString($value)
    {
        return $this->inner->quoteString($value);
    }

    public function selectDatabase($name)
    {
        return $this->inner->selectDatabase($name);
    }

    public function getSelectedDatabase()
    {
        return $this->inner->getSelectedDatabase();
    }

    public function unloadDatabase()
    {
        return $this->inner->unloadDatabase();
    }

    public function getLastError()
    {
        return $this->inner->getLastError();
    }

    public function getGeneratedID($table)
    {
        return $this->inner->getGeneratedID($table);
    }

    public function affectedRows()
    {
        return $this->inner->affectedRows();
    }

    public function isActive()
    {
        return $this->inner->isActive();
    }

    /**
     * Anything a particular connector adds (e.g. SQLite3's parsePreparedParameters()).
     *
     * @param array<int, mixed> $arguments
     */
    public function __call(string $method, array $arguments): mixed
    {
        return $this->inner->$method(...$arguments);
    }
}
