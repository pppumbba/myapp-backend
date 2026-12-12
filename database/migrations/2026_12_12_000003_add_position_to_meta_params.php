<?php

use App\Support\MetaSettings;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * meta_params.position: what a field is to its meta, one field each. A gantt's start_field,
 * end_field, title_field, group_field, detail_field, color_field and progress_field move there
 * (start, end, title…); the API keeps showing them inside json_config.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('meta_params', function (Blueprint $table) {
            $table->string('position', 20)->nullable()->after('widget_position');
        });

        foreach ($this->gantts() as $id) {
            MetaSettings::store((int) $id, false);
        }
    }

    public function down(): void
    {
        $keys = array_flip(MetaSettings::GANTT_FIELDS);
        foreach ($this->gantts() as $id) {
            $config = json_decode((string) DB::table('metas')->where('id', $id)->value('json_config'), true) ?: [];
            foreach (DB::table('meta_params')->where('main_meta_id', $id)->whereNotNull('position')->get(['position', 'field_path']) as $p) {
                if (isset($keys[$p->position])) {
                    $config[$keys[$p->position]] = $p->field_path;
                }
            }
            DB::table('metas')->where('id', $id)->update(['json_config' => $config === [] ? null : json_encode($config)]);
        }

        Schema::table('meta_params', function (Blueprint $table) {
            $table->dropColumn('position');
        });
    }

    /** @return list<int> */
    private function gantts(): array
    {
        $type = DB::table('meta_types')->where('code', 'gantt')->value('id');

        return $type ? DB::table('metas')->where('type_id', $type)->orderBy('id')->pluck('id')->all() : [];
    }
};
