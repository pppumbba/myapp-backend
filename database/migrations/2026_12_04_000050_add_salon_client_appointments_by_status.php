<?php

use App\Models\Meta;
use App\Models\MetaParam;
use App\Models\MetaPermission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Client workspace, Details and notes: "Add appointments by status". Picking a status adds this
 * client's appointments with it to a list under the form (form script fill() from
 * salon_crm_client_appointments_grid; "all" adds every one; ones already listed are skipped).
 * The list is a view-only detail (json_config.view_only): shown, never loaded or saved, so the
 * client's save, or deleting the client, never touches their appointments through it. The pick
 * has no column either, so it isn't saved. salon_crm_client_appt_line names the list's columns.
 */
return new class extends Migration
{
    private const FORM = 'salon_crm_client_form';

    private const LINE = 'salon_crm_client_appt_line';

    private const STATUSES = ['requested', 'confirmed', 'completed', 'no_show', 'cancelled', 'all'];

    private const MARK = '// Appointments by status:';

    private const SCRIPT = <<<'JS'
        // Appointments by status: the client's appointments with the picked status join the list below (ones already there are skipped).
        if (field === 'appt_status' && value) {
          const status = value;
          set('appt_status', '');
          if (!get('id')) {
            message('Save the client first; then their appointments can be listed.');
            return;
          }
          const filter = status === 'all' ? { client_id: get('id') } : { client_id: get('id'), status };
          const added = await fill('salon_crm_client_appointments_grid', filter, 'appointments_shown',
            { starts_at: 'starts_at', service: 'service', stylist: 'stylist', studio: 'studio', status: 'status', price: 'price' },
            ['starts_at', 'service']);
          const what = status === 'all' ? '' : `${status.replace('_', ' ')} `;
          message(added ? `Added ${added} ${what}appointment${added === 1 ? '' : 's'}.` : `No more ${what}appointments to add.`);
          return;
        }
        // End appointments by status.

        JS;

    public function up(): void
    {
        $form = Meta::where('code', self::FORM)->first();
        $types = DB::table('meta_types')->pluck('id', 'code');
        if (! $form || ! isset($types['form'])) {
            return;
        }

        DB::transaction(function () use ($form, $types) {
            $line = Meta::updateOrCreate(['code' => self::LINE], [
                'name' => 'Client appointment (shown)', 'type_id' => $types['form'], 'table_name' => 'salon_appointments',
                'description' => 'The columns of the appointments listed by status on a client.', 'is_active' => true,
            ]);
            MetaParam::where('main_meta_id', $line->id)->delete();
            foreach ([
                ['starts_at', 'When', 'datetime', []],
                ['service', 'Service', 'string', []],
                ['stylist', 'Stylist', 'string', []],
                ['studio', 'Studio', 'string', []],
                ['status', 'Status', 'string', ['render_type' => 'select', 'json_config' => ['options' => array_slice(self::STATUSES, 0, -1)]]],
                ['price', 'Price', 'decimal', ['render_type' => 'money']],
            ] as $i => [$field, $label, $type, $extra]) {
                MetaParam::create($extra + [
                    'main_meta_id' => $line->id, 'order_number' => $i + 1, 'field_path' => $field, 'param_name' => $field,
                    'label_name' => $label, 'data_type' => $type, 'is_show' => true,
                ]);
            }

            $last = (int) MetaParam::where('main_meta_id', $form->id)->whereNull('parent_id')->max('order_number');
            MetaParam::where('main_meta_id', $form->id)->whereIn('field_path', ['appt_status', 'appointments_shown'])->delete();
            MetaParam::create([
                'main_meta_id' => $form->id, 'order_number' => $last + 1, 'field_path' => 'appt_status', 'param_name' => 'appt_status',
                'label_name' => 'Add appointments by status', 'data_type' => 'string', 'is_show' => true, 'render_type' => 'select',
                'json_config' => ['options' => self::STATUSES],
            ]);
            MetaParam::create([
                'main_meta_id' => $form->id, 'order_number' => $last + 2, 'field_path' => 'appointments_shown', 'param_name' => 'appointments_shown',
                'label_name' => 'Appointments added by status', 'data_type' => 'detail', 'is_show' => true, 'ref_meta_id' => $line->id,
                'json_config' => ['view_only' => true],
            ]);

            $script = (string) $form->event_expression_string;
            if (! str_contains($script, self::MARK)) {
                $form->update(['event_expression_string' => self::SCRIPT.$script]);
            }

            // Whoever may view the client form may view the list's columns.
            foreach (DB::table('meta_permissions')->where('meta_id', $form->id)->where('can_view', true)->pluck('role_id') as $role) {
                MetaPermission::updateOrCreate(['meta_id' => $line->id, 'role_id' => $role], ['can_view' => true, 'can_create' => false, 'can_edit' => false, 'can_delete' => false]);
            }
        });
    }

    public function down(): void
    {
        $form = Meta::where('code', self::FORM)->first();
        DB::transaction(function () use ($form) {
            if ($form) {
                MetaParam::where('main_meta_id', $form->id)->whereIn('field_path', ['appt_status', 'appointments_shown'])->delete();
                $script = str_replace(self::SCRIPT, '', (string) $form->event_expression_string);
                $form->update(['event_expression_string' => $script === '' ? null : $script]);
            }
            $line = Meta::where('code', self::LINE)->first();
            if ($line) {
                DB::table('meta_permissions')->where('meta_id', $line->id)->delete();
                MetaParam::where('main_meta_id', $line->id)->delete();
                $line->delete();
            }
        });
    }
};
