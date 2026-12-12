<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A calendar's colour list (value → colour, meta_calendars.colors) goes, as a gantt's did: a
 * record's colour is its colour field's value itself (red, fe9a00…). One way: the lists are not kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('meta_calendars', function (Blueprint $table) {
            $table->dropColumn('colors');
        });

        // A schema built from scratch keeps them in json_config (older migrations run with this code).
        $type = DB::table('meta_types')->where('code', 'calendar')->value('id');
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
        Schema::table('meta_calendars', function (Blueprint $table) {
            $table->json('colors')->nullable()->after('meta_id');
        });
    }
};
