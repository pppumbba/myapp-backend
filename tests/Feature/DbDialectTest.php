<?php

namespace Tests\Feature;

use App\Support\CoreStructure;
use App\Support\DbDialect;
use Tests\TestCase;

class DbDialectTest extends TestCase
{
    private function usePostgresConfig(): void
    {
        config([
            'database.connections.customer' => ['driver' => 'pgsql', 'search_path' => 'cust_a', 'database' => 'app'],
            'database.connections.main' => ['driver' => 'pgsql', 'search_path' => 'public', 'database' => 'app'],
        ]);
    }

    public function test_postgres_names_a_customer_by_its_search_path_and_searches_ignoring_case(): void
    {
        $this->usePostgresConfig();

        $this->assertTrue(DbDialect::isPostgres());
        $this->assertTrue(DbDialect::hasSchemas());
        $this->assertSame('search_path', DbDialect::schemaKey());
        $this->assertSame('cust_a', DbDialect::schemaOf());
        $this->assertSame('public', DbDialect::schemaOf('main'));
        $this->assertSame('ilike', DbDialect::like());
        $this->assertSame(config('customers.core_file_pgsql'), CoreStructure::coreFile());
        $this->assertSame(config('customers.main_file_pgsql'), CoreStructure::mainFile());
    }

    public function test_mysql_names_a_customer_by_its_database_and_keeps_its_own_files(): void
    {
        config([
            'database.connections.customer' => ['driver' => 'mysql', 'database' => 'cust_b'],
            'database.connections.main' => ['driver' => 'mysql', 'database' => 'main_db'],
        ]);

        $this->assertTrue(DbDialect::isMysql());
        $this->assertSame('database', DbDialect::schemaKey());
        $this->assertSame('cust_b', DbDialect::schemaOf());
        $this->assertSame('like', DbDialect::like());
        $this->assertSame(config('customers.core_file'), CoreStructure::coreFile());
    }

    public function test_sqlite_has_no_schemas_of_its_own(): void
    {
        $this->assertFalse(DbDialect::hasSchemas());
        $this->assertSame('like', DbDialect::like());
    }
}
