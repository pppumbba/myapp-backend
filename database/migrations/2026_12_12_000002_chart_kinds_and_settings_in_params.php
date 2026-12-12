<?php

use App\Models\MetaParam;
use App\Support\MetaSettings;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A meta type can have sub types (meta_types.parent_id): a chart's kind (column, bar…) is one,
 * kept in metas.sub_meta_type_id. The rest of a chart's json_config moves to its params: format is
 * each value param's data_type (decimal, money, percent), bucket the group by param's data_type
 * (day … year), sort and limit its default_value and max_value, and date_field a date param with
 * operator "range" (MetaSettings::chartConfig). The API keeps showing them inside json_config.
 */
return new class extends Migration
{
    /** code => name of each chart kind; its code in meta_types is chart_{code}. */
    private const KINDS = [
        'column' => 'Columns', 'bar' => 'Bars', 'line' => 'Line', 'area' => 'Area',
        'pie' => 'Pie', 'donut' => 'Donut', 'kpi' => 'Figure', 'table' => 'Table',
    ];

    public function up(): void
    {
        Schema::table('meta_types', function (Blueprint $table) {
            $table->foreignId('parent_id')->nullable()->after('id')->constrained('meta_types')->cascadeOnDelete();
        });
        Schema::table('metas', function (Blueprint $table) {
            $table->foreignId('sub_meta_type_id')->nullable()->after('type_id')->constrained('meta_types')->nullOnDelete();
        });

        $chart = DB::table('meta_types')->where('code', 'chart')->value('id');
        if ($chart) {
            foreach (self::KINDS as $code => $name) {
                DB::table('meta_types')->insert([
                    'parent_id' => $chart, 'code' => "chart_{$code}", 'name' => $name, 'is_active' => true,
                    'description' => "A chart drawn as {$name}.",
                ]);
            }
            foreach (DB::table('metas')->where('type_id', $chart)->orderBy('id')->pluck('id') as $id) {
                MetaSettings::store((int) $id, false);
            }
        }
    }

    public function down(): void
    {
        $chart = DB::table('meta_types')->where('code', 'chart')->value('id');
        foreach ($chart ? DB::table('metas')->where('type_id', $chart)->orderBy('id')->pluck('id') : [] as $id) {
            // Everything back into json_config, as the step before this one kept it.
            $params = MetaSettings::chartRoles(MetaParam::query()->where('main_meta_id', $id)->whereNull('parent_id'))->orderBy('order_number')->orderBy('id')->get();
            $full = MetaSettings::chartConfig($params);
            $kind = DB::table('metas')->join('meta_types', 'meta_types.id', '=', 'metas.sub_meta_type_id')->where('metas.id', $id)->value('meta_types.code');
            $config = json_decode((string) DB::table('metas')->where('id', $id)->value('json_config'), true) ?: [];
            $config += array_intersect_key(['type' => $kind ? substr($kind, 6) : null] + $full, array_flip(['type', 'format', 'bucket', 'date_field', 'sort', 'limit']));
            DB::table('metas')->where('id', $id)->update(['json_config' => json_encode(array_filter($config, fn ($v) => $v !== null))]);
            // The params as the step before kept them: no date param, plain data types, no sort or limit.
            DB::table('meta_params')->where('main_meta_id', $id)->where('is_criteria', true)->where('data_type', 'date')->where('json_config', 'like', '%"range"%')->delete();
            MetaSettings::chartRoles(DB::table('meta_params')->where('main_meta_id', $id)->whereNull('parent_id'))->whereNotNull('group_type')->update(['data_type' => 'decimal']);
            MetaSettings::chartRoles(DB::table('meta_params')->where('main_meta_id', $id)->whereNull('parent_id'))->where('is_label', true)->update(['data_type' => 'string', 'default_value' => null, 'max_value' => null]);
        }

        Schema::table('metas', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sub_meta_type_id');
        });
        DB::table('meta_types')->whereNotNull('parent_id')->delete();
        Schema::table('meta_types', function (Blueprint $table) {
            $table->dropConstrainedForeignId('parent_id');
        });
    }
};
