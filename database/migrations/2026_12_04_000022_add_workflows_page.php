<?php

use App\Models\Meta;
use App\Models\MetaParam;
use App\Models\MetaType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * User management gets Workflows (/admin/workflows), after Status permissions: each workflow, and
 * its own page under it (/admin/workflows/{id}) with its statuses, who may move into or see each,
 * its moves and its grids. Admins only, like the rest of the app.
 */
return new class extends Migration
{
    /** The menu from Status permissions on, in order: screen code => menu position. */
    private const ORDER = ['screen_status_permissions' => 5, 'screen_workflows' => 6, 'screen_invites' => 7, 'screen_languages' => 8];

    public function up(): void
    {
        $app = Meta::where('code', 'users_app')->first();
        $screenType = MetaType::where('code', 'screen')->value('id');
        if (! $app || ! $screenType) {
            return;
        }

        DB::transaction(function () use ($app, $screenType) {
            $screen = Meta::updateOrCreate(['code' => 'screen_workflows'], [
                'name' => 'Workflows',
                'type_id' => $screenType,
                'description' => 'Workflows, their statuses, moves, grids and who may use them.',
                'json_config' => ['path' => '/admin/workflows'],
                'is_active' => true,
            ]);
            MetaParam::updateOrCreate(['main_meta_id' => $app->id, 'ref_meta_id' => $screen->id], [
                'order_number' => self::ORDER['screen_workflows'],
                'field_path' => 'workflows',
                'param_name' => 'workflows',
                'label_name' => 'Workflows',
                'data_type' => 'string',
                'icon_cls' => 'share',
                'is_show' => true,
            ]);
            $this->reorder($app, self::ORDER);
            $app->update(['description' => 'People, roles, permissions, workflows, invite codes and languages.']);
        });
    }

    public function down(): void
    {
        DB::transaction(function () {
            $app = Meta::where('code', 'users_app')->first();
            $screen = Meta::where('code', 'screen_workflows')->first();
            if ($app && $screen) {
                MetaParam::where('main_meta_id', $app->id)->where('ref_meta_id', $screen->id)->delete();
                $this->reorder($app, ['screen_status_permissions' => 5, 'screen_invites' => 6, 'screen_languages' => 7]);
                $app->update(['description' => 'People, roles, permissions, invite codes and languages.']);
            }
            if ($screen) {
                DB::table('meta_permissions')->where('meta_id', $screen->id)->delete();
                $screen->delete();
            }
        });
    }

    /** @param  array<string, int>  $order  screen code => menu position */
    private function reorder(Meta $app, array $order): void
    {
        foreach (Meta::whereIn('code', array_keys($order))->pluck('id', 'code') as $code => $id) {
            MetaParam::where('main_meta_id', $app->id)->where('ref_meta_id', $id)->update(['order_number' => $order[$code]]);
        }
    }
};
