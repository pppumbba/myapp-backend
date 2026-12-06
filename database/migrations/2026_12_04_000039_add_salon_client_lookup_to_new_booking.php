<?php

use App\Models\Meta;
use App\Models\MetaParam;
use App\Models\MetaPermission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * New booking finds the client while the phone or email is typed.
 *
 *  - salon_client_by_contact (get; phone_number, email): the client with that email (any case),
 *    else that phone (with or without the country code: salon_phone_key); a merged client gives
 *    the one it went into. Returns client, client_name, email, phone (nothing when none).
 *  - salon_crm_booking_form gets a Client field (client_id). Phone and email have json_config
 *    event_on 'blur', so the event script runs once the field is left (or Enter), not per key. It runs the get with
 *    the field that changed (phone or email): a match sets client, name and the other contact; an
 *    unknown one after a match clears them, so a new client is added on save. Picking a client by
 *    hand fills name, phone and email (lookup fill).
 *  - A booking that already has a client keeps it: Find or add client only looks for one when
 *    client_id is empty (since 000035).
 */
return new class extends Migration
{
    private const QUERY = <<<'SQL'
        SELECT k.id AS client, k.name AS client_name, k.email, k.phone
        FROM salon_clients c
        JOIN salon_clients k ON k.id = COALESCE(c.merged_into, c.id)
        WHERE (NULLIF(TRIM(:email), '') IS NOT NULL AND LOWER(c.email) = LOWER(TRIM(:email)))
           OR (CHAR_LENGTH(salon_phone_key(:phone_number)) >= 6 AND c.phone_key = salon_phone_key(:phone_number))
        ORDER BY (LOWER(c.email) = LOWER(TRIM(:email))) DESC, c.merged_into IS NULL DESC, c.id
        LIMIT 1
        SQL;

    private const SCRIPT = <<<'JS'
        // When the phone or email is typed, find the client by that one and fill in what we know.
        if (field === 'phone' || field === 'email') {
          const other = field === 'phone' ? 'email' : 'phone';
          const typed = String(value || '').trim();
          const usable = field === 'phone' ? typed.replace(/D/g, '').length >= 6 : /.+@.+..+/.test(typed);
          const had = get('client_id');
          if (!usable) {
            if (had) { set('client_id', ''); set('name', ''); set(other, ''); }
            return;
          }

          const found = await run('salon_client_by_contact', field === 'phone' ? { phone_number: typed } : { email: typed });
          if (found.client) {
            set('client_id', found.client);
            set('name', found.client_name);
            set(other, found[other] || '');
          } else if (had) {
            // Someone new: drop the old client and what came with them; a new client is added on save.
            set('client_id', '');
            set('name', '');
            set(other, '');
          }
        }
        JS;

    public function up(): void
    {
        $form = Meta::where('code', 'salon_crm_booking_form')->first();
        $clients = Meta::where('code', 'salon_crm_clients_lookup')->first();
        if (DB::getDriverName() !== 'mysql' || ! $form || ! $clients) {
            return;
        }

        DB::transaction(function () use ($form, $clients) {
            $get = Meta::updateOrCreate(['code' => 'salon_client_by_contact'], [
                'name' => 'Client by phone or email', 'type_id' => DB::table('meta_types')->where('code', 'get')->value('id'), 'is_active' => true,
                'description' => 'The client with this email, else this phone (with or without the country code): client, client_name, email, phone.',
                'query_string' => self::QUERY,
            ]);
            MetaParam::where('main_meta_id', $get->id)->delete();
            foreach ([['phone_number', 'Phone number'], ['email', 'Email']] as $i => [$field, $label]) {
                MetaParam::create([
                    'main_meta_id' => $get->id, 'order_number' => $i + 1, 'field_path' => $field, 'param_name' => $field,
                    'label_name' => $label, 'data_type' => 'string', 'is_show' => true,
                ]);
            }

            $services = Meta::where('code', 'salon_site_services_lookup')->value('id');
            $stylists = Meta::where('code', 'salon_site_stylists_lookup')->value('id');
            $lookup = fn (int $meta, string $display = 'name', array $extra = []) => $extra + [
                'is_select' => true, 'ref_meta_id' => $meta, 'render_type' => 'lookup', 'display_field' => $display, 'value_field' => $display === 'name' ? 'name' : null,
            ];
            $rows = [
                ['id', 'ID', 'integer', ['is_primary' => true, 'is_show' => false]],
                ['phone', 'Phone', 'string', ['is_required' => true, 'json_config' => ['event_on' => 'blur']]],
                ['email', 'Email', 'string', ['render_type' => 'email', 'json_config' => ['event_on' => 'blur']]],
                ['client_id', 'Client (found from the phone or email, or pick one)', 'integer', $lookup($clients->id, 'label', ['json_config' => ['fill' => ['name' => 'name', 'phone' => 'phone', 'email' => 'email']]])],
                ['name', 'Client name', 'string', ['is_required' => true]],
                ['channel', 'Booked by', 'string', ['render_type' => 'select', 'is_required' => true, 'default_value' => 'phone', 'json_config' => ['options' => ['phone', 'walk-in', 'instagram']]]],
                ['service', 'Service', 'string', $lookup($services, 'name', ['is_required' => true])],
                ['location', 'Studio', 'string', ['render_type' => 'select', 'is_required' => true, 'default_value' => 'Canal Street', 'json_config' => ['options' => ['Canal Street', 'Hillside']]]],
                ['stylist', 'Stylist', 'string', $lookup($stylists)],
                ['starts_at', 'Starts', 'datetime', ['is_required' => true]],
                ['notes', 'Notes', 'string', ['render_type' => 'textarea']],
            ];
            MetaParam::where('main_meta_id', $form->id)->delete();
            foreach ($rows as $i => [$field, $label, $type, $extra]) {
                MetaParam::create(array_filter($extra, fn ($v) => $v !== null) + [
                    'main_meta_id' => $form->id, 'order_number' => $i + 1, 'field_path' => $field, 'param_name' => $field,
                    'label_name' => $label, 'data_type' => $type, 'is_show' => true,
                ]);
            }
            $form->update([
                'event_expression_string' => self::SCRIPT,
                'description' => 'A booking taken by phone or at the desk. Type the phone or email: a known client fills in by itself; a new one is added on save.',
            ]);

            $role = Role::where('code', 'salon_staff')->first();
            if ($role) {
                MetaPermission::updateOrCreate(['meta_id' => $get->id, 'role_id' => $role->id], ['can_view' => true, 'can_create' => false, 'can_edit' => false, 'can_delete' => false]);
            }
        });
    }

    public function down(): void
    {
        $id = DB::table('metas')->where('code', 'salon_client_by_contact')->value('id');
        DB::table('meta_permissions')->where('meta_id', $id)->delete();
        DB::table('meta_params')->where('main_meta_id', $id)->delete();
        DB::table('metas')->where('id', $id)->delete();
        $form = DB::table('metas')->where('code', 'salon_crm_booking_form')->value('id');
        DB::table('meta_params')->where('main_meta_id', $form)->where('field_path', 'client_id')->delete();
        DB::table('metas')->where('id', $form)->update(['event_expression_string' => null]);
    }
};
