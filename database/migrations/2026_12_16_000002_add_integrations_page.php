<?php

use App\Models\Meta;
use App\Models\MetaParam;
use App\Models\MetaType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * User management gets Integrations (/admin/integrations), after Languages: the company's
 * Telegram, Slack, SMS, email and other outside services (App\Support\Integrations). Admins only.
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
            $screen = Meta::updateOrCreate(['code' => 'screen_integrations'], [
                'name' => 'Integrations',
                'type_id' => $screenType,
                'description' => 'Telegram, Slack, your own SMS and email senders, and other outside services.',
                'json_config' => ['path' => '/admin/integrations'],
                'is_active' => true,
            ]);
            $last = (int) MetaParam::where('main_meta_id', $app->id)->whereNull('parent_id')->max('order_number');
            MetaParam::updateOrCreate(['main_meta_id' => $app->id, 'ref_meta_id' => $screen->id], [
                'order_number' => $last + 1,
                'field_path' => 'integrations',
                'param_name' => 'integrations',
                'label_name' => 'Integrations',
                'data_type' => 'string',
                'icon_cls' => 'link',
                'is_show' => true,
            ]);
        });
    }

    public function down(): void
    {
        DB::transaction(function () {
            $app = Meta::where('code', 'users_app')->first();
            $screen = Meta::where('code', 'screen_integrations')->first();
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
