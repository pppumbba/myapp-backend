<?php

use App\Models\Meta;
use App\Models\MetaParam;
use App\Models\MetaPermission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Salon CRM: Today, To confirm and every appointment become tabs of one "Appointments" screen
 * (salon_crm_appointments_tabs). In the app menu the Appointments item now opens the tabs (same
 * menu row, so its link stays), and the Today and To confirm items go. Salon staff can view it.
 */
return new class extends Migration
{
    private const TABS = 'salon_crm_appointments_tabs';

    /** Tab field => [label, grid code]; the menu items that went, with their icons, for down(). */
    private const LIST = [
        'today' => ['Today', 'salon_crm_today_grid', 'calendar'],
        'to_confirm' => ['To confirm', 'salon_crm_to_confirm_grid', 'clock'],
        'all' => ['All appointments', 'salon_crm_appointments_grid', null],
    ];

    public function up(): void
    {
        $app = Meta::where('code', 'salon_crm_app')->first();
        $type = DB::table('meta_types')->where('code', 'tabs')->value('id');
        $grids = Meta::whereIn('code', array_column(self::LIST, 1))->get()->keyBy('code');
        if (! $app || ! $type || $grids->count() !== count(self::LIST)) {
            return;
        }

        DB::transaction(function () use ($app, $type, $grids) {
            $tabs = Meta::updateOrCreate(['code' => self::TABS], [
                'name' => 'Appointments',
                'type_id' => $type,
                'description' => "Today's appointments, the requests to confirm, and every appointment.",
                'is_active' => true,
            ]);
            MetaParam::where('main_meta_id', $tabs->id)->delete();
            $i = 0;
            foreach (self::LIST as $field => [$label, $grid]) {
                MetaParam::create([
                    'main_meta_id' => $tabs->id, 'order_number' => ++$i, 'field_path' => $field, 'param_name' => $field,
                    'label_name' => $label, 'data_type' => 'string', 'is_show' => true, 'ref_meta_id' => $grids[$grid]->id,
                ]);
            }

            // The menu: Appointments opens the tabs, where Today was; Today and To confirm go.
            $menu = MetaParam::where('main_meta_id', $app->id)->whereNull('parent_id');
            (clone $menu)->whereIn('field_path', ['today', 'to_confirm'])->delete();
            (clone $menu)->where('field_path', 'appointments')->update(['ref_meta_id' => $tabs->id]);
            $this->reorder($app->id, ['new_booking', 'appointments', 'calendar']);

            $role = DB::table('roles')->where('code', 'salon_staff')->value('id');
            if ($role) {
                MetaPermission::updateOrCreate(['meta_id' => $tabs->id, 'role_id' => $role], [
                    'can_view' => true, 'can_create' => false, 'can_edit' => false, 'can_delete' => false,
                ]);
            }
        });
    }

    public function down(): void
    {
        $app = Meta::where('code', 'salon_crm_app')->first();
        $tabs = Meta::where('code', self::TABS)->first();
        if (! $app || ! $tabs) {
            return;
        }
        $grids = Meta::whereIn('code', array_column(self::LIST, 1))->pluck('id', 'code');

        DB::transaction(function () use ($app, $tabs, $grids) {
            $menu = MetaParam::where('main_meta_id', $app->id)->whereNull('parent_id');
            (clone $menu)->where('field_path', 'appointments')->update(['ref_meta_id' => $grids['salon_crm_appointments_grid'] ?? null]);
            foreach (['today', 'to_confirm'] as $field) {
                [$label, $grid, $icon] = self::LIST[$field];
                if (! (clone $menu)->where('field_path', $field)->exists() && isset($grids[$grid])) {
                    MetaParam::create([
                        'main_meta_id' => $app->id, 'order_number' => 99, 'field_path' => $field, 'param_name' => $field,
                        'label_name' => $label, 'data_type' => 'string', 'is_show' => true, 'ref_meta_id' => $grids[$grid], 'icon_cls' => $icon,
                    ]);
                }
            }
            $this->reorder($app->id, ['new_booking', 'today', 'to_confirm', 'calendar', 'appointments']);

            DB::table('meta_permissions')->where('meta_id', $tabs->id)->delete();
            MetaParam::where('main_meta_id', $tabs->id)->delete();
            $tabs->delete();
        });
    }

    /** Top menu items numbered with `first` in that order, then the rest as they were. */
    private function reorder(int $appId, array $first): void
    {
        $items = MetaParam::where('main_meta_id', $appId)->whereNull('parent_id')->orderBy('order_number')->orderBy('id')->get()
            ->sortBy(fn ($p) => [($at = array_search($p->field_path, $first, true)) === false ? count($first) : $at, $p->order_number])->values();
        foreach ($items as $i => $item) {
            $item->update(['order_number' => $i + 1]);
        }
    }
};
