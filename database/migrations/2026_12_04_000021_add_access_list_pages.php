<?php

use App\Models\Meta;
use App\Models\MetaParam;
use App\Models\MetaType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * User management gets its lists across everything: User roles, Meta permissions and Status
 * permissions (AccessListController), between the pages it had. A person's own page lives under
 * People (/admin/users/{id}), as a role's under Roles. Admins only, like the rest of the app.
 */
return new class extends Migration
{
    /** The whole menu, in order: screen code => [label, path, icon, description]. */
    private const MENU = [
        'screen_users' => ['People', '/admin', 'users', 'Everyone in this customer, and their roles.'],
        'screen_user_roles' => ['User roles', '/admin/user-roles', 'link', 'Who has which role.'],
        'screen_roles' => ['Roles', '/admin/roles', 'shield', 'Roles, their features and who has them.'],
        'screen_meta_permissions' => ['Meta permissions', '/admin/meta-permissions', 'grid', 'What each role may do on each meta.'],
        'screen_status_permissions' => ['Status permissions', '/admin/status-permissions', 'zap', 'Which roles may move records into each status, and see them.'],
        'screen_invites' => ['Invite codes', '/admin/invites', 'mail', 'Codes that let people join with chosen roles.'],
        'screen_languages' => ['Languages', '/admin/languages', 'globe', 'The languages screens can be shown in.'],
    ];

    /** The screens this migration adds (the others came before it). */
    private const ADDED = ['screen_user_roles', 'screen_meta_permissions', 'screen_status_permissions'];

    public function up(): void
    {
        $app = Meta::where('code', 'users_app')->first();
        $screenType = MetaType::where('code', 'screen')->value('id');
        if (! $app || ! $screenType) {
            return;
        }

        DB::transaction(function () use ($app, $screenType) {
            $order = 1;
            foreach (self::MENU as $code => [$label, $path, $icon, $about]) {
                $screen = in_array($code, self::ADDED, true)
                    ? Meta::updateOrCreate(['code' => $code], ['name' => $label, 'type_id' => $screenType, 'description' => $about, 'json_config' => ['path' => $path], 'is_active' => true])
                    : Meta::where('code', $code)->first();
                if (! $screen) {
                    continue;
                }
                MetaParam::updateOrCreate(['main_meta_id' => $app->id, 'ref_meta_id' => $screen->id], [
                    'order_number' => $order++,
                    'field_path' => substr($code, 7),
                    'param_name' => substr($code, 7),
                    'label_name' => $label,
                    'data_type' => 'string',
                    'icon_cls' => $icon,
                    'is_show' => true,
                ]);
            }
            $app->update(['description' => 'People, roles, permissions, invite codes and languages.']);
        });
    }

    public function down(): void
    {
        DB::transaction(function () {
            $app = Meta::where('code', 'users_app')->first();
            $added = Meta::whereIn('code', self::ADDED)->pluck('id');
            if ($app) {
                MetaParam::where('main_meta_id', $app->id)->whereIn('ref_meta_id', $added)->delete();
                // The order the menu had before.
                $before = ['screen_users', 'screen_roles', 'screen_invites', 'screen_languages'];
                foreach (Meta::whereIn('code', $before)->pluck('id', 'code') as $code => $id) {
                    MetaParam::where('main_meta_id', $app->id)->where('ref_meta_id', $id)->update(['order_number' => array_search($code, $before, true) + 1]);
                }
                $app->update(['description' => 'People, roles, invite codes and languages.']);
            }
            DB::table('meta_permissions')->whereIn('meta_id', $added)->delete();
            Meta::whereIn('id', $added)->delete();
        });
    }
};
