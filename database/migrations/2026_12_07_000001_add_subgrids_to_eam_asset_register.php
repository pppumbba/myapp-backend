<?php

use App\Models\Meta;
use App\Models\MetaParam;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Each asset's work orders, PM plans and meter readings as subgrids nested in the asset
 * register's rows (their expand arrow). The per-asset grids' hidden asset_id becomes a
 * criterion, so the subgrid's filter[asset_id] reaches it (the workspace keeps using scope).
 * EamDemoSeeder has the same for fresh databases.
 */
return new class extends Migration
{
    /** Subgrid field => [label, the per-asset grid it shows]. */
    private const SUBGRIDS = [
        'work_orders' => ['Work orders', 'eam_asset_work_orders_grid'],
        'pm_plans' => ['PM plans', 'eam_asset_pm_plans_grid'],
        'meter_readings' => ['Meter readings', 'eam_asset_meter_readings_grid'],
    ];

    /** The per-asset grids whose asset_id is a hidden criterion (the seeder's $hiddenAsset). */
    private const ASSET_GRIDS = ['eam_asset_work_orders_grid', 'eam_asset_pm_plans_grid', 'eam_asset_meter_readings_grid', 'eam_asset_transfers_grid'];

    public function up(): void
    {
        $register = Meta::where('code', 'eam_assets_grid')->first();
        if (! $register) {
            return;
        }

        DB::transaction(function () use ($register) {
            MetaParam::whereIn('main_meta_id', Meta::whereIn('code', self::ASSET_GRIDS)->pluck('id'))
                ->where('field_path', 'asset_id')
                ->update(['is_criteria' => true]);

            $order = (int) MetaParam::where('main_meta_id', $register->id)->whereNull('parent_id')->max('order_number');
            foreach (self::SUBGRIDS as $field => [$label, $code]) {
                $grid = Meta::where('code', $code)->first();
                if (! $grid || MetaParam::where('main_meta_id', $register->id)->where('field_path', $field)->exists()) {
                    continue;
                }
                // Through the model, so the MetaConfig cast writes the link into meta_meta_map.
                MetaParam::create([
                    'main_meta_id' => $register->id,
                    'order_number' => ++$order,
                    'field_path' => $field,
                    'param_name' => $field,
                    'label_name' => $label,
                    'data_type' => 'subgrid',
                    'ref_meta_id' => $grid->id,
                    'is_show' => true,
                    'json_config' => ['params' => ['asset_id' => 'id'], 'display' => 'nested'],
                ]);
            }
        });
    }

    public function down(): void
    {
        $register = Meta::where('code', 'eam_assets_grid')->first();
        if ($register) {
            MetaParam::where('main_meta_id', $register->id)->whereIn('field_path', array_keys(self::SUBGRIDS))->delete();
        }
        MetaParam::whereIn('main_meta_id', Meta::whereIn('code', self::ASSET_GRIDS)->pluck('id'))
            ->where('field_path', 'asset_id')
            ->update(['is_criteria' => false]);
    }
};
