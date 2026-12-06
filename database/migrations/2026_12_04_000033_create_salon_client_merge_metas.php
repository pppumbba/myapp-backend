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
 * Merging duplicate salon clients (column and trigger: 2026_12_04_000032).
 *
 *  - salon_crm_merge_clients (stage query, one transaction): the kept client takes what it is
 *    missing from the duplicate (contact, studio, stylist, birthday, newsletter yes), hair notes
 *    and allergies are joined; the duplicate's appointments and booking requests move over;
 *    the duplicate gets merged_into and leaves every list. Nothing is deleted. Merging a client
 *    into itself, or into or from one already merged, changes nothing.
 *  - salon_crm_duplicates_grid "Possible duplicates": pairs with the same email, the same phone
 *    digits or the same name; the older client is offered as the one to keep. Merge on each row.
 *  - "Merge into…" on the Clients grid, for duplicates the list does not catch.
 *  - Clients, the client pick list and the client charts leave merged clients out.
 *
 * Merging is for admins (no salon_staff row on the merge); staff can see the duplicates.
 */
return new class extends Migration
{
    private const MERGE_SQL = <<<'SQL'
        UPDATE salon_clients k
        JOIN salon_clients d ON d.id = :dup_id AND d.merged_into IS NULL
        SET k.phone = COALESCE(k.phone, d.phone),
            k.email = COALESCE(k.email, d.email),
            k.preferred_studio = COALESCE(k.preferred_studio, d.preferred_studio),
            k.preferred_stylist = COALESCE(k.preferred_stylist, d.preferred_stylist),
            k.birthday = COALESCE(k.birthday, d.birthday),
            k.source = COALESCE(k.source, d.source),
            k.marketing_ok = GREATEST(k.marketing_ok, d.marketing_ok),
            k.hair_notes = NULLIF(CONCAT_WS('\n', k.hair_notes, d.hair_notes), ''),
            k.allergies = NULLIF(CONCAT_WS('\n', k.allergies, d.allergies), ''),
            k.updated_at = NOW()
        WHERE k.id = :keep_id AND k.merged_into IS NULL AND k.id <> d.id;

        UPDATE salon_appointments SET client_id = :keep_id, updated_at = NOW()
        WHERE client_id = :dup_id AND :keep_id <> :dup_id
          AND EXISTS (SELECT 1 FROM salon_clients k WHERE k.id = :keep_id AND k.merged_into IS NULL)
          AND EXISTS (SELECT 1 FROM salon_clients d WHERE d.id = :dup_id AND d.merged_into IS NULL);

        UPDATE salon_bookings SET client_id = :keep_id
        WHERE client_id = :dup_id AND :keep_id <> :dup_id
          AND EXISTS (SELECT 1 FROM salon_clients k WHERE k.id = :keep_id AND k.merged_into IS NULL)
          AND EXISTS (SELECT 1 FROM salon_clients d WHERE d.id = :dup_id AND d.merged_into IS NULL);

        UPDATE salon_clients d
        JOIN salon_clients k ON k.id = :keep_id AND k.merged_into IS NULL
        SET d.merged_into = k.id, d.updated_at = NOW()
        WHERE d.id = :dup_id AND d.merged_into IS NULL AND d.id <> k.id;

        UPDATE salon_clients o
        JOIN salon_clients d ON d.id = :dup_id AND d.merged_into = :keep_id
        SET o.merged_into = :keep_id
        WHERE o.merged_into = :dup_id
        SQL;

    private const DUPLICATES_SQL = <<<'SQL'
        SELECT CONCAT(a.id, '-', b.id) AS pair,
               a.id AS keep_id, a.name AS keep_name, a.phone AS keep_phone, a.email AS keep_email,
               b.id AS dup_id, b.name AS dup_name, b.phone AS dup_phone, b.email AS dup_email,
               (SELECT COUNT(*) FROM salon_appointments x WHERE x.client_id = b.id) AS dup_appointments,
               CONCAT_WS(', ',
                   IF(LOWER(a.email) = LOWER(b.email), 'same email', NULL),
                   IF(CHAR_LENGTH(REGEXP_REPLACE(COALESCE(a.phone, ''), '[^0-9]', '')) >= 6
                      AND REGEXP_REPLACE(COALESCE(a.phone, ''), '[^0-9]', '') = REGEXP_REPLACE(COALESCE(b.phone, ''), '[^0-9]', ''), 'same phone', NULL),
                   IF(LOWER(TRIM(a.name)) = LOWER(TRIM(b.name)), 'same name', NULL)) AS reason
        FROM salon_clients a
        JOIN salon_clients b ON b.id > a.id
        WHERE a.merged_into IS NULL AND b.merged_into IS NULL
          AND (LOWER(a.email) = LOWER(b.email)
               OR (CHAR_LENGTH(REGEXP_REPLACE(COALESCE(a.phone, ''), '[^0-9]', '')) >= 6
                   AND REGEXP_REPLACE(COALESCE(a.phone, ''), '[^0-9]', '') = REGEXP_REPLACE(COALESCE(b.phone, ''), '[^0-9]', ''))
               OR LOWER(TRIM(a.name)) = LOWER(TRIM(b.name)))
        SQL;

    /** Metas whose query lists clients and ends with "FROM salon_clients c". */
    private const CLIENT_LISTS = ['salon_crm_clients_grid', 'salon_crm_clients_lookup', 'salon_crm_chart_clients', 'salon_crm_chart_new_clients', 'salon_crm_chart_sources'];

    /** @var array<string, int> */
    private array $types = [];

    public function up(): void
    {
        if (! Schema::hasColumn('salon_clients', 'merged_into') || ! Meta::where('code', 'salon_crm_app')->exists()) {
            return;
        }
        $this->types = DB::table('meta_types')->pluck('id', 'code')->all();

        DB::transaction(function () {
            $merge = $this->merge();
            $duplicates = $this->duplicates($merge);
            $this->clientsButton($merge);
            $this->hideMerged();
            $this->menu($duplicates);
            $role = Role::where('code', 'salon_staff')->first();
            if ($role) {
                MetaPermission::updateOrCreate(['meta_id' => $duplicates->id, 'role_id' => $role->id], ['can_view' => true, 'can_create' => false, 'can_edit' => false, 'can_delete' => false]);
            }
        });
    }

    public function down(): void
    {
        DB::transaction(function () {
            $ids = DB::table('metas')->whereIn('code', ['salon_crm_merge_clients', 'salon_crm_duplicates_grid'])->pluck('id');
            DB::table('meta_actions')->whereIn('grid_meta_id', $ids)->orWhereIn('form_meta_id', $ids)->delete();
            DB::table('meta_permissions')->whereIn('meta_id', $ids)->delete();
            DB::table('meta_params')->whereIn('ref_meta_id', $ids)->delete();
            DB::table('meta_params')->whereIn('main_meta_id', $ids)->delete();
            DB::table('metas')->whereIn('id', $ids)->delete();
            foreach (Meta::whereIn('code', self::CLIENT_LISTS)->get() as $meta) {
                $meta->update(['query_string' => str_replace(' WHERE c.merged_into IS NULL', '', (string) $meta->query_string)]);
            }
        });
    }

    private function merge(): Meta
    {
        $clients = Meta::where('code', 'salon_crm_clients_lookup')->firstOrFail();
        $merge = $this->meta('salon_crm_merge_clients', 'Merge clients', 'stage_query', 'salon_clients',
            'Moves the second client\'s appointments and booking requests to the first, fills in what the first is missing and joins their notes, then hides the second. Nothing is deleted.',
            null, self::MERGE_SQL);
        $lookup = ['is_select' => true, 'ref_meta_id' => $clients->id, 'render_type' => 'lookup', 'display_field' => 'label', 'is_required' => true];
        $this->params($merge, [
            ['keep_id', 'Keep this client', 'integer', $lookup],
            ['dup_id', 'Merge this one into it', 'integer', $lookup],
        ]);

        return $merge;
    }

    private function duplicates(Meta $merge): Meta
    {
        $grid = $this->meta('salon_crm_duplicates_grid', 'Possible duplicates', 'datagrid', null,
            'Clients with the same email, phone digits or name. Merge keeps the older one unless you swap them.',
            ['row_numbers' => true, 'sort' => [['field' => 'keep_name', 'dir' => 'asc']]], self::DUPLICATES_SQL);
        $this->params($grid, [
            ['pair', 'Pair', 'string', ['is_primary' => true, 'is_show' => false]],
            ['reason', 'Why', 'string', []],
            ['keep_name', 'Keep', 'string', ['is_criteria' => true, 'is_label' => true]],
            ['keep_phone', 'Phone', 'string', []],
            ['keep_email', 'Email', 'string', []],
            ['dup_name', 'Merge in', 'string', ['is_criteria' => true]],
            ['dup_phone', 'Phone', 'string', []],
            ['dup_email', 'Email', 'string', []],
            ['dup_appointments', 'Its appointments', 'integer', []],
            ['keep_id', 'Keep ID', 'integer', ['is_show' => false]],
            ['dup_id', 'Merge ID', 'integer', ['is_show' => false]],
        ]);
        MetaAction::where('grid_meta_id', $grid->id)->delete();
        $this->action($grid, 'Merge', $merge, 1, ['keep_id' => 'keep_id', 'dup_id' => 'dup_id'], true);

        return $grid;
    }

    /** "Merge into…" on the Clients grid: the picked row is the duplicate; the one to keep is chosen. */
    private function clientsButton(Meta $merge): void
    {
        $grid = Meta::where('code', 'salon_crm_clients_grid')->firstOrFail();
        MetaAction::where('grid_meta_id', $grid->id)->where('form_meta_id', $merge->id)->delete();
        $this->action($grid, 'Merge into…', $merge, 10, ['dup_id' => 'id'], false);
    }

    private function hideMerged(): void
    {
        foreach (Meta::whereIn('code', self::CLIENT_LISTS)->get() as $meta) {
            $sql = rtrim((string) $meta->query_string);
            if (str_ends_with($sql, 'FROM salon_clients c')) {
                $meta->update(['query_string' => $sql.' WHERE c.merged_into IS NULL']);
            }
        }
    }

    /** "Possible duplicates" right after Clients in the Salon CRM menu. */
    private function menu(Meta $duplicates): void
    {
        $app = Meta::where('code', 'salon_crm_app')->firstOrFail();
        MetaParam::where('main_meta_id', $app->id)->whereNull('parent_id')->where('field_path', 'duplicates')->delete();
        $after = (int) MetaParam::where('main_meta_id', $app->id)->whereNull('parent_id')->where('field_path', 'clients')->value('order_number');
        MetaParam::where('main_meta_id', $app->id)->whereNull('parent_id')->where('order_number', '>', $after)->increment('order_number');
        MetaParam::create([
            'main_meta_id' => $app->id, 'order_number' => $after + 1, 'field_path' => 'duplicates', 'param_name' => 'duplicates',
            'label_name' => 'Possible duplicates', 'data_type' => 'string', 'ref_meta_id' => $duplicates->id, 'icon_cls' => 'search', 'is_show' => true,
        ]);
    }

    private function action(Meta $grid, string $label, Meta $query, int $order, array $params, bool $inRow): void
    {
        MetaAction::create([
            'grid_meta_id' => $grid->id, 'action' => 'stage_query', 'label' => $label, 'icon_cls' => 'copy', 'form_meta_id' => $query->id,
            'needs_row' => true, 'show_in_row' => $inRow, 'order_number' => $order, 'json_config' => ['params' => $params],
        ]);
    }

    private function meta(string $code, string $name, string $type, ?string $table, string $description, ?array $config, string $query): Meta
    {
        return Meta::updateOrCreate(['code' => $code], [
            'name' => $name, 'type_id' => $this->types[$type], 'table_name' => $table, 'description' => $description,
            'json_config' => $config, 'query_string' => $query, 'is_active' => true,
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
