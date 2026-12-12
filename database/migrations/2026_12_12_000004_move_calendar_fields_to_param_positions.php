<?php

use App\Support\MetaSettings;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A calendar's start_field, end_field, duration_field, title_field, color_field, legend_field and
 * group_field move from meta_calendars to positions on its params (start, end, duration…), as a
 * gantt's did. Its colours, item label, view and hours stay in meta_calendars.
 */
return new class extends Migration
{
    private const COLUMNS = ['start_field', 'end_field', 'duration_field', 'title_field', 'color_field', 'legend_field', 'group_field'];

    public function up(): void
    {
        // Each calendar's fields: in its meta_calendars row, or (a schema built from scratch, where
        // older migrations ran with this code) still in its json_config.
        $type = DB::table('meta_types')->where('code', 'calendar')->value('id');
        $rows = DB::table('meta_calendars')->get(['meta_id', ...self::COLUMNS])->keyBy('meta_id');
        foreach ($type ? DB::table('metas')->where('type_id', $type)->get(['id', 'json_config']) : [] as $meta) {
            $config = json_decode((string) $meta->json_config, true) ?: [];
            $row = (array) ($rows[$meta->id] ?? []);
            $fields = array_filter(array_intersect_key($row, array_flip(self::COLUMNS)), fn ($v) => $v !== null && $v !== '');
            if ($fields === [] && array_intersect_key($config, MetaSettings::CALENDAR_FIELDS) === []) {
                continue;
            }
            DB::table('metas')->where('id', $meta->id)->update(['json_config' => json_encode([...$config, ...$fields])]);
            MetaSettings::store((int) $meta->id, false);
        }

        Schema::table('meta_calendars', function (Blueprint $table) {
            $table->dropColumn(self::COLUMNS);
        });
    }

    public function down(): void
    {
        Schema::table('meta_calendars', function (Blueprint $table) {
            foreach (self::COLUMNS as $column) {
                $table->string($column, 64)->nullable();
            }
        });

        $keys = array_flip(MetaSettings::CALENDAR_FIELDS);
        foreach (DB::table('meta_calendars')->pluck('meta_id') as $metaId) {
            $positions = DB::table('meta_params')->where('main_meta_id', $metaId)->whereIn('position', array_keys($keys));
            $columns = [];
            foreach ((clone $positions)->get(['position', 'field_path']) as $p) {
                $columns[$keys[$p->position]] = $p->field_path;
            }
            if ($columns !== []) {
                DB::table('meta_calendars')->where('meta_id', $metaId)->update($columns);
            }
            $positions->update(['position' => null]);
        }
    }
};
