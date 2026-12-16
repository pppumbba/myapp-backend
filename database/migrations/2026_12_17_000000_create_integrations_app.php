<?php

use App\Models\Meta;
use App\Models\MetaParam;
use App\Models\MetaType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Integrations becomes an app of its own (integrations_app): Integrations, Bank and Exchange
 * rates move out of User management's menu into it. The screens and their addresses stay the
 * same; only the menu rows (meta_params) change app. No permission rows, so admins only.
 */
return new class extends Migration
{
    /** Screen codes in menu order. */
    private const SCREENS = ['screen_integrations', 'screen_bank', 'screen_exchange_rates'];

    public function up(): void
    {
        $appType = MetaType::where('code', 'app')->value('id');
        $users = Meta::where('code', 'users_app')->first();
        if (! $appType) {
            return;
        }

        DB::transaction(function () use ($appType, $users) {
            $app = Meta::updateOrCreate(['code' => 'integrations_app'], [
                'name' => 'Integrations',
                'type_id' => $appType,
                'description' => 'Outside services, bank statements and exchange rates.',
                'is_active' => true,
            ]);

            $screens = Meta::whereIn('code', self::SCREENS)->pluck('id', 'code');
            $order = 0;
            foreach (self::SCREENS as $code) {
                if (! isset($screens[$code])) {
                    continue;
                }
                $row = MetaParam::whereNull('parent_id')->where('ref_meta_id', $screens[$code])
                    ->when($users, fn ($q) => $q->whereIn('main_meta_id', [$users->id, $app->id]))
                    ->first();
                if ($row) {
                    $row->update(['main_meta_id' => $app->id, 'order_number' => ++$order]);
                }
            }

            $users?->update(['description' => 'People, roles, permissions, workflows, invite codes and languages.']);
        });
    }

    public function down(): void
    {
        DB::transaction(function () {
            $app = Meta::where('code', 'integrations_app')->first();
            $users = Meta::where('code', 'users_app')->first();
            if (! $app) {
                return;
            }
            if ($users) {
                $last = (int) MetaParam::where('main_meta_id', $users->id)->whereNull('parent_id')->max('order_number');
                foreach (MetaParam::where('main_meta_id', $app->id)->orderBy('order_number')->get() as $row) {
                    $row->update(['main_meta_id' => $users->id, 'order_number' => ++$last]);
                }
            }
            DB::table('meta_permissions')->where('meta_id', $app->id)->delete();
            MetaParam::where('main_meta_id', $app->id)->delete();
            $app->delete();
        });
    }
};
