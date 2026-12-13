<?php

namespace App\Support;

use App\Models\User;
use Database\Seeders\WidgetSeeder;
use Illuminate\Support\Facades\DB;

/**
 * The apps every customer starts with (customers.default_apps: Meta studio, User management, Platform
 * management, Website management, Project manager), with the metas they use. They are kept as a metas file
 * (database/schema/default-metas.json, MetaTransfer's format) made from a database that has them, and
 * put into a customer when it is made (Customers::create, app:single-setup) or by
 * customers:default-metas. A meta whose code is already there is left alone unless replacing.
 */
class DefaultMetas
{
    /** The metas file of the default apps, from the current customer's metas. */
    public static function dump(): string
    {
        $ids = DB::table('metas')->whereIn('code', config('customers.default_apps'))->pluck('id')->all();
        $missing = array_diff(config('customers.default_apps'), DB::table('metas')->whereIn('id', $ids)->pluck('code')->all());
        abort_if($missing !== [], 422, 'These default apps are not here: '.implode(', ', $missing).'.');

        $package = MetaTransfer::export($ids, true);
        // Who made or changed them here means nothing in another database: install sets its own.
        array_walk_recursive($package, function (mixed &$value, string|int $key) {
            if (in_array($key, ['created_by', 'updated_by'], true)) {
                $value = null;
            }
        });

        return json_encode($package, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
    }

    /**
     * Puts the default apps into the current customer.
     *
     * @return array{metas: int, warnings: list<string>} metas added (or replaced) and what could not be linked
     */
    public static function install(?User $user = null, bool $replace = false): array
    {
        $file = (string) config('customers.default_metas_file');
        if (! is_file($file)) {
            return ['metas' => 0, 'warnings' => []];
        }
        // The widget library's rows come with the core structure; their settings are metas, made here.
        (new WidgetSeeder)->run();
        $result = MetaTransfer::import(json_decode((string) file_get_contents($file), true), $replace ? 'replace' : 'skip', $user, false, 'Before installing the default apps');

        return [
            'metas' => count(array_filter($result['metas'] ?? [], fn (array $m) => in_array($m['action'] ?? null, ['create', 'replace'], true))),
            'warnings' => $result['warnings'] ?? [],
        ];
    }
}
