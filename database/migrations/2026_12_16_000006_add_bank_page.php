<?php

use App\Models\Meta;
use App\Models\MetaParam;
use App\Models\MetaType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * User management gets Bank (/admin/bank), after Integrations: statements read from the
 * company's bank integrations and incoming money matched to records (App\Support\Banks). Admins only.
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
            $screen = Meta::updateOrCreate(['code' => 'screen_bank'], [
                'name' => 'Bank',
                'type_id' => $screenType,
                'description' => 'Bank statements read from your banks, and incoming money matched to records.',
                'json_config' => ['path' => '/admin/bank'],
                'is_active' => true,
            ]);
            $last = (int) MetaParam::where('main_meta_id', $app->id)->whereNull('parent_id')->max('order_number');
            MetaParam::updateOrCreate(['main_meta_id' => $app->id, 'ref_meta_id' => $screen->id], [
                'order_number' => $last + 1,
                'field_path' => 'bank',
                'param_name' => 'bank',
                'label_name' => 'Bank',
                'data_type' => 'string',
                'icon_cls' => 'wallet',
                'is_show' => true,
            ]);
        });
    }

    public function down(): void
    {
        DB::transaction(function () {
            $app = Meta::where('code', 'users_app')->first();
            $screen = Meta::where('code', 'screen_bank')->first();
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
