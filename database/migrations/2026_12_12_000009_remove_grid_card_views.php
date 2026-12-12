<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Grids are tables: the card views go. A grid's json_config.view and view_buttons are removed,
 * and meta_params.widget_position (where a column sat on a card). One way: the places are not kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        $type = DB::table('meta_types')->where('code', 'datagrid')->value('id');
        foreach ($type ? DB::table('metas')->where('type_id', $type)->where('json_config', 'like', '%view%')->get(['id', 'json_config']) : [] as $meta) {
            $config = json_decode((string) $meta->json_config, true);
            if (! is_array($config) || ! (array_key_exists('view', $config) || array_key_exists('view_buttons', $config))) {
                continue;
            }
            unset($config['view'], $config['view_buttons']);
            DB::table('metas')->where('id', $meta->id)->update(['json_config' => $config === [] ? null : json_encode($config)]);
        }

        if (Schema::hasColumn('meta_params', 'widget_position')) {
            Schema::table('meta_params', function (Blueprint $table) {
                $table->dropColumn('widget_position');
            });
        }
    }

    public function down(): void
    {
        Schema::table('meta_params', function (Blueprint $table) {
            $table->string('widget_position', 10)->nullable()->after('render_type');
        });
    }
};
