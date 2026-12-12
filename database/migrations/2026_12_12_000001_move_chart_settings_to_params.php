<?php

use App\Models\MetaParam;
use App\Support\MetaSettings;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A chart's values, group by, split and filters become its params (MetaSettings::chartConfig):
 * a value is a param with group_type its aggregate, the group by is_label (x_lookup as ref_meta_id
 * + display_field), the split is_parent and a filter is_criteria with default_value its value.
 * The API keeps showing them inside json_config.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach ($this->charts() as $id) {
            MetaSettings::store((int) $id, false);
        }
    }

    public function down(): void
    {
        foreach ($this->charts() as $id) {
            $params = MetaSettings::chartRoles(MetaParam::query()->where('main_meta_id', $id)->whereNull('parent_id'))->orderBy('order_number')->orderBy('id')->get();
            if ($params->isEmpty()) {
                continue;
            }
            $config = json_decode((string) DB::table('metas')->where('id', $id)->value('json_config'), true) ?: [];
            DB::table('metas')->where('id', $id)->update(['json_config' => json_encode([...$config, ...MetaSettings::chartConfig($params)])]);
            MetaSettings::chartRoles(DB::table('meta_params')->where('main_meta_id', $id)->whereNull('parent_id'))->delete();
        }
    }

    /** @return list<int> */
    private function charts(): array
    {
        $type = DB::table('meta_types')->where('code', 'chart')->value('id');

        return $type ? DB::table('metas')->where('type_id', $type)->orderBy('id')->pluck('id')->all() : [];
    }
};
