<?php

use App\Support\MetaSettings;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * An Excel import's mode becomes its sub type (excel_import_insert, _update, _upsert), and the
 * columns that match a record to update (json_config.key) its params marked is_label.
 * Down puts both back in json_config.
 */
return new class extends Migration
{
    private const MODES = ['insert' => 'Add rows', 'update' => 'Update rows', 'upsert' => 'Add or update rows'];

    public function up(): void
    {
        $import = DB::table('meta_types')->where('code', 'excel_import')->value('id');
        if (! $import) {
            return;
        }
        foreach (self::MODES as $mode => $name) {
            if (! DB::table('meta_types')->where('code', "excel_import_{$mode}")->exists()) {
                DB::table('meta_types')->insert(['parent_id' => $import, 'code' => "excel_import_{$mode}", 'name' => $name, 'is_active' => true]);
            }
        }
        // Their is_label meant nothing before: only the keys keep it.
        $ids = DB::table('metas')->where('type_id', $import)->pluck('id');
        DB::table('meta_params')->whereIn('main_meta_id', $ids)->update(['is_label' => false]);
        foreach (DB::table('metas')->whereIn('id', $ids)->whereNotNull('json_config')->get(['id', 'json_config']) as $meta) {
            $config = json_decode((string) $meta->json_config, true);
            if (is_array($config) && array_intersect_key($config, ['mode' => 1, 'key' => 1])) {
                MetaSettings::store((int) $meta->id, false);
            }
        }
    }

    public function down(): void
    {
        $import = DB::table('meta_types')->where('code', 'excel_import')->value('id');
        $modes = DB::table('meta_types')->where('parent_id', $import)->pluck('code', 'id');
        foreach (DB::table('metas')->where('type_id', $import)->get(['id', 'json_config', 'sub_meta_type_id']) as $meta) {
            $config = json_decode((string) $meta->json_config, true);
            $config = is_array($config) ? $config : [];
            if ($meta->sub_meta_type_id && isset($modes[$meta->sub_meta_type_id])) {
                $config['mode'] = str_replace('excel_import_', '', $modes[$meta->sub_meta_type_id]);
            }
            $keys = DB::table('meta_params')->where('main_meta_id', $meta->id)->whereNull('parent_id')->where('is_label', true)->orderBy('order_number')->pluck('field_path')->all();
            if ($keys !== []) {
                $config['key'] = $keys;
            }
            DB::table('metas')->where('id', $meta->id)->update(['json_config' => $config === [] ? null : json_encode($config), 'sub_meta_type_id' => null]);
            DB::table('meta_params')->where('main_meta_id', $meta->id)->update(['is_label' => false]);
        }
        DB::table('meta_types')->where('parent_id', $import)->delete();
    }
};
