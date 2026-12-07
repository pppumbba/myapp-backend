<?php

namespace App\Support;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Where MySQL (and MariaDB) and PostgreSQL differ. A customer is a database of its own on MySQL
 * and a schema inside the one database on PostgreSQL; SQLite (tests) keeps everything in one file.
 */
class DbDialect
{
    /** Whether $connection (the customer's by default) runs on PostgreSQL. */
    public static function isPostgres(string $connection = 'customer'): bool
    {
        return config("database.connections.{$connection}.driver") === 'pgsql';
    }

    /** Whether $connection runs on MySQL or MariaDB. */
    public static function isMysql(string $connection = 'customer'): bool
    {
        return in_array(config("database.connections.{$connection}.driver"), ['mysql', 'mariadb'], true);
    }

    /** Whether customers get schemas of their own (MySQL databases, PostgreSQL schemas); SQLite keeps one. */
    public static function hasSchemas(): bool
    {
        return self::isMysql() || self::isPostgres();
    }

    /** The connection setting that names a customer's schema: a database on MySQL, the search_path on PostgreSQL. */
    public static function schemaKey(string $connection = 'customer'): string
    {
        return self::isPostgres($connection) ? 'search_path' : 'database';
    }

    /** The schema $connection points at now. */
    public static function schemaOf(string $connection = 'customer'): string
    {
        return (string) config("database.connections.{$connection}.".self::schemaKey($connection));
    }

    /**
     * The operator for "contains" searches that ignore case, as MySQL's LIKE does with its default
     * collation; PostgreSQL's LIKE tells cases apart, so it is ILIKE there.
     */
    public static function like(string $connection = 'customer'): string
    {
        return self::isPostgres($connection) ? 'ilike' : 'like';
    }

    /**
     * A trigger's own refusal, in the words it was given for people: SQLSTATE 45000, raised by
     * SIGNAL on MySQL and RAISE EXCEPTION … USING ERRCODE = '45000' on PostgreSQL, which puts
     * "ERROR:  " before the text and a CONTEXT line after it. Null for any other failure.
     */
    public static function refusal(QueryException $e): ?string
    {
        if (($e->errorInfo[0] ?? null) !== '45000') {
            return null;
        }
        $message = preg_replace('/^ERROR:\s+/', '', (string) ($e->errorInfo[2] ?? ''));

        return trim(preg_split('/\R(?:CONTEXT|DETAIL|HINT):/', $message)[0]);
    }

    /** $name quoted as a table, column or schema name for $connection (`a` on MySQL, "a" on PostgreSQL). */
    public static function quote(string $name, string $connection = 'customer'): string
    {
        return DB::connection($connection)->getQueryGrammar()->wrap($name);
    }
}
