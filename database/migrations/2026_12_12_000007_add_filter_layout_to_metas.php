<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * metas.filter_layout: where a datagrid's or calendar's filters sit (dropdown, panel, sidebar).
 * A grid's moves from meta_datagrids, a calendar's out of its json_config; the API keeps showing it
 * as json_config.filter_layout.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('metas', function (Blueprint $table) {
            $table->string('filter_layout', 16)->nullable()->after('style');
        });

        foreach (DB::table('meta_datagrids')->whereNotNull('filter_layout')->get(['meta_id', 'filter_layout']) as $row) {
            DB::table('metas')->where('id', $row->meta_id)->update(['filter_layout' => $row->filter_layout]);
        }
        Schema::table('meta_datagrids', function (Blueprint $table) {
            $table->dropColumn('filter_layout');
        });

        // Calendars kept it in json_config (and, in a schema built from scratch, grids still may).
        $types = DB::table('meta_types')->whereIn('code', ['datagrid', 'calendar'])->pluck('id');
        foreach (DB::table('metas')->whereIn('type_id', $types)->where('json_config', 'like', '%filter_layout%')->get(['id', 'json_config']) as $meta) {
            $config = json_decode((string) $meta->json_config, true);
            if (! is_array($config) || ! array_key_exists('filter_layout', $config)) {
                continue;
            }
            $layout = is_string($config['filter_layout']) && $config['filter_layout'] !== '' ? substr($config['filter_layout'], 0, 16) : null;
            unset($config['filter_layout']);
            DB::table('metas')->where('id', $meta->id)->update(['filter_layout' => $layout, 'json_config' => $config === [] ? null : json_encode($config)]);
        }
    }

    public function down(): void
    {
        Schema::table('meta_datagrids', function (Blueprint $table) {
            $table->string('filter_layout', 16)->nullable()->after('group_by');
        });

        $calendar = DB::table('meta_types')->where('code', 'calendar')->value('id');
        foreach (DB::table('metas')->whereNotNull('filter_layout')->get(['id', 'type_id', 'json_config', 'filter_layout']) as $meta) {
            if ((int) $meta->type_id === (int) $calendar) {
                $config = json_decode((string) $meta->json_config, true) ?: [];
                DB::table('metas')->where('id', $meta->id)->update(['json_config' => json_encode([...$config, 'filter_layout' => $meta->filter_layout])]);
            } elseif (DB::table('meta_datagrids')->where('meta_id', $meta->id)->exists()) {
                DB::table('meta_datagrids')->where('meta_id', $meta->id)->update(['filter_layout' => $meta->filter_layout]);
            } else {
                DB::table('meta_datagrids')->insert(['meta_id' => $meta->id, 'filter_layout' => $meta->filter_layout]);
            }
        }

        Schema::table('metas', function (Blueprint $table) {
            $table->dropColumn('filter_layout');
        });
    }
};
