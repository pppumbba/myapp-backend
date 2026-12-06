<?php

use App\Models\Meta;
use App\Models\MetaParam;
use App\Models\MetaPermission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Salon CRM menu, like Appointments (000044):
 * - Setup: the group of five screens becomes one item opening tabs (salon_crm_setup_tabs).
 * - Clients: Clients and Possible duplicates become tabs of one screen (salon_crm_clients_tabs).
 * The menu rows Setup and Clients stay (same links) and open the tabs; the rows they replace go.
 * A role gets to view a tabs screen when it can view any of its grids (each tab still checks its own).
 */
return new class extends Migration
{
    /** Tabs code => [name, description, menu row that opens it, [tab field => [label, grid code]]]. */
    private const TABS = [
        'salon_crm_setup_tabs' => ['Setup', 'Services, stylists, settings and text messages.', 'setup', [
            'services' => ['Services', 'salon_crm_services_grid'],
            'stylists' => ['Stylists', 'salon_crm_stylists_grid'],
            'settings' => ['Settings', 'salon_crm_settings_grid'],
            'reminders_due' => ['Reminders due', 'salon_crm_reminders_due'],
            'texts' => ['Text messages', 'salon_crm_sms_grid'],
        ]],
        'salon_crm_clients_tabs' => ['Clients', 'Every client, and the ones that look like the same person.', 'clients', [
            'clients' => ['Clients', 'salon_crm_clients_grid'],
            'duplicates' => ['Possible duplicates', 'salon_crm_duplicates_grid'],
        ]],
    ];

    public function up(): void
    {
        $app = Meta::where('code', 'salon_crm_app')->first();
        $type = DB::table('meta_types')->where('code', 'tabs')->value('id');
        if (! $app || ! $type) {
            return;
        }

        DB::transaction(function () use ($app, $type) {
            foreach (self::TABS as $code => [$name, $description, $row, $list]) {
                $grids = Meta::whereIn('code', array_column($list, 1))->get()->keyBy('code');
                $menu = MetaParam::where('main_meta_id', $app->id)->whereNull('parent_id')->where('field_path', $row)->first();
                if (! $menu || $grids->isEmpty()) {
                    continue;
                }
                $tabs = Meta::updateOrCreate(['code' => $code], ['name' => $name, 'type_id' => $type, 'description' => $description, 'is_active' => true]);
                MetaParam::where('main_meta_id', $tabs->id)->delete();
                $i = 0;
                foreach ($list as $field => [$label, $grid]) {
                    if (isset($grids[$grid])) {
                        MetaParam::create([
                            'main_meta_id' => $tabs->id, 'order_number' => ++$i, 'field_path' => $field, 'param_name' => $field,
                            'label_name' => $label, 'data_type' => 'string', 'is_show' => true, 'ref_meta_id' => $grids[$grid]->id,
                        ]);
                    }
                }

                // The row opens the tabs; its children (Setup) and the other top rows for these grids go.
                $menu->update(['ref_meta_id' => $tabs->id]);
                MetaParam::where('main_meta_id', $app->id)->where('id', '!=', $menu->id)
                    ->where(fn ($q) => $q->where('parent_id', $menu->id)->orWhere(fn ($q) => $q->whereNull('parent_id')->whereIn('ref_meta_id', $grids->pluck('id'))))
                    ->delete();

                $roles = DB::table('meta_permissions')->whereIn('meta_id', $grids->pluck('id'))->where('can_view', true)->distinct()->pluck('role_id');
                foreach ($roles as $role) {
                    MetaPermission::updateOrCreate(['meta_id' => $tabs->id, 'role_id' => $role], ['can_view' => true, 'can_create' => false, 'can_edit' => false, 'can_delete' => false]);
                }
            }
            $this->renumber($app->id);
        });
    }

    public function down(): void
    {
        $app = Meta::where('code', 'salon_crm_app')->first();
        if (! $app) {
            return;
        }

        DB::transaction(function () use ($app) {
            $add = fn (array $row) => MetaParam::create($row + ['main_meta_id' => $app->id, 'data_type' => 'string', 'is_show' => true]);
            $grid = fn (string $code) => Meta::where('code', $code)->value('id');
            $top = MetaParam::where('main_meta_id', $app->id)->whereNull('parent_id');

            // Setup back to a group of its screens.
            if ($setup = (clone $top)->where('field_path', 'setup')->first()) {
                $setup->update(['ref_meta_id' => null]);
                $i = 0;
                foreach (self::TABS['salon_crm_setup_tabs'][3] as $field => [$label, $code]) {
                    if ($id = $grid($code)) {
                        $add(['parent_id' => $setup->id, 'order_number' => ++$i, 'field_path' => $field, 'param_name' => $field, 'label_name' => $label, 'ref_meta_id' => $id]);
                    }
                }
            }
            // Clients back to the grid, Possible duplicates back as its own row after it.
            if ($clients = (clone $top)->where('field_path', 'clients')->first()) {
                $clients->update(['ref_meta_id' => $grid('salon_crm_clients_grid')]);
                if ($id = $grid('salon_crm_duplicates_grid')) {
                    $add(['order_number' => $clients->order_number, 'field_path' => 'duplicates', 'param_name' => 'duplicates', 'label_name' => 'Possible duplicates', 'ref_meta_id' => $id, 'icon_cls' => 'search']);
                }
            }

            $ids = DB::table('metas')->whereIn('code', array_keys(self::TABS))->pluck('id');
            DB::table('meta_permissions')->whereIn('meta_id', $ids)->delete();
            MetaParam::whereIn('main_meta_id', $ids)->delete();
            Meta::whereIn('id', $ids)->delete();
            $this->renumber($app->id);
        });
    }

    /** Top menu items numbered 1.. in their order, a new row right after the one it shares a number with. */
    private function renumber(int $appId): void
    {
        $items = MetaParam::where('main_meta_id', $appId)->whereNull('parent_id')->orderBy('order_number')->orderBy('id')->get();
        foreach ($items as $i => $item) {
            $item->update(['order_number' => $i + 1]);
        }
    }
};
