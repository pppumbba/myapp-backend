<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A gantt's json_config.colors (value → colour) goes: a bar's colour is now its colour field's value
 * itself (red, fe9a00…). One way: the lists are not kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        $type = DB::table('meta_types')->where('code', 'gantt')->value('id');
        foreach ($type ? DB::table('metas')->where('type_id', $type)->whereNotNull('json_config')->get(['id', 'json_config']) : [] as $meta) {
            $config = json_decode((string) $meta->json_config, true);
            if (! is_array($config) || ! array_key_exists('colors', $config)) {
                continue;
            }
            unset($config['colors']);
            DB::table('metas')->where('id', $meta->id)->update(['json_config' => $config === [] ? null : json_encode($config)]);
        }
    }

    public function down(): void
    {
        //
    }
};
