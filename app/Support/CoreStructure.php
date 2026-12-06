<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The structure a new customer schema starts from: the core tables of the current schema (not
 * the main ones, not app or demo tables), their triggers, the built-in lookup rows and every
 * migration marked as run. Kept in database/schema/customer-core.sql, because migrate can't build
 * an empty database. Statements are separated by STATEMENT_END lines. MySQL and MariaDB only.
 */
class CoreStructure
{
    public const FILE = 'schema/customer-core.sql';

    public const STATEMENT_END = '-- @@';

    /** The main schema's tables (users, logins, customers), for building the single edition's one database from nothing. */
    public const MAIN_FILE = 'schema/main-core.sql';

    /**
     * The main schema's structure: its tables (no rows) and its own migrations marked as run. Keys
     * into a customer's tables are left out (users.theme_meta_id → metas), as CustomerAdopt does.
     */
    public static function dumpMain(): string
    {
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
        foreach (collect(glob(database_path('migrations/main/*.php')))->map(fn (string $f) => basename($f, '.php'))->sort() as $name) {
            $statements[] = "INSERT INTO `migrations` (`migration`, `batch`) VALUES ('{$name}', 1)";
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
        $tables = collect(DB::select("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'"))
            ->map(fn (object $row) => array_values((array) $row)[0])
            ->filter(fn (string $table) => self::isCoreTable($table))
            ->sort()->values();

        $statements = ['SET FOREIGN_KEY_CHECKS = 0'];
        foreach ($tables as $table) {
            $create = array_values((array) DB::selectOne("SHOW CREATE TABLE `{$table}`"))[1];
            $create = preg_replace('/ AUTO_INCREMENT=\d+/', '', $create);
            // Users live in the main schema: no key may point at them.
            $create = preg_replace('/,\s*CONSTRAINT `[^`]+` FOREIGN KEY \([^)]*\) REFERENCES `users` \([^)]*\)[^,\n]*/', '', $create);
            $statements[] = $create;
        }

        foreach (DB::select('SHOW TRIGGERS') as $trigger) {
            if ($tables->contains($trigger->Table)) {
                $create = (array) DB::selectOne("SHOW CREATE TRIGGER `{$trigger->Trigger}`");
                $sql = preg_replace('/DEFINER=`[^`]*`@`[^`]*`\s*/', '', $create['SQL Original Statement']);
                // An app's trigger on a core table (salon re-keying on config_user_value) works on that app's tables: not in a new schema.
                preg_match_all('/\b(?:UPDATE|INTO|FROM|JOIN)\s+`?(\w+)`?/i', (string) $trigger->Statement, $used);
                if (collect($used[1])->every(fn (string $t) => $tables->contains($t) || in_array(strtoupper($t), ['NEW', 'OLD'], true))) {
                    $statements[] = $sql;
                }
            }
        }

        foreach (config('customers.lookup_tables') as $table) {
            $rows = DB::table($table)->when($table === 'languages', fn ($q) => $q->where('is_default', true))
                // A widget made from a template meta belongs to that customer, not to every new one.
                ->when($table === 'widgets', fn ($q) => $q->whereNull('template_meta_id'))->get();
            $columns = self::storedColumns($table);
            foreach ($rows as $row) {
                $values = array_map(fn (string $c) => $row->{$c} === null ? 'NULL' : DB::getPdo()->quote((string) $row->{$c}), $columns);
                $statements[] = "INSERT INTO `{$table}` (`".implode('`, `', $columns).'`) VALUES ('.implode(', ', $values).')';
            }
        }

        foreach (self::migrationNames() as $name) {
            $statements[] = "INSERT INTO `migrations` (`migration`, `batch`) VALUES ('{$name}', 1)";
        }
        $statements[] = 'SET FOREIGN_KEY_CHECKS = 1';

        return implode("\n".self::STATEMENT_END."\n", $statements)."\n";
    }

    /** Builds the core structure in the schema the "customer" connection points at now. */
    public static function load(string $sql): void
    {
        $connection = DB::connection('customer');
        $connection->statement('CREATE TABLE IF NOT EXISTS `migrations` (`id` int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, `migration` varchar(255) NOT NULL, `batch` int NOT NULL)');
        foreach (explode("\n".self::STATEMENT_END."\n", trim($sql)) as $statement) {
            if (trim($statement) !== '') {
                $connection->unprepared($statement);
            }
        }
    }

    /** @return list<string> the columns that take values (generated ones don't) */
    private static function storedColumns(string $table): array
    {
        return collect(DB::select('SELECT COLUMN_NAME, EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION', [$table]))
            ->reject(fn (object $c) => str_contains(strtoupper((string) $c->EXTRA), 'GENERATED'))
            ->pluck('COLUMN_NAME')->all();
    }

    /** @return list<string> */
    private static function migrationNames(): array
    {
        return collect(glob(database_path('migrations/*.php')))->map(fn (string $f) => basename($f, '.php'))->sort()->values()->all();
    }
}
