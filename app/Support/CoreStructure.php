<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The structure a new customer schema starts from: the core tables of the current schema (not
 * the main ones, not app or demo tables), their triggers, the built-in lookup rows and every
 * migration marked as run. Kept in database/schema/customer-core.sql, because migrate can't build
 * an empty database. Statements are separated by STATEMENT_END lines.
 *
 * MySQL and MariaDB read the structure with SHOW CREATE. PostgreSQL has its own file
 * (customer-core.pgsql.sql), read from its catalog with the schema's name taken out, so it loads into
 * whichever schema the "customer" connection's search_path points at.
 */
class CoreStructure
{
    public const FILE = 'schema/customer-core.sql';

    public const STATEMENT_END = '-- @@';

    /** The main schema's tables (users, logins, customers), for building the single edition's one database from nothing. */
    public const MAIN_FILE = 'schema/main-core.sql';

    /** The core structure file for the driver in use. */
    public static function coreFile(): string
    {
        return (string) config(DbDialect::isPostgres() ? 'customers.core_file_pgsql' : 'customers.core_file');
    }

    /** The main structure file for the driver in use. */
    public static function mainFile(): string
    {
        return (string) config(DbDialect::isPostgres('main') ? 'customers.main_file_pgsql' : 'customers.main_file');
    }

    /**
     * The main schema's structure: its tables (no rows) and its own migrations marked as run. Keys
     * into a customer's tables are left out (users.theme_meta_id → metas), as CustomerAdopt does.
     */
    public static function dumpMain(): string
    {
        $mainMigrations = collect(glob(database_path('migrations/main/*.php')))->map(fn (string $f) => basename($f, '.php'))->sort();
        if (DbDialect::isPostgres('main')) {
            $statements = self::pgStructure('main', array_values(array_intersect(config('customers.main_tables'), self::baseTables('main'))));
            foreach ($mainMigrations as $name) {
                $statements[] = self::migrationRow($name, 'main');
            }

            return implode("\n".self::STATEMENT_END."\n", $statements)."\n";
        }

        $main = DB::connection('main');
        $statements = ['SET FOREIGN_KEY_CHECKS = 0'];
        foreach (config('customers.main_tables') as $table) {
            if (! $main->selectOne('SELECT 1 AS found FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND TABLE_TYPE = ?', [$table, 'BASE TABLE'])) {
                continue;
            }
            $create = array_values((array) $main->selectOne("SHOW CREATE TABLE `{$table}`"))[1];
            $create = preg_replace('/ AUTO_INCREMENT=\d+/', '', $create);
            $create = preg_replace_callback('/,\s*CONSTRAINT `[^`]+` FOREIGN KEY \([^)]*\) REFERENCES `([^`]+)` \([^)]*\)[^,\n]*/', fn (array $m) => in_array($m[1], config('customers.main_tables'), true) ? $m[0] : '', $create);
            $statements[] = $create;
        }
        foreach ($mainMigrations as $name) {
            $statements[] = self::migrationRow($name, 'main');
        }
        $statements[] = 'SET FOREIGN_KEY_CHECKS = 1';

        return implode("\n".self::STATEMENT_END."\n", $statements)."\n";
    }

    /** Runs a structure file's statements on a connection. */
    public static function run(string $connection, string $sql): void
    {
        $db = DB::connection($connection);
        foreach (explode("\n".self::STATEMENT_END."\n", trim($sql)) as $statement) {
            if (trim($statement) !== '') {
                $db->unprepared($statement);
            }
        }
    }

    public static function isCoreTable(string $table): bool
    {
        return ! in_array($table, [...config('customers.main_tables'), ...config('customers.app_tables')], true)
            && ! Str::startsWith($table, config('customers.app_prefixes'));
    }

