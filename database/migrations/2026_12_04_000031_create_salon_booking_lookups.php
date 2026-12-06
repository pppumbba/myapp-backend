<?php

use App\Models\Meta;
use App\Models\MetaParam;
use App\Models\MetaPermission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Bookings use the Setup lists (tables: 2026_12_04_000028, 000030):
 *  - salon_site_services_lookup / salon_site_stylists_lookup: public pick lists of what is
 *    offered and who takes appointments. Query only, no table, so guests can read them but
 *    never write through them; they show nothing beyond what the website already says.
 *  - The website booking form (and its grid) pick the service and stylist from them; leaving
 *    the stylist empty means no preference.
 *  - salon_crm_booking_form: "New booking" in the Salon CRM menu, for phone and walk-in
 *    bookings. It saves into salon_bookings like the website, so the client is found by email
 *    or phone, or added, and a confirmed appointment is made with the service's length and price.
 *
 * Idempotent: metas matched by code, params rebuilt.
 */
return new class extends Migration
{
    private const STUDIOS = ['Canal Street', 'Hillside'];

    /** @var array<string, int> */
    private array $types = [];

    public function up(): void
    {
        if (! Schema::hasColumn('salon_bookings', 'channel') || ! Meta::where('code', 'salon_booking_form')->exists()) {
            return;
        }
        $this->types = DB::table('meta_types')->pluck('id', 'code')->all();

        DB::transaction(function () {
            [$services, $stylists] = $this->publicLookups();
            $this->websiteForm($services, $stylists);
            $form = $this->staffForm($services, $stylists);
            $this->menu($form);
            $this->access($form);
        });
    }

    public function down(): void
    {
        DB::transaction(function () {
            $ids = DB::table('metas')->whereIn('code', ['salon_site_services_lookup', 'salon_site_stylists_lookup', 'salon_crm_booking_form'])->pluck('id');
            DB::table('meta_params')->whereIn('ref_meta_id', $ids)->update(['ref_meta_id' => null, 'is_select' => false, 'render_type' => null, 'display_field' => null, 'value_field' => null]);
            DB::table('meta_permissions')->whereIn('meta_id', $ids)->delete();
            DB::table('meta_params')->whereIn('main_meta_id', $ids)->delete();
            DB::table('metas')->whereIn('id', $ids)->delete();
        });
    }

    /** @return array{0: Meta, 1: Meta} */
    private function publicLookups(): array
    {
        $services = $this->meta('salon_site_services_lookup', 'Salon services (public pick list)', 'datagrid', 'The services offered now, for booking forms. Public: visitors pick from it.',
            ['sort' => [['field' => 'sort_order', 'dir' => 'asc']]],
            'SELECT s.id, s.name, s.category, s.duration_min, s.price, s.sort_order FROM salon_services s WHERE s.is_active = 1');
        $this->params($services, [
            ['id', 'ID', 'integer', ['is_primary' => true, 'is_show' => false]],
            ['name', 'Service', 'string', ['is_criteria' => true, 'is_label' => true]],
            ['category', 'Category', 'string', ['is_criteria' => true]],
            ['duration_min', 'Minutes', 'integer', []],
            ['price', 'From', 'decimal', ['render_type' => 'money']],
            ['sort_order', 'Order', 'integer', ['is_show' => false]],
        ]);

        $stylists = $this->meta('salon_site_stylists_lookup', 'Salon stylists (public pick list)', 'datagrid', 'Stylists taking appointments, for booking forms. Public: visitors pick from it.',
            ['sort' => [['field' => 'sort_order', 'dir' => 'asc']]],
            'SELECT s.id, s.name, s.title, s.studio, s.sort_order FROM salon_stylists s WHERE s.is_active = 1');
        $this->params($stylists, [
            ['id', 'ID', 'integer', ['is_primary' => true, 'is_show' => false]],
            ['name', 'Stylist', 'string', ['is_criteria' => true, 'is_label' => true]],
            ['title', 'Title', 'string', []],
            ['studio', 'Studio', 'string', ['is_criteria' => true]],
            ['sort_order', 'Order', 'integer', ['is_show' => false]],
        ]);

        return [$services, $stylists];
    }

    /** The website form and its grid: service and stylist from the lists; the grid shows the channel. */
    private function websiteForm(Meta $services, Meta $stylists): void
    {
        $ids = Meta::whereIn('code', ['salon_booking_form', 'salon_bookings_grid'])->pluck('id');
        $lookup = fn (Meta $list, bool $required) => [
            'is_select' => true, 'ref_meta_id' => $list->id, 'render_type' => 'lookup', 'display_field' => 'name', 'value_field' => 'name',
            'default_value' => null, 'json_config' => null, 'is_required' => $required,
        ];
        MetaParam::whereIn('main_meta_id', $ids)->where('field_path', 'service')->update($lookup($services, true));
        MetaParam::whereIn('main_meta_id', $ids)->where('field_path', 'stylist')->update($lookup($stylists, false) + ['label_name' => 'Stylist (leave empty for no preference)']);

        $grid = Meta::where('code', 'salon_bookings_grid')->first();
        if ($grid && ! MetaParam::where('main_meta_id', $grid->id)->where('field_path', 'channel')->exists()) {
            MetaParam::create([
                'main_meta_id' => $grid->id, 'order_number' => 2, 'field_path' => 'channel', 'param_name' => 'channel', 'label_name' => 'Came in by',
                'data_type' => 'string', 'is_criteria' => true, 'is_show' => true,
            ]);
            MetaParam::create([
                'main_meta_id' => $grid->id, 'order_number' => 6, 'field_path' => 'starts_at', 'param_name' => 'starts_at', 'label_name' => 'Booked for',
                'data_type' => 'datetime', 'is_show' => true,
            ]);
        }
        MetaParam::where('main_meta_id', $grid?->id)->where('field_path', 'stylist')->update(['label_name' => 'Stylist']);
    }

    private function staffForm(Meta $services, Meta $stylists): Meta
    {
        $form = $this->meta('salon_crm_booking_form', 'New booking', 'form', 'A booking taken by phone or at the desk. Type the client\'s phone or email: a known client is found, a new one is added.', null, null, 'salon_bookings');
        $lookup = fn (Meta $list, array $extra = []) => $extra + ['is_select' => true, 'ref_meta_id' => $list->id, 'render_type' => 'lookup', 'display_field' => 'name', 'value_field' => 'name'];
        $this->params($form, [
            ['id', 'ID', 'integer', ['is_primary' => true, 'is_show' => false]],
            ['name', 'Client name', 'string', ['is_required' => true]],
            ['phone', 'Phone', 'string', ['is_required' => true]],
            ['email', 'Email', 'string', ['render_type' => 'email']],
            ['channel', 'Booked by', 'string', ['render_type' => 'select', 'is_required' => true, 'default_value' => 'phone', 'json_config' => ['options' => ['phone', 'walk-in', 'instagram']]]],
            ['service', 'Service', 'string', $lookup($services, ['is_required' => true])],
            ['location', 'Studio', 'string', ['render_type' => 'select', 'is_required' => true, 'default_value' => 'Canal Street', 'json_config' => ['options' => self::STUDIOS]]],
            ['stylist', 'Stylist', 'string', $lookup($stylists)],
            ['starts_at', 'Starts', 'datetime', ['is_required' => true]],
            ['notes', 'Notes', 'string', ['render_type' => 'textarea']],
        ]);

        return $form;
    }

    /** "New booking" first in the Salon CRM menu. */
    private function menu(Meta $form): void
    {
        $app = Meta::where('code', 'salon_crm_app')->first();
        if (! $app) {
            return;
        }
        MetaParam::where('main_meta_id', $app->id)->whereNull('parent_id')->where('field_path', 'new_booking')->delete();
        MetaParam::where('main_meta_id', $app->id)->whereNull('parent_id')->increment('order_number');
        MetaParam::create([
            'main_meta_id' => $app->id, 'order_number' => 1, 'field_path' => 'new_booking', 'param_name' => 'new_booking',
            'label_name' => 'New booking', 'data_type' => 'string', 'ref_meta_id' => $form->id, 'icon_cls' => 'plus', 'is_show' => true,
        ]);
    }

    private function access(Meta $form): void
    {
        $role = Role::where('code', 'salon_staff')->first();
        if ($role) {
            MetaPermission::updateOrCreate(['meta_id' => $form->id, 'role_id' => $role->id], ['can_view' => true, 'can_create' => true, 'can_edit' => false, 'can_delete' => false]);
        }
    }

    private function meta(string $code, string $name, string $type, string $description, ?array $config, ?string $query, ?string $table = null): Meta
    {
        return Meta::updateOrCreate(['code' => $code], [
            'name' => $name, 'type_id' => $this->types[$type], 'table_name' => $table, 'description' => $description,
            'json_config' => $config, 'query_string' => $query, 'is_active' => true, 'is_public' => $type === 'datagrid',
        ]);
    }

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
};
