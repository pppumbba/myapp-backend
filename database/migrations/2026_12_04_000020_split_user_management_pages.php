<?php

use App\Models\Meta;
use App\Models\MetaParam;
use App\Models\MetaType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * User management's one page (Users & roles at /admin) becomes four, each a screen meta in its
 * menu: People keeps /admin, and Roles (with each role's page under it), Invite codes and
 * Languages get their own addresses. Like the other built-in apps: no permission rows, so admins
 * only. An item someone took out of the menu by hand is made again.
 */
return new class extends Migration
{
    /** In menu order: screen code => [label, path, icon, description]. */
    private const SCREENS = [
        'screen_users' => ['People', '/admin', 'users', 'Everyone in this customer, and their roles.'],
        'screen_roles' => ['Roles', '/admin/roles', 'shield', 'Roles, their features and who has them.'],
        'screen_invites' => ['Invite codes', '/admin/invites', 'mail', 'Codes that let people join with chosen roles.'],
        'screen_languages' => ['Languages', '/admin/languages', 'globe', 'The languages screens can be shown in.'],
    ];

    public function up(): void
    {
        $app = Meta::where('code', 'users_app')->first();
        $screenType = MetaType::where('code', 'screen')->value('id');
        if (! $app || ! $screenType) {
            return;
        }

        DB::transaction(function () use ($app, $screenType) {
            $order = 1;
            foreach (self::SCREENS as $code => [$label, $path, $icon, $about]) {
                $screen = Meta::updateOrCreate(['code' => $code], [
                    'name' => $label,
                    'type_id' => $screenType,
                    'description' => $about,
                    'json_config' => ['path' => $path],
                    'is_active' => true,
                ]);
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
            $app->update(['description' => 'People, roles, invite codes and languages.']);
        });
    }

    public function down(): void
    {
        DB::transaction(function () {
            $app = Meta::where('code', 'users_app')->first();
            $added = Meta::whereIn('code', ['screen_roles', 'screen_invites', 'screen_languages'])->pluck('id');
            if ($app) {
                MetaParam::where('main_meta_id', $app->id)->whereIn('ref_meta_id', $added)->delete();
                $app->update(['description' => 'People, roles and permissions.']);
            }
            DB::table('meta_permissions')->whereIn('meta_id', $added)->delete();
            Meta::whereIn('id', $added)->delete();

            $users = Meta::where('code', 'screen_users')->first();
            $users?->update(['name' => 'Users & roles', 'description' => 'People, roles and what each role may do.']);
            if ($app && $users) {
                MetaParam::where('main_meta_id', $app->id)->where('ref_meta_id', $users->id)->update(['label_name' => 'Users & roles', 'order_number' => 1]);
            }
        });
    }
};