    public static function dump(): string
    {
        $tables = collect(self::baseTables())->filter(fn (string $table) => self::isCoreTable($table))->sort()->values();

        $postgres = DbDialect::isPostgres();
        $statements = $postgres ? self::pgStructure('customer', $tables->all()) : ['SET FOREIGN_KEY_CHECKS = 0'];

        if (! $postgres) {
            foreach ($tables as $table) {
                $create = array_values((array) DB::selectOne("SHOW CREATE TABLE `{$table}`"))[1];
                $create = preg_replace('/ AUTO_INCREMENT=\d+/', '', $create);
                // Users live in the main schema: no key may point at them.
                $create = preg_replace('/,\s*CONSTRAINT `[^`]+` FOREIGN KEY \([^)]*\) REFERENCES `users` \([^)]*\)[^,\n]*/', '', $create);
                $statements[] = $create;
            }

            // The schema's own functions (config_get…), when they use only core tables; an app's helpers (salon_phone_key) stay with the app.
            foreach (DB::select('SHOW FUNCTION STATUS WHERE Db = DATABASE()') as $function) {
                $sql = (string) ((array) DB::selectOne("SHOW CREATE FUNCTION `{$function->Name}`"))['Create Function'];
                if (self::usesOnly($sql, $tables->all()) && ! Str::startsWith($function->Name, config('customers.app_prefixes'))) {
                    $statements[] = preg_replace('/DEFINER=`[^`]*`@`[^`]*`\s*/', '', $sql);
                }
            }

            foreach (DB::select('SHOW TRIGGERS') as $trigger) {
                // An app's trigger on a core table (salon re-keying on config_user_value) works on that app's tables: not in a new schema.
                if ($tables->contains($trigger->Table) && self::usesOnly((string) $trigger->Statement, $tables->all())) {
                    $create = (array) DB::selectOne("SHOW CREATE TRIGGER `{$trigger->Trigger}`");
                    $statements[] = preg_replace('/DEFINER=`[^`]*`@`[^`]*`\s*/', '', $create['SQL Original Statement']);
                }
            }
        }

        $q = fn (string $name) => DbDialect::quote($name);
        foreach (config('customers.lookup_tables') as $table) {
            $rows = DB::table($table)->when($table === 'languages', fn ($q) => $q->where('is_default', true))
                // A widget made from a template meta belongs to that customer, not to every new one.
                ->when($table === 'widgets', fn ($q) => $q->whereNull('template_meta_id'))->get();
            $columns = self::storedColumns($table);
            foreach ($rows as $row) {
                $values = array_map(fn (string $c) => self::literal($row->{$c}), $columns);
                $statements[] = 'INSERT INTO '.$q($table).' ('.implode(', ', array_map($q, $columns)).') VALUES ('.implode(', ', $values).')';
            }
            // Rows inserted with their own ids don't move PostgreSQL's counter on (MySQL's AUTO_INCREMENT does).
            if ($postgres && $rows->isNotEmpty() && in_array('id', $columns, true)) {
                $statements[] = "SELECT setval(pg_get_serial_sequence('{$table}', 'id'), (SELECT MAX(id) FROM {$q($table)}))";
            }
        }

        foreach (self::migrationNames() as $name) {
            $statements[] = self::migrationRow($name);
        }
        if (! $postgres) {
            $statements[] = 'SET FOREIGN_KEY_CHECKS = 1';
        }

        return implode("\n".self::STATEMENT_END."\n", $statements)."\n";
    }

    /** Builds the core structure in the schema the "customer" connection points at now. */
    public static function load(string $sql): void
    {
        $connection = DB::connection('customer');
        $connection->statement(DbDialect::isPostgres()
            ? 'CREATE TABLE IF NOT EXISTS "migrations" ("id" serial PRIMARY KEY, "migration" varchar(255) NOT NULL, "batch" integer NOT NULL)'
            : 'CREATE TABLE IF NOT EXISTS `migrations` (`id` int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, `migration` varchar(255) NOT NULL, `batch` int NOT NULL)');
        foreach (explode("\n".self::STATEMENT_END."\n", trim($sql)) as $statement) {
            if (trim($statement) !== '') {
                $connection->unprepared($statement);
            }
        }
    }

