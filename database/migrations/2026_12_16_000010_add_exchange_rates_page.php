<?php

use App\Models\Meta;
use App\Models\MetaParam;
use App\Models\MetaType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * User management gets Exchange rates (/admin/exchange-rates): Mongolbank's daily rates and
 * rates typed by hand (App\Support\ExchangeRates).
 */
return new class extends Migration
{
    public function up(): void
    {
        $app = Meta::where('code', 'users_app')->first();
        $screenType = MetaType::where('code', 'screen')->value('id');
        if (! $app || ! $screenType) {
            return;
        }

        DB::transaction(function () use ($app, $screenType) {
            $screen = Meta::updateOrCreate(['code' => 'screen_exchange_rates'], [
                'name' => 'Exchange rates',
                'type_id' => $screenType,
                'description' => 'Mongolbank exchange rates, read every day, and rates typed by hand.',
                'json_config' => ['path' => '/admin/exchange-rates'],
                'is_active' => true,
            ]);
            $last = (int) MetaParam::where('main_meta_id', $app->id)->whereNull('parent_id')->max('order_number');
            MetaParam::updateOrCreate(['main_meta_id' => $app->id, 'ref_meta_id' => $screen->id], [
                'order_number' => $last + 1,
                'field_path' => 'exchange_rates',
                'param_name' => 'exchange_rates',
                'label_name' => 'Exchange rates',
                'data_type' => 'string',
                'icon_cls' => 'coins',
                'is_show' => true,
            ]);
        });
    }

    public function down(): void
    {
        DB::transaction(function () {
            $app = Meta::where('code', 'users_app')->first();
            $screen = Meta::where('code', 'screen_exchange_rates')->first();
            if ($app && $screen) {
                MetaParam::where('main_meta_id', $app->id)->where('ref_meta_id', $screen->id)->delete();
            }
            if ($screen) {
                DB::table('meta_permissions')->where('meta_id', $screen->id)->delete();
                $screen->delete();
            }
        });
    }
};
