<?php

use App\Models\Meta;
use App\Models\MetaAction;
use App\Models\MetaParam;
use App\Models\MetaPermission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Setup for the salon CRM (tables: 2026_12_04_000028): Services and Stylists grids and forms
 * under a Setup group in the Salon CRM menu. The CRM's service and stylist fields become
 * lookups into them (storing the name, as before); picking a service on an appointment fills
 * in its length and price. Pick lists show only active rows, in their sort order.
 *
 * Admins keep the lists; salon_staff can read them. Idempotent: metas matched by code.
 */
return new class extends Migration
{
    private const STUDIOS = ['Canal Street', 'Hillside', 'Both studios'];

    private const CATEGORIES = ['Cuts', 'Colour', 'Styling', 'Treatments', 'Other'];

    /** @var array<string, int> */
    private array $types = [];

    /** @var array<string, Meta> */
    private array $m = [];

    public function up(): void
    {
        if (! Schema::hasTable('salon_services') || ! Meta::where('code', 'salon_crm_app')->exists()) {
            return;
        }
        $this->types = DB::table('meta_types')->pluck('id', 'code')->all();

        DB::transaction(function () {
            $this->services();
            $this->stylists();
            $this->useLookups();
            $this->menu();
            $this->access();
        });
    }

    public function down(): void
    {
        DB::transaction(function () {
            $codes = ['salon_crm_service_form', 'salon_crm_services_grid', 'salon_crm_services_lookup', 'salon_crm_stylist_form', 'salon_crm_stylists_grid', 'salon_crm_stylists_lookup'];
            $ids = DB::table('metas')->whereIn('code', $codes)->pluck('id');
            DB::table('meta_params')->whereIn('ref_meta_id', $ids)->update(['ref_meta_id' => null, 'is_select' => false, 'render_type' => null, 'display_field' => null, 'value_field' => null]);
            DB::table('meta_actions')->whereIn('grid_meta_id', $ids)->orWhereIn('form_meta_id', $ids)->delete();
            DB::table('meta_permissions')->whereIn('meta_id', $ids)->delete();
            DB::table('meta_params')->whereIn('main_meta_id', $ids)->delete();
            DB::table('metas')->whereIn('id', $ids)->delete();
            $app = DB::table('metas')->where('code', 'salon_crm_app')->value('id');
            $setup = DB::table('meta_params')->where('main_meta_id', $app)->where('field_path', 'setup')->whereNull('parent_id')->value('id');
            if ($setup) {
                DB::table('meta_params')->where('parent_id', $setup)->delete();
                DB::table('meta_params')->where('id', $setup)->delete();
            }
        });
    }

    private function services(): void
    {
        $form = $this->meta('salon_crm_service_form', 'Service', 'form', 'salon_services', 'A service on the menu: its usual length and price.');
        $this->params($form, [
            ['id', 'ID', 'integer', $this->key()],
            ['name', 'Name', 'string', ['is_required' => true, 'is_unique' => true, 'is_label' => true]],
            ['category', 'Category', 'string', $this->options(self::CATEGORIES, 'Cuts')],
            ['duration_min', 'Length (minutes)', 'integer', ['is_required' => true, 'min_value' => '5', 'max_value' => '480', 'default_value' => '60']],
            ['price', 'Price', 'decimal', ['render_type' => 'money', 'min_value' => '0']],
            ['price_from', 'Price is "from" (can be more)', 'boolean', ['default_value' => '0']],
            ['sort_order', 'Order on lists', 'integer', ['default_value' => '100']],
            ['is_active', 'Offered now', 'boolean', ['default_value' => '1']],
            ['description', 'Description', 'string', ['render_type' => 'textarea']],
        ]);

        $grid = $this->meta('salon_crm_services_grid', 'Services', 'datagrid', 'salon_services', 'The services the salon offers, with their usual length and price.', null,
            ['row_numbers' => true, 'sort' => [['field' => 'sort_order', 'dir' => 'asc']]],
            'SELECT s.id, s.name, s.category, s.duration_min, s.price, s.price_from, s.sort_order, s.is_active FROM salon_services s');
        $this->actions($grid, $form);
        $this->params($grid, [
            ['id', 'ID', 'integer', $this->key()],
            ['name', 'Service', 'string', ['is_criteria' => true, 'is_label' => true]],
            ['category', 'Category', 'string', $this->options(self::CATEGORIES) + ['is_criteria' => true]],
            ['duration_min', 'Minutes', 'integer', []],
            ['price', 'Price', 'decimal', ['render_type' => 'money']],
            ['price_from', 'From', 'boolean', []],
            ['is_active', 'Offered', 'boolean', ['is_criteria' => true]],
            ['sort_order', 'Order', 'integer', []],
        ]);

        $lookup = $this->meta('salon_crm_services_lookup', 'Services (pick list)', 'datagrid', 'salon_services', 'Services offered now, to pick on an appointment.', null,
            ['sort' => [['field' => 'sort_order', 'dir' => 'asc']]],
            'SELECT s.id, s.name, s.category, s.duration_min, s.price, s.sort_order FROM salon_services s WHERE s.is_active = 1');
        $this->params($lookup, [
            ['id', 'ID', 'integer', $this->key()],
            ['name', 'Service', 'string', ['is_criteria' => true, 'is_label' => true]],
            ['category', 'Category', 'string', ['is_criteria' => true]],
            ['duration_min', 'Minutes', 'integer', []],
            ['price', 'Price', 'decimal', ['render_type' => 'money']],
            ['sort_order', 'Order', 'integer', ['is_show' => false]],
        ]);
    }

    private function stylists(): void
    {
        $form = $this->meta('salon_crm_stylist_form', 'Stylist', 'form', 'salon_stylists', 'Someone who takes appointments: where they work and what they are best at.');
        $this->params($form, [
            ['id', 'ID', 'integer', $this->key()],
            ['name', 'Name', 'string', ['is_required' => true, 'is_unique' => true, 'is_label' => true]],
            ['title', 'Title', 'string', []],
            ['studio', 'Studio', 'string', $this->options(self::STUDIOS, 'Canal Street')],
            ['specialty', 'Best at', 'string', []],
            ['phone', 'Phone', 'string', []],
            ['email', 'Email', 'string', ['render_type' => 'email']],
            ['sort_order', 'Order on lists', 'integer', ['default_value' => '100']],
            ['is_active', 'Taking appointments', 'boolean', ['default_value' => '1']],
        ]);

        $grid = $this->meta('salon_crm_stylists_grid', 'Stylists', 'datagrid', 'salon_stylists', 'The team: who works where and what they are best at.', null,
            ['row_numbers' => true, 'sort' => [['field' => 'sort_order', 'dir' => 'asc']]],
            'SELECT s.id, s.name, s.title, s.studio, s.specialty, s.phone, s.email, s.sort_order, s.is_active FROM salon_stylists s');
        $this->actions($grid, $form);
        $this->params($grid, [
            ['id', 'ID', 'integer', $this->key()],
            ['name', 'Stylist', 'string', ['is_criteria' => true, 'is_label' => true]],
            ['title', 'Title', 'string', []],
            ['studio', 'Studio', 'string', $this->options(self::STUDIOS) + ['is_criteria' => true]],
            ['specialty', 'Best at', 'string', []],
            ['phone', 'Phone', 'string', []],
            ['email', 'Email', 'string', []],
            ['is_active', 'Active', 'boolean', ['is_criteria' => true]],
            ['sort_order', 'Order', 'integer', []],
        ]);

        $lookup = $this->meta('salon_crm_stylists_lookup', 'Stylists (pick list)', 'datagrid', 'salon_stylists', 'Stylists taking appointments, to pick on an appointment or client.', null,
            ['sort' => [['field' => 'sort_order', 'dir' => 'asc']]],
            'SELECT s.id, s.name, s.title, s.studio, s.sort_order FROM salon_stylists s WHERE s.is_active = 1');
        $this->params($lookup, [
            ['id', 'ID', 'integer', $this->key()],
            ['name', 'Stylist', 'string', ['is_criteria' => true, 'is_label' => true]],
            ['title', 'Title', 'string', []],
            ['studio', 'Studio', 'string', ['is_criteria' => true]],
            ['sort_order', 'Order', 'integer', ['is_show' => false]],
        ]);
    }

    /** The CRM's fixed service and stylist option lists become lookups into the lists above. */
    private function useLookups(): void
    {
        $services = $this->m['salon_crm_services_lookup']->id;
        $stylists = $this->m['salon_crm_stylists_lookup']->id;
        $grids = ['salon_crm_appointments_grid', 'salon_crm_today_grid', 'salon_crm_to_confirm_grid', 'salon_crm_client_appointments_grid', 'salon_crm_calendar'];

        $this->toLookup(['salon_crm_appointment_form'], 'service', $services, ['fill' => ['duration_min' => 'duration_min', 'price' => 'price']]);
        $this->toLookup(['salon_crm_appointment_form'], 'stylist', $stylists);
        $this->toLookup($grids, 'service', $services);
        $this->toLookup($grids, 'stylist', $stylists);
        $this->toLookup(['salon_crm_client_form', 'salon_crm_clients_grid'], 'preferred_stylist', $stylists);
    }

    private function toLookup(array $codes, string $field, int $lookupId, ?array $config = null): void
    {
        $ids = Meta::whereIn('code', $codes)->pluck('id');
        MetaParam::whereIn('main_meta_id', $ids)->where('field_path', $field)->get()->each(fn (MetaParam $p) => $p->update([
            'is_select' => true, 'ref_meta_id' => $lookupId, 'render_type' => 'lookup', 'display_field' => 'name', 'value_field' => 'name',
            'default_value' => null, 'json_config' => $config,
        ]));
    }

    /** A Setup group at the end of the Salon CRM menu. */
    private function menu(): void
    {
        $app = Meta::where('code', 'salon_crm_app')->firstOrFail();
        $old = MetaParam::where('main_meta_id', $app->id)->whereNull('parent_id')->where('field_path', 'setup')->first();
        if ($old) {
            MetaParam::where('parent_id', $old->id)->delete();
            $old->delete();
        }
        $order = (int) MetaParam::where('main_meta_id', $app->id)->whereNull('parent_id')->max('order_number') + 1;
        $group = MetaParam::create([
            'main_meta_id' => $app->id, 'order_number' => $order, 'field_path' => 'setup', 'param_name' => 'setup',
            'label_name' => 'Setup', 'data_type' => 'string', 'icon_cls' => 'settings', 'is_show' => true,
        ]);
        foreach ([['services', 'Services', 'salon_crm_services_grid'], ['stylists', 'Stylists', 'salon_crm_stylists_grid']] as $i => [$field, $label, $code]) {
            MetaParam::create([
                'main_meta_id' => $app->id, 'parent_id' => $group->id, 'order_number' => $i + 1, 'field_path' => $field, 'param_name' => $field,
                'label_name' => $label, 'data_type' => 'string', 'ref_meta_id' => $this->m[$code]->id, 'is_show' => true,
            ]);
        }
    }

    /** salon_staff reads the lists and picks from them; changing them is for admins. */
    private function access(): void
    {
        $role = Role::where('code', 'salon_staff')->first();
        if (! $role) {
            return;
        }
        foreach ($this->m as $meta) {
            MetaPermission::updateOrCreate(['meta_id' => $meta->id, 'role_id' => $role->id], ['can_view' => true, 'can_create' => false, 'can_edit' => false, 'can_delete' => false]);
        }
    }

    // ---------------------------------------------------------------- helpers (as in 2026_12_04_000026)

    private function meta(string $code, string $name, string $type, ?string $table, string $description, ?Meta $opens = null, ?array $config = null, ?string $query = null): Meta
    {
        return $this->m[$code] = Meta::updateOrCreate(['code' => $code], [
            'name' => $name,
            'type_id' => $this->types[$type],
            'table_name' => $table,
            'description' => $description,
            'ref_meta_id' => $opens?->id,
            'json_config' => $config,
            'query_string' => $query,
            'is_active' => true,
        ]);
    }

    /** Replaces a meta's params. Each row: [field_path, label, data_type, extra attributes]. */
    private function params(Meta $meta, array $rows): void
    {
        MetaParam::where('main_meta_id', $meta->id)->delete();
        foreach ($rows as $i => [$field, $label, $type, $extra]) {
            MetaParam::create($extra + [
                'main_meta_id' => $meta->id, 'order_number' => $i + 1,
                'field_path' => $field, 'param_name' => $field, 'label_name' => $label, 'data_type' => $type, 'is_show' => true,
            ]);
        }
    }

    private function key(): array
    {
        return ['is_primary' => true, 'is_show' => false];
    }

    private function options(array $list, ?string $default = null): array
    {
        return array_filter(['render_type' => 'select', 'default_value' => $default, 'json_config' => ['options' => $list]], fn ($v) => $v !== null);
    }

    private function actions(Meta $grid, Meta $form): void
    {
        MetaAction::where('grid_meta_id', $grid->id)->delete();
        foreach ([['add', 'Add', 'plus', null, false, false], ['edit', 'Edit', 'edit', ['id' => 'id'], true, true], ['delete', 'Delete', 'trash', ['id' => 'id'], true, false]] as $i => [$action, $label, $icon, $params, $needsRow, $inRow]) {
            MetaAction::create([
                'grid_meta_id' => $grid->id, 'action' => $action, 'label' => $label, 'icon_cls' => $icon, 'form_meta_id' => $form->id,
                'needs_row' => $needsRow, 'show_in_row' => $inRow, 'order_number' => $i + 1,
                'json_config' => $params ? ['params' => $params] : null,
            ]);
        }
    }
};