    /**
     * PostgreSQL: the structure of $tables in the schema $connection points at, read from the
     * catalog (no pg_dump needed): tables with their columns, keys and checks, indexes, foreign keys
     * between these tables only (so none to users, which live in the main schema), and triggers with
     * the functions they call. The schema's name is taken out, so it loads into any schema. One query
     * per kind for all tables: the database may be far away.
     *
     * @param  list<string>  $tables
     * @return list<string>
     */
    private static function pgStructure(string $connection, array $tables): array
    {
        $db = DB::connection($connection);
        $q = fn (string $name) => DbDialect::quote($name, $connection);
        $list = '{'.implode(',', $tables).'}';
        $in = 'c.relnamespace = current_schema()::regnamespace AND c.relname = ANY(?::text[])';

        $columns = collect($db->select("SELECT c.relname AS tbl, a.attname AS name, format_type(a.atttypid, a.atttypmod) AS type, a.attnotnull AS not_null,
                a.attidentity AS identity, a.attgenerated AS generated, pg_get_expr(d.adbin, d.adrelid) AS def
            FROM pg_attribute a JOIN pg_class c ON c.oid = a.attrelid LEFT JOIN pg_attrdef d ON d.adrelid = a.attrelid AND d.adnum = a.attnum
            WHERE {$in} AND c.relkind = 'r' AND a.attnum > 0 AND NOT a.attisdropped ORDER BY c.relname, a.attnum", [$list]))->groupBy('tbl');
        $constraints = $db->select("SELECT c.relname AS tbl, k.conname AS name, k.contype AS kind, pg_get_constraintdef(k.oid) AS def, f.relname AS target
            FROM pg_constraint k JOIN pg_class c ON c.oid = k.conrelid LEFT JOIN pg_class f ON f.oid = k.confrelid
            WHERE {$in} ORDER BY c.relname, k.contype, k.conname", [$list]);
        $indexes = $db->select("SELECT pg_get_indexdef(i.indexrelid) AS def FROM pg_index i JOIN pg_class c ON c.oid = i.indrelid
            WHERE {$in} AND NOT EXISTS (SELECT 1 FROM pg_constraint k WHERE k.conindid = i.indexrelid AND k.conrelid = i.indrelid AND k.contype IN ('p', 'u', 'x'))
            ORDER BY c.relname, i.indexrelid", [$list]);
        $triggers = $db->select("SELECT pg_get_triggerdef(t.oid) AS def, t.tgfoid AS fn_id
            FROM pg_trigger t JOIN pg_class c ON c.oid = t.tgrelid WHERE {$in} AND NOT t.tgisinternal ORDER BY c.relname, t.tgname", [$list]);

        $statements = [];
        foreach ($tables as $table) {
            $lines = [];
            foreach ($columns[$table] ?? [] as $c) {
                $type = $c->type;
                $def = $c->def;
                // A serial column's default is its sequence: serial makes a new one wherever it loads.
                if ($def !== null && str_starts_with($def, 'nextval(') && isset(['integer' => 1, 'bigint' => 1, 'smallint' => 1][$type])) {
                    $type = ['integer' => 'serial', 'bigint' => 'bigserial', 'smallint' => 'smallserial'][$type];
                    $def = null;
                }
                $line = $q($c->name).' '.$type;
                if ($c->generated === 's') {
                    $line .= " GENERATED ALWAYS AS ({$def}) STORED";
                    $def = null;
                }
                if ($c->identity !== '') {
                    $line .= $c->identity === 'a' ? ' GENERATED ALWAYS AS IDENTITY' : ' GENERATED BY DEFAULT AS IDENTITY';
                }
                if ($c->not_null && ! str_contains($type, 'serial')) {
                    $line .= ' NOT NULL';
                }
                if ($def !== null) {
                    $line .= " DEFAULT {$def}";
                }
                $lines[] = $line;
            }
            if ($lines) {
                $statements[] = 'CREATE TABLE '.$q($table)." (\n    ".implode(",\n    ", $lines)."\n)";
            }
        }
        $keys = [];
        foreach ($constraints as $k) {
            if ($k->kind === 'f') {
                if (in_array($k->target, $tables, true)) {
                    $keys[] = 'ALTER TABLE '.$q($k->tbl).' ADD CONSTRAINT '.$q($k->name).' '.$k->def;
                }
            } elseif (in_array($k->kind, ['p', 'u', 'c', 'x'], true)) {
                $statements[] = 'ALTER TABLE '.$q($k->tbl).' ADD CONSTRAINT '.$q($k->name).' '.$k->def;
            }
        }
        array_push($statements, ...array_column($indexes, 'def'), ...$keys);
        // The schema's own functions (config_get…) and those triggers call, when they use only these tables.
        $functions = collect($db->select("SELECT p.oid AS id, p.proname AS name, pg_get_functiondef(p.oid) AS def FROM pg_proc p
            WHERE p.pronamespace = current_schema()::regnamespace AND p.prokind = 'f'
            AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.objid = p.oid AND d.deptype = 'e') ORDER BY p.proname"))
            ->filter(fn (object $f) => self::usesOnly($f->def, $tables, $connection) && ! Str::startsWith($f->name, config('customers.app_prefixes')))->mapWithKeys(fn (object $f) => [$f->id => rtrim($f->def)]);
        array_push($statements, ...$functions->values()->all());
        foreach ($triggers as $t) {
            if ($functions->has($t->fn_id)) {
                $statements[] = $t->def;
            }
        }

        // "cust_x".metas, cust_x.metas_id_seq, 'cust_x.metas_id_seq'::regclass → unqualified.
        $schema = preg_quote(DbDialect::schemaOf($connection), '/');

        return array_map(fn (string $sql) => preg_replace('/(?<![\w"])("?'.$schema.'"?)\./', '', $sql), $statements);
    }

    /**
     * Whether the tables $sql reads or writes are all among $tables. Only names of tables in the
     * schema count, so variables (SELECT … INTO v) and NEW/OLD don't.
     *
     * @param  list<string>  $tables
     */
    private static function usesOnly(string $sql, array $tables, string $connection = 'customer'): bool
    {
        $known = self::baseTables($connection);
        preg_match_all('/\b(?:UPDATE|INTO|FROM|JOIN)\s+[`"]?(\w+)[`"]?/i', $sql, $used);

        return collect($used[1])->intersect($known)->every(fn (string $t) => in_array($t, $tables, true));
    }

    /** @return list<string> the base tables (not views) of the schema $connection points at */
    private static function baseTables(string $connection = 'customer'): array
    {
        if (DbDialect::isPostgres($connection)) {
            return collect(DB::connection($connection)->select("SELECT table_name FROM information_schema.tables WHERE table_schema = current_schema() AND table_type = 'BASE TABLE'"))
                ->pluck('table_name')->all();
        }

        return collect(DB::connection($connection)->select("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'"))
            ->map(fn (object $row) => array_values((array) $row)[0])->all();
    }

    /** @return list<string> the columns that take values (generated ones don't) */
    private static function storedColumns(string $table): array
    {
        if (DbDialect::isPostgres()) {
            return collect(DB::select("SELECT column_name FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ? AND is_generated = 'NEVER' ORDER BY ordinal_position", [$table]))
                ->pluck('column_name')->all();
        }

        return collect(DB::select('SELECT COLUMN_NAME, EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION', [$table]))
            ->reject(fn (object $c) => str_contains(strtoupper((string) $c->EXTRA), 'GENERATED'))
            ->pluck('COLUMN_NAME')->all();
    }

    /** A value as SQL: NULL, true/false for PostgreSQL's booleans, else a quoted string. */
    private static function literal(mixed $value): string
    {
        return match (true) {
            $value === null => 'NULL',
            is_bool($value) => $value ? 'true' : 'false',
            default => DB::getPdo()->quote((string) $value),
        };
    }

    private static function migrationRow(string $name, string $connection = 'customer'): string
    {
        $q = fn (string $n) => DbDialect::quote($n, $connection);

        return 'INSERT INTO '.$q('migrations').' ('.$q('migration').', '.$q('batch').") VALUES ('{$name}', 1)";
    }

    /** @return list<string> */
    private static function migrationNames(): array
    {
        return collect(glob(database_path('migrations/*.php')))->map(fn (string $f) => basename($f, '.php'))->sort()->values()->all();
    }
}
