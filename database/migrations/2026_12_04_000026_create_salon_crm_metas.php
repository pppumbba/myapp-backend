<?php

use App\Models\Meta;
use App\Models\MetaAction;
use App\Models\MetaParam;
use App\Models\MetaPermission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * A mini CRM for the Juniper Row Salon demo, built only from metas (tables and triggers:
 * 2026_12_04_000025). Requests sent on the salon website land here as clients and requested
 * appointments by themselves.
 *
 *   Salon CRM (app salon_crm_app)
 *   ├─ Today           today's appointments across both studios, with quick status buttons
 *   ├─ To confirm      requested appointments, oldest first: Confirm or Cancel
 *   ├─ Calendar        every appointment on a month view, coloured by status
 *   ├─ Appointments    all of them, filtered by status, studio, stylist, service
 *   ├─ Clients         visits, last and next visit, spend; each opens the client workspace
 *   ├─ Dashboard       today, to confirm, takings, by stylist, by service, by day, new clients
 *   └─ Website         booking requests and newsletter sign-ups as they came in
 *
 * Role salon_staff works every screen here (no deleting); admins have everything anyway.
 * Idempotent: metas matched by code, their params and actions rebuilt. MySQL/MariaDB only.
 */
return new class extends Migration
{
    private const SERVICES = ['Haircut', 'Clipper cut', 'Fringe trim', 'Single process colour', 'Highlights', 'Balayage', 'Gloss', 'Blow-dry', 'Updo or event styling', 'Bond repair treatment', 'Scalp treatment', 'Not sure yet: a consultation'];

    private const STUDIOS = ['Canal Street', 'Hillside'];

    private const STYLISTS = ['Ines', 'Theo', 'Marisol', 'Rowan', 'Priya', 'Calum', 'Juno', 'Dev', 'Ada'];

    private const STATUSES = ['requested', 'confirmed', 'completed', 'no_show', 'cancelled'];

    private const SOURCES = ['Website', 'Walk-in', 'Phone', 'Referral', 'Instagram', 'Other'];

    /** Appointments with the client's name and a one-line title, for grids and the calendar. */
    private const APPOINTMENTS_SQL = <<<'SQL'
        SELECT a.id, a.client_id, c.name AS client_name, c.phone AS client_phone, a.service, a.studio, a.stylist,
               a.starts_at, a.ends_at, a.duration_min, a.price, a.status, a.source, a.notes,
               CONCAT(c.name, ' · ', a.service) AS title
        FROM salon_appointments a
        JOIN salon_clients c ON c.id = a.client_id
        SQL;

    /** @var array<string, int> */
    private array $types = [];

    /** @var array<string, Meta> the metas made here, by code */
    private array $m = [];

    public function up(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true) || ! Schema::hasTable('salon_appointments')) {
            return;
        }
        $this->types = DB::table('meta_types')->pluck('id', 'code')->all();
        if (array_diff(['app', 'calendar', 'chart', 'dashboard', 'datagrid', 'form', 'stage_query', 'workspace'], array_keys($this->types))) {
            return;
        }

        DB::transaction(function () {
            $this->clients();
            $this->appointments();
            $this->statusButtons();
            $this->workspace();
            $this->dashboard();
            $this->app();
            $this->access();
        });
    }

    public function down(): void
    {
        DB::transaction(function () {
            $ids = DB::table('metas')->where('code', 'like', 'salon\_crm\_%')->pluck('id');
            DB::table('meta_actions')->whereIn('grid_meta_id', $ids)->orWhereIn('form_meta_id', $ids)->delete();
            DB::table('meta_meta_map')->whereIn('src_meta_id', $ids)->orWhereIn('trg_meta_id', $ids)->delete();
            DB::table('meta_permissions')->whereIn('meta_id', $ids)->delete();
            DB::table('meta_params')->whereIn('main_meta_id', $ids)->delete();
            DB::table('meta_params')->whereIn('ref_meta_id', $ids)->delete();
            DB::table('metas')->whereIn('ref_meta_id', $ids)->whereNotIn('id', $ids)->update(['ref_meta_id' => null]);
            DB::table('metas')->whereIn('id', $ids)->delete();
            $role = DB::table('roles')->where('code', 'salon_staff')->value('id');
            if ($role) {
                DB::table('meta_permissions')->where('role_id', $role)->delete();
                DB::table('user_roles')->where('role_id', $role)->delete();
                DB::table('roles')->where('id', $role)->delete();
            }
        });
    }

    // ---------------------------------------------------------------- clients

    private function clients(): void
    {
        $form = $this->meta('salon_crm_client_form', 'Client', 'form', 'salon_clients', 'A salon client: how to reach them, who they like to see, and notes on their hair.');
        $this->params($form, [
            ['id', 'ID', 'integer', $this->key()],
            ['name', 'Name', 'string', ['is_required' => true, 'is_label' => true]],
            ['phone', 'Phone', 'string', []],
            ['email', 'Email', 'string', ['render_type' => 'email']],
            ['preferred_studio', 'Usual studio', 'string', $this->options(self::STUDIOS)],
            ['preferred_stylist', 'Usual stylist', 'string', $this->options(self::STYLISTS)],
            ['birthday', 'Birthday', 'date', []],
            ['source', 'Found us through', 'string', $this->options(self::SOURCES, 'Walk-in')],
            ['marketing_ok', 'Happy to get our newsletter', 'boolean', ['default_value' => '0']],
            ['hair_notes', 'Hair notes', 'string', ['render_type' => 'textarea']],
            ['allergies', 'Allergies and patch tests', 'string', ['render_type' => 'textarea']],
        ]);

        $sql = <<<'SQL'
            SELECT c.id, c.name, c.phone, c.email, c.preferred_studio, c.preferred_stylist, c.source, c.marketing_ok, c.created_at,
                   (SELECT COUNT(*) FROM salon_appointments a WHERE a.client_id = c.id AND a.status = 'completed') AS visits,
                   (SELECT MAX(a.starts_at) FROM salon_appointments a WHERE a.client_id = c.id AND a.status = 'completed') AS last_visit,
                   (SELECT MIN(a.starts_at) FROM salon_appointments a WHERE a.client_id = c.id AND a.status IN ('requested', 'confirmed') AND a.starts_at >= NOW()) AS next_visit,
                   (SELECT COALESCE(SUM(a.price), 0) FROM salon_appointments a WHERE a.client_id = c.id AND a.status = 'completed') AS spent
            FROM salon_clients c
            SQL;
        $grid = $this->meta('salon_crm_clients_grid', 'Clients', 'datagrid', 'salon_clients', 'Everyone who has booked or visited, with their visits and spend.', null,
            ['filter_layout' => 'sidebar', 'row_numbers' => true], $sql);
        $this->actions($grid, $form);
        $this->params($grid, [
            ['id', 'ID', 'integer', $this->key()],
            ['name', 'Name', 'string', ['is_criteria' => true, 'is_label' => true]],
            ['phone', 'Phone', 'string', ['is_criteria' => true]],
            ['email', 'Email', 'string', ['is_criteria' => true]],
            ['preferred_studio', 'Studio', 'string', $this->options(self::STUDIOS) + ['is_criteria' => true]],
            ['preferred_stylist', 'Stylist', 'string', $this->options(self::STYLISTS) + ['is_criteria' => true]],
            ['visits', 'Visits', 'integer', []],
            ['last_visit', 'Last visit', 'datetime', []],
            ['next_visit', 'Next visit', 'datetime', []],
            ['spent', 'Spent', 'decimal', ['render_type' => 'money']],
            ['source', 'Found us through', 'string', $this->options(self::SOURCES) + ['is_criteria' => true]],
            ['marketing_ok', 'Newsletter', 'boolean', ['is_criteria' => true]],
            ['created_at', 'Client since', 'datetime', []],
        ]);

        $lookup = $this->meta('salon_crm_clients_lookup', 'Clients (pick list)', 'datagrid', 'salon_clients', 'Clients to pick for an appointment.', null, null,
            "SELECT c.id, c.name, c.phone, c.email, CONCAT(c.name, COALESCE(CONCAT(' · ', c.phone), '')) AS label FROM salon_clients c");
        $this->params($lookup, [
            ['id', 'ID', 'integer', $this->key()],
            ['label', 'Client', 'string', ['is_label' => true, 'is_show' => false]],
            ['name', 'Name', 'string', ['is_criteria' => true]],
            ['phone', 'Phone', 'string', ['is_criteria' => true]],
            ['email', 'Email', 'string', ['is_criteria' => true]],
        ]);
    }

    // ---------------------------------------------------------------- appointments

    private function appointments(): void
    {
        $form = $this->meta('salon_crm_appointment_form', 'Appointment', 'form', 'salon_appointments', 'Who, what, where and when. The end time follows the length.');
        $this->params($form, [
            ['id', 'ID', 'integer', $this->key()],
            ['client_id', 'Client', 'integer', $this->lookup('salon_crm_clients_lookup', 'label', ['is_required' => true])],
            ['service', 'Service', 'string', $this->options(self::SERVICES) + ['is_required' => true]],
            ['studio', 'Studio', 'string', $this->options(self::STUDIOS, 'Canal Street') + ['is_required' => true]],
            ['stylist', 'Stylist', 'string', $this->options(self::STYLISTS)],
            ['starts_at', 'Starts', 'datetime', ['is_required' => true]],
            ['duration_min', 'Length (minutes)', 'integer', ['is_required' => true, 'min_value' => '15', 'max_value' => '480', 'default_value' => '60']],
            ['price', 'Price', 'decimal', ['render_type' => 'money', 'min_value' => '0']],
            ['status', 'Status', 'string', $this->options(self::STATUSES, 'confirmed') + ['is_required' => true]],
            ['source', 'Booked by', 'string', $this->options(['phone', 'walk-in', 'website', 'instagram'], 'phone')],
            ['notes', 'Notes', 'string', ['render_type' => 'textarea']],
        ]);

        $columns = fn (bool $criteria, bool $client = true) => [
            ['id', 'ID', 'integer', $this->key()],
            ['starts_at', 'When', 'datetime', ['is_criteria' => $criteria]],
            ['client_name', 'Client', 'string', ['is_criteria' => true, 'is_label' => true, 'is_show' => $client]],
            ['client_phone', 'Phone', 'string', ['is_show' => $client]],
            ['service', 'Service', 'string', $this->options(self::SERVICES) + ['is_criteria' => $criteria]],
            ['stylist', 'Stylist', 'string', $this->options(self::STYLISTS) + ['is_criteria' => true]],
            ['studio', 'Studio', 'string', $this->options(self::STUDIOS) + ['is_criteria' => true]],
            ['duration_min', 'Minutes', 'integer', []],
            ['price', 'Price', 'decimal', ['render_type' => 'money']],
            ['status', 'Status', 'string', $this->options(self::STATUSES) + ['is_criteria' => true]],
            ['source', 'Booked by', 'string', []],
            ['client_id', 'Client ID', 'integer', ['is_show' => false]],
        ];
        $grids = [
            'salon_crm_appointments_grid' => ['Appointments', 'Every appointment, latest first.', '', 'desc'],
            'salon_crm_today_grid' => ['Today', "Today's appointments across both studios.", ' WHERE DATE(a.starts_at) = CURDATE()', 'asc'],
            'salon_crm_to_confirm_grid' => ['To confirm', 'Requests waiting for a yes, oldest first.', " WHERE a.status = 'requested'", 'asc'],
            'salon_crm_client_appointments_grid' => ['Appointments of a client', "One client's appointments, in their workspace.", '', 'desc'],
        ];
        foreach ($grids as $code => [$name, $description, $where, $dir]) {
            $grid = $this->meta($code, $name, 'datagrid', 'salon_appointments', $description, null,
                ['filter_layout' => $code === 'salon_crm_appointments_grid' ? 'sidebar' : null, 'row_numbers' => true, 'sort' => [['field' => 'starts_at', 'dir' => $dir]]], self::APPOINTMENTS_SQL.$where);
            $this->actions($grid, $form, $code === 'salon_crm_appointments_grid');
            $this->params($grid, $columns($code === 'salon_crm_appointments_grid', $code !== 'salon_crm_client_appointments_grid'));
        }

        $this->meta('salon_crm_calendar', 'Calendar', 'calendar', 'salon_appointments', 'Every appointment on a month view, coloured by status.', $form, [
            'start_field' => 'starts_at', 'end_field' => 'ends_at', 'title_field' => 'title', 'color_field' => 'status', 'item_label' => 'appointment',
            'colors' => ['requested' => 'amber', 'confirmed' => 'blue', 'completed' => 'green', 'no_show' => 'red', 'cancelled' => 'gray'],
        ], self::APPOINTMENTS_SQL);
        $this->params($this->m['salon_crm_calendar'], [
            ['id', 'ID', 'integer', $this->key()],
            ['title', 'Appointment', 'string', []],
            ['starts_at', 'Starts', 'datetime', []],
            ['ends_at', 'Ends', 'datetime', []],
            ['stylist', 'Stylist', 'string', $this->options(self::STYLISTS) + ['is_criteria' => true]],
            ['studio', 'Studio', 'string', $this->options(self::STUDIOS) + ['is_criteria' => true]],
            ['status', 'Status', 'string', $this->options(self::STATUSES) + ['is_criteria' => true]],
        ]);
    }

    /** Confirm, Done, No-show and Cancel on each appointment row, without opening the form. */
    private function statusButtons(): void
    {
        $id = [['appointment_id', 'Appointment', 'integer', ['is_required' => true, 'is_show' => false]]];
        $set = fn (string $code, string $name, string $status, string $from, string $description) => $this->meta($code, $name, 'stage_query', 'salon_appointments', $description, null, null,
            "UPDATE salon_appointments SET status = '{$status}', updated_at = NOW() WHERE id = :appointment_id AND status IN ({$from})");
        $set('salon_crm_confirm', 'Confirm', 'confirmed', "'requested'", 'Marks a requested appointment as confirmed.');
        $set('salon_crm_complete', 'Done', 'completed', "'requested', 'confirmed'", 'Marks an appointment as done. Set its price first so it counts in the takings.');
        $set('salon_crm_no_show', 'No-show', 'no_show', "'requested', 'confirmed'", 'Marks that the client did not come.');
        $set('salon_crm_cancel', 'Cancel', 'cancelled', "'requested', 'confirmed'", 'Cancels an appointment that has not happened.');
        foreach (['salon_crm_confirm', 'salon_crm_complete', 'salon_crm_no_show', 'salon_crm_cancel'] as $code) {
            $this->params($this->m[$code], $id);
        }

        $buttons = [
            'salon_crm_today_grid' => [['salon_crm_confirm', 'check', true], ['salon_crm_complete', 'check', true], ['salon_crm_no_show', 'eye', false], ['salon_crm_cancel', 'trash', false]],
            'salon_crm_to_confirm_grid' => [['salon_crm_confirm', 'check', true], ['salon_crm_cancel', 'trash', false]],
            'salon_crm_appointments_grid' => [['salon_crm_confirm', 'check', false], ['salon_crm_complete', 'check', false], ['salon_crm_no_show', 'eye', false], ['salon_crm_cancel', 'trash', false]],
            'salon_crm_client_appointments_grid' => [['salon_crm_complete', 'check', false], ['salon_crm_cancel', 'trash', false]],
        ];
        foreach ($buttons as $grid => $list) {
            $order = 10;
            foreach ($list as [$query, $icon, $inRow]) {
                $this->action($this->m[$grid], 'stage_query', $this->m[$query]->name, $icon, $this->m[$query], $order++, ['appointment_id' => 'id'], true, $inRow);
            }
        }
    }

    // ---------------------------------------------------------------- the client workspace

    private function workspace(): void
    {
        $workspace = $this->meta('salon_crm_client_workspace', 'Client', 'workspace', null, 'One client: their details, notes and appointments.', $this->m['salon_crm_client_form'], [
            'title_field' => 'name',
            'header' => ['phone', 'email', 'preferred_studio', 'preferred_stylist', 'birthday', 'source'],
        ]);
        $this->params($workspace, [
            ['appointments', 'Appointments', 'string', ['ref_meta_id' => $this->m['salon_crm_client_appointments_grid']->id, 'json_config' => ['scope' => ['client_id' => 'id']]]],
            ['details', 'Details and notes', 'string', ['ref_meta_id' => $this->m['salon_crm_client_form']->id]],
        ]);

        // Each client row opens their workspace.
        $grid = $this->m['salon_crm_clients_grid'];
        $grid->update(['json_config' => ($grid->json_config ?? []) + ['drilldown' => ['meta_id' => $workspace->id, 'params' => ['id' => 'id'], 'label' => 'Open client']]]);
    }

    // ---------------------------------------------------------------- dashboard

    private function dashboard(): void
    {
        $kpi = fn (string $agg, ?string $column, string $label, ?string $format = null) => array_filter([
            'type' => 'kpi', 'measures' => [array_filter(['agg' => $agg, 'column' => $column, 'label' => $label])], 'format' => $format,
        ]);
        $to = fn (string $grid) => ['drilldown' => ['meta_id' => $this->m[$grid]->id, 'params' => []]];
        $done = "a.status = 'completed'";

        $charts = [
            [$this->chart('salon_crm_chart_today', 'Appointments today', "SELECT a.id FROM salon_appointments a WHERE DATE(a.starts_at) = CURDATE() AND a.status IN ('requested', 'confirmed', 'completed')", 'Booked for today, both studios.', $kpi('count', null, 'Appointments') + $to('salon_crm_today_grid')), 3, 1],
            [$this->chart('salon_crm_chart_to_confirm', 'To confirm', "SELECT a.id FROM salon_appointments a WHERE a.status = 'requested'", 'Requests waiting for a yes.', $kpi('count', null, 'Requests') + $to('salon_crm_to_confirm_grid')), 3, 1],
            [$this->chart('salon_crm_chart_month_takings', 'Takings this month', "SELECT a.price FROM salon_appointments a WHERE {$done} AND a.starts_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01')", 'Completed appointments this month.', $kpi('sum', 'price', 'Takings', 'money')), 3, 1],
            [$this->chart('salon_crm_chart_clients', 'Clients', 'SELECT c.id FROM salon_clients c', 'Everyone on the books.', $kpi('count', null, 'Clients') + $to('salon_crm_clients_grid')), 3, 1],
            [$this->chart('salon_crm_chart_by_day', 'Appointments by day', 'SELECT DATE(a.starts_at) AS day, a.status FROM salon_appointments a', 'Appointments day by day, in the period picked above.',
                ['type' => 'column', 'x' => 'day', 'bucket' => 'day', 'date_field' => 'day', 'measures' => [['agg' => 'count', 'label' => 'Appointments']]]), 8, 2],
            [$this->chart('salon_crm_chart_by_status', 'By status', 'SELECT a.status, DATE(a.starts_at) AS day FROM salon_appointments a', 'How appointments ended up.',
                ['type' => 'donut', 'x' => 'status', 'date_field' => 'day', 'measures' => [['agg' => 'count', 'label' => 'Appointments']]] + $to('salon_crm_appointments_grid')), 4, 2],
            [$this->chart('salon_crm_chart_by_stylist', 'Takings by stylist', "SELECT COALESCE(a.stylist, 'Not set') AS stylist, DATE(a.starts_at) AS day, a.price FROM salon_appointments a WHERE {$done}", 'Completed work, by who did it.',
                ['type' => 'bar', 'x' => 'stylist', 'sort' => 'value', 'date_field' => 'day', 'format' => 'money', 'measures' => [['agg' => 'sum', 'column' => 'price', 'label' => 'Takings']]]), 6, 2],
            [$this->chart('salon_crm_chart_by_service', 'Popular services', 'SELECT a.service, DATE(a.starts_at) AS day, a.price FROM salon_appointments a WHERE a.status IN (\'confirmed\', \'completed\')', 'What clients book most.',
                ['type' => 'table', 'x' => 'service', 'limit' => 10, 'date_field' => 'day', 'format' => 'money', 'measures' => [['agg' => 'count', 'label' => 'Booked'], ['agg' => 'sum', 'column' => 'price', 'label' => 'Value']]]), 6, 2],
            [$this->chart('salon_crm_chart_new_clients', 'New clients by month', 'SELECT DATE(c.created_at) AS joined, c.source FROM salon_clients c', 'When new clients came, by month.',
                ['type' => 'column', 'x' => 'joined', 'bucket' => 'month', 'date_field' => 'joined', 'measures' => [['agg' => 'count', 'label' => 'New clients']]]), 6, 2],
            [$this->chart('salon_crm_chart_sources', 'How clients found us', 'SELECT COALESCE(c.source, \'Not known\') AS source, DATE(c.created_at) AS joined FROM salon_clients c', 'Where new clients come from.',
                ['type' => 'donut', 'x' => 'source', 'date_field' => 'joined', 'measures' => [['agg' => 'count', 'label' => 'Clients']]]), 6, 2],
        ];

        $dashboard = $this->meta('salon_crm_dashboard', 'Salon dashboard', 'dashboard', null, 'Today at the top; below, the period picked above.');
        MetaParam::where('main_meta_id', $dashboard->id)->delete();
        foreach ($charts as $i => [$chart, $w, $h]) {
            $field = Str::after($chart->code, 'salon_crm_chart_');
            MetaParam::create([
                'main_meta_id' => $dashboard->id, 'order_number' => $i + 1, 'field_path' => $field, 'param_name' => $field,
                'data_type' => 'chart', 'ref_meta_id' => $chart->id, 'json_config' => ['w' => $w, 'h' => $h], 'is_show' => true,
            ]);
        }
    }

    // ---------------------------------------------------------------- the app and who may use it

    private function app(): void
    {
        $menu = fn (string $field, string $label, Meta $meta, ?string $icon = null) => [$field, $label, 'string', array_filter(['ref_meta_id' => $meta->id, 'icon_cls' => $icon], fn ($v) => $v !== null)];
        $group = fn (string $field, string $label, string $icon, array $children) => [$field, $label, 'string', ['icon_cls' => $icon, 'children' => $children]];
        $website = Meta::whereIn('code', ['salon_bookings_grid', 'salon_newsletter_grid'])->get()->keyBy('code');

        $items = [
            $menu('today', 'Today', $this->m['salon_crm_today_grid'], 'calendar'),
            $menu('to_confirm', 'To confirm', $this->m['salon_crm_to_confirm_grid'], 'clock'),
            $menu('calendar', 'Calendar', $this->m['salon_crm_calendar'], 'calendar'),
            $menu('appointments', 'Appointments', $this->m['salon_crm_appointments_grid'], 'grid'),
            $menu('clients', 'Clients', $this->m['salon_crm_clients_grid'], 'users'),
            $menu('dashboard', 'Dashboard', $this->m['salon_crm_dashboard'], 'chart'),
        ];
        if ($website->count() === 2) {
            $items[] = $group('website', 'Website', 'globe', [
                $menu('bookings', 'Booking requests', $website['salon_bookings_grid']),
                $menu('newsletter', 'Newsletter sign-ups', $website['salon_newsletter_grid']),
            ]);
        }

        $app = $this->meta('salon_crm_app', 'Salon CRM', 'app', null, 'Clients, appointments and how the salon is doing. Website bookings arrive here by themselves.', null, ['menu_style' => 'floating']);
        $this->params($app, $items);
    }

    /** salon_staff: view, add and change everything here, but not delete. */
    private function access(): void
    {
        $role = Role::updateOrCreate(['code' => 'salon_staff'], ['name' => 'Salon staff', 'description' => 'Works the salon CRM: clients, appointments, the calendar and the dashboard.']);
        $types = array_flip($this->types);
        $metas = $this->m + Meta::whereIn('code', ['salon_bookings_grid', 'salon_newsletter_grid'])->get()->keyBy('code')->all();
        foreach ($metas as $meta) {
            $type = $types[$meta->type_id] ?? null;
            $writes = $type === 'form';
            MetaPermission::updateOrCreate(['meta_id' => $meta->id, 'role_id' => $role->id], [
                'can_view' => true, 'can_create' => $writes, 'can_edit' => $writes || $type === 'stage_query', 'can_delete' => false,
            ]);
        }
    }

    // ---------------------------------------------------------------- helpers (as in 2026_12_03_000024)

    private function meta(string $code, string $name, string $type, ?string $table, string $description, ?Meta $opens = null, ?array $config = null, ?string $query = null): Meta
    {
        return $this->m[$code] = Meta::updateOrCreate(['code' => $code], [
            'name' => $name,
            'type_id' => $this->types[$type],
            'table_name' => $table,
            'description' => $description,
            'ref_meta_id' => $opens?->id,
            'json_config' => $config ? array_filter($config, fn ($v) => $v !== null) : null,
            'query_string' => $query,
            'is_active' => true,
        ]);
    }

    /** Replaces a meta's params. Each row: [field_path, label, data_type, extra attributes (children nest)]. */
    private function params(Meta $meta, array $rows, ?int $parentId = null): void
    {
        if ($parentId === null) {
            MetaParam::where('main_meta_id', $meta->id)->delete();
        }
        foreach ($rows as $i => $row) {
            [$field, $label, $type] = $row;
            $extra = $row[3] ?? [];
            $children = $extra['children'] ?? [];
            unset($extra['children']);
            $param = MetaParam::create($extra + [
                'main_meta_id' => $meta->id, 'parent_id' => $parentId, 'order_number' => $i + 1,
                'field_path' => $field, 'param_name' => $field, 'label_name' => $label, 'data_type' => $type, 'is_show' => true,
            ]);
            if ($children) {
                $this->params($meta, $children, $param->id);
            }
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

    private function lookup(string $grid, string $display, array $extra = []): array
    {
        return $extra + ['is_select' => true, 'ref_meta_id' => $this->m[$grid]->id, 'render_type' => 'lookup', 'display_field' => $display];
    }

    /** Add and Edit, and Delete when asked. */
    private function actions(Meta $grid, Meta $form, bool $delete = true): void
    {
        MetaAction::where('grid_meta_id', $grid->id)->delete();
        $this->action($grid, 'add', 'Add', 'plus', $form, 1, null, false, false);
        $this->action($grid, 'edit', 'Edit', 'edit', $form, 2, ['id' => 'id'], true, true);
        if ($delete) {
            $this->action($grid, 'delete', 'Delete', 'trash', $form, 3, ['id' => 'id'], true, false);
        }
    }

    private function action(Meta $grid, string $action, string $label, string $icon, Meta $target, int $order, ?array $params, bool $needsRow, bool $inRow): void
    {
        MetaAction::create([
            'grid_meta_id' => $grid->id, 'action' => $action, 'label' => $label, 'icon_cls' => $icon, 'form_meta_id' => $target->id,
            'needs_row' => $needsRow, 'show_in_row' => $inRow, 'order_number' => $order,
            'json_config' => $params ? ['params' => $params] : null,
        ]);
    }

    private function chart(string $code, string $name, string $query, string $description, array $config): Meta
    {
        return $this->meta($code, $name, 'chart', null, $description, null, $config, $query);
    }
};
