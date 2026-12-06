<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The database's clock. Records hold local wall-clock times (MySQL runs on the business's time
 * zone) while PHP runs on UTC, so "now" for records comes from the database, not from now().
 */
class DbClock
{
    /** The SQL for the database's current time, for use inside a query. */
    public static function sql(): string
    {
        return DB::getDriverName() === 'sqlite' ? "datetime('now')" : 'NOW()';
    }

    /** The database's current time. */
    public static function now(): CarbonImmutable
    {
        return CarbonImmutable::parse((string) DB::selectOne('SELECT '.self::sql().' AS now')->now);
    }
}
