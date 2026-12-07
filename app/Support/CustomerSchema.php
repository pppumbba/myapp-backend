<?php

namespace App\Support;

use App\Models\Customer;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * The customer a request (or job, or command) works in. use() points the "customer" connection at
 * that customer's schema, gives the cache a per-customer prefix and files a per-customer folder,
 * so nothing of one customer is read under another. On SQLite (tests) both connections are one database and only the rest
 * switches. On PostgreSQL a customer is a schema in the one database: its search_path switches.
 */
class CustomerSchema
{
    private static ?Customer $current = null;

    private static ?string $baseCachePrefix = null;

    private static ?string $baseDatabase = null;

    public static function use(Customer $customer): void
    {
        if (self::$current && self::$current->id === $customer->id && self::$current->schema_name === $customer->schema_name) {
            return;
        }
        self::$baseCachePrefix ??= (string) config('cache.prefix');
        // The database on MySQL, the search_path on PostgreSQL (DbDialect::schemaKey).
        $key = 'database.connections.customer.'.DbDialect::schemaKey();
        self::$baseDatabase ??= (string) config($key);

        if (config('database.connections.customer.driver') !== 'sqlite' && config($key) !== $customer->schema_name) {
            config([$key => $customer->schema_name]);
            DB::purge('customer');
        }

        config(['cache.prefix' => self::$baseCachePrefix.'c'.$customer->id.'_']);
        Cache::forgetDriver(array_keys(config('cache.stores')));

        // Files: the first customer keeps the root it always had, the others a folder of their own,
        // on the server's disk or in the R2 bucket (where folders are always separated by /).
        $root = self::filesBase();
        if ($customer->code !== config('customers.first_code')) {
            $folder = $customer->files_folder ?? 'customers/'.$customer->id;
            $root .= self::isLocalDisk()
                ? DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $folder)
                : '/'.str_replace('\\', '/', $folder);
        }
        config(['filesystems.disks.local.root' => $root]);
        Storage::forgetDisk('local');

        self::$current = $customer;
    }

    public static function current(): ?Customer
    {
        return self::$current;
    }

    /** Runs $work inside $customer, then goes back to the customer before (also when it throws). */
    public static function run(Customer $customer, Closure $work): mixed
    {
        $before = self::$current;
        self::use($customer);
        try {
            return $work();
        } finally {
            $before ? self::use($before) : self::forget();
        }
    }

    /** No customer: the connection, cache and files go back to where they were before any. */
    public static function forget(): void
    {
        $key = 'database.connections.customer.'.DbDialect::schemaKey();
        if (self::$baseDatabase !== null && config($key) !== self::$baseDatabase) {
            config([$key => self::$baseDatabase]);
            DB::purge('customer');
        }
        if (self::$baseCachePrefix !== null) {
            config(['cache.prefix' => self::$baseCachePrefix]);
            Cache::forgetDriver(array_keys(config('cache.stores')));
        }
        config(['filesystems.disks.local.root' => self::filesBase()]);
        Storage::forgetDisk('local');
        self::$current = null;
    }

    /** Where the files disk starts: storage/app/private on the server, the private folder in R2. */
    private static function filesBase(): string
    {
        return (string) config('filesystems.disks.local.customer_base', storage_path('app/private'));
    }

    private static function isLocalDisk(): bool
    {
        return config('filesystems.disks.local.driver') === 'local';
    }
}
