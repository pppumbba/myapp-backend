<?php

use App\Models\Meta;
use App\Models\MetaParam;
use App\Models\MetaPermission;
use App\Models\MetaProcessBehaviour;
use App\Models\MetaProcessTransition;
use App\Models\MetaProcessWorkflow;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A text when an appointment is confirmed (outbox: 2026_12_04_000036).
 *
 *  - Setup > Settings: confirmation texts on/off and their words ({name} {service} {studio}
 *    {stylist} {date} {time}).
 *  - salon_text_confirmation (stage query; appointment_id or booking_id): queues the text for a
 *    confirmed, future appointment once (confirmation_sent_at). When the appointment is already
 *    inside the reminder window, it also counts as the reminder, so the client is not texted twice.
 *  - Sent from every way an appointment gets confirmed:
 *      the Confirm button (salon_crm_confirm runs the same statements after confirming);
 *      a staff booking (a third step in its process flow; website requests stay requested);
 *      saving the appointment form as confirmed (its after-save script: run('salon_text_confirmation', ...)).
 *  - Moving the appointment to another time clears confirmation_sent_at with reminder_sent_at,
 *    so saving it again confirms the new time.
 */
return new class extends Migration
{
    private const TEXT = 'Hi {name}, your {service} at Juniper Row {studio} is confirmed for {date} at {time}. See you then!';

    /** Which appointments: confirmed, coming, not texted yet, client takes texts. Uses a, c, s. */
    private const WHO = <<<'SQL'
        a.status = 'confirmed' AND a.confirmation_sent_at IS NULL AND a.starts_at > NOW()
          AND s.confirm_texts_on = 1 AND COALESCE(s.confirm_text, '') <> '' AND c.sms_ok = 1 AND c.phone_key IS NOT NULL
        SQL;

    private const SCRIPT = <<<'JS'
        // Text the client when the appointment is saved as confirmed (once; again after it moves).
        if (get('status') === 'confirmed' && row && row.id) {
          const sent = await run('salon_text_confirmation', { appointment_id: row.id }, 'affected');
          if (sent > 0) message('A confirmation text is on its way to the client.');
        }
        JS;

    /** @var array<string, int> */
    private array $types = [];

    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql' || ! Schema::hasColumn('salon_settings', 'reminder_text')) {
            return;
        }
        Schema::table('salon_settings', function (Blueprint $table) {
            $table->boolean('confirm_texts_on')->default(true);
            $table->text('confirm_text')->nullable();
        });
        DB::table('salon_settings')->update(['confirm_text' => self::TEXT]);
        Schema::table('salon_appointments', function (Blueprint $table) {
            $table->dateTime('confirmation_sent_at')->nullable()->after('reminder_sent_at');
        });

        DB::unprepared('DROP TRIGGER IF EXISTS salon_appointments_ends_update');
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER salon_appointments_ends_update BEFORE UPDATE ON salon_appointments FOR EACH ROW
            BEGIN
                SET NEW.ends_at = NEW.starts_at + INTERVAL COALESCE(NEW.duration_min, 60) MINUTE;
                IF NOT (NEW.starts_at <=> OLD.starts_at) THEN
                    SET NEW.reminder_sent_at = NULL, NEW.confirmation_sent_at = NULL;
                END IF;
            END
            SQL);

        if (! Meta::where('code', 'salon_crm_app')->exists()) {
            return;
        }
        $this->types = DB::table('meta_types')->pluck('id', 'code')->all();
        DB::transaction(fn () => $this->metas());
    }

    public function down(): void
    {
        $id = DB::table('metas')->where('code', 'salon_text_confirmation')->value('id');
        if ($id) {
            $flows = DB::table('meta_process_workflow')->where('process_id', $id)->pluck('id');
            DB::table('meta_process_behaviour')->whereIn('workflow_id', $flows)->delete();
            DB::table('meta_process_transition')->whereIn('target_id', $flows)->delete();
            DB::table('meta_process_workflow')->whereIn('id', $flows)->delete();
            DB::table('meta_permissions')->where('meta_id', $id)->delete();
            DB::table('meta_params')->where('main_meta_id', $id)->delete();
            DB::table('metas')->where('id', $id)->delete();
        }
        DB::table('metas')->where('code', 'salon_crm_appointment_form')->update(['after_save_expression_string' => null]);
        Schema::table('salon_appointments', fn (Blueprint $table) => $table->dropColumn('confirmation_sent_at'));
        Schema::table('salon_settings', fn (Blueprint $table) => $table->dropColumn(['confirm_texts_on', 'confirm_text']));
    }

    /** The statements that queue the text and stamp the appointment, for appointments matching $where. */
    private function textSql(string $where): string
    {
        $who = self::WHO;
        $settings = 'JOIN salon_settings s ON s.id = (SELECT MIN(x.id) FROM salon_settings x)';

        return <<<SQL
            INSERT INTO sms_messages (to_number, body, status, send_before, source, record_table, record_id, created_at, updated_at)
            SELECT IF(LEFT(c.phone_key, 1) = '+', c.phone_key, CONCAT('+', s.country_code, c.phone_key)),
                   REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(s.confirm_text,
                       '{name}', SUBSTRING_INDEX(TRIM(c.name), ' ', 1)), '{service}', a.service), '{studio}', a.studio),
                       '{stylist}', COALESCE(a.stylist, 'your stylist')), '{date}', DATE_FORMAT(a.starts_at, '%a %e %b')),
                       '{time}', DATE_FORMAT(a.starts_at, '%H:%i')),
                   'queued', a.starts_at, 'salon_confirmation', 'salon_appointments', a.id, NOW(), NOW()
            FROM salon_appointments a
            JOIN salon_clients c ON c.id = a.client_id
            {$settings}
            WHERE ({$where}) AND {$who};

            UPDATE salon_appointments a
            JOIN salon_clients c ON c.id = a.client_id
            {$settings}
            SET a.confirmation_sent_at = NOW(),
                a.reminder_sent_at = IF(a.starts_at <= NOW() + INTERVAL s.reminder_hours HOUR, COALESCE(a.reminder_sent_at, NOW()), a.reminder_sent_at)
            WHERE ({$where}) AND {$who}
            SQL;
    }

    private function metas(): void
    {
        $text = Meta::updateOrCreate(['code' => 'salon_text_confirmation'], [
            'name' => 'Text confirmation', 'type_id' => $this->types['stage_query'], 'table_name' => 'sms_messages', 'is_active' => true,
            'description' => 'Texts the client that the appointment is confirmed, once (again after it moves). Give the appointment, or the booking it came from.',
            'query_string' => $this->textSql('a.id = :appointment_id OR a.booking_id = :booking_id'),
        ]);
        MetaParam::where('main_meta_id', $text->id)->delete();
        foreach ([['appointment_id', 'Appointment'], ['booking_id', 'Booking']] as $i => [$field, $label]) {
            MetaParam::create([
                'main_meta_id' => $text->id, 'order_number' => $i + 1, 'field_path' => $field, 'param_name' => $field,
                'label_name' => $label, 'data_type' => 'integer', 'is_show' => true,
            ]);
        }

        // The Confirm button: confirm, then text, in one go.
        $confirm = Meta::where('code', 'salon_crm_confirm')->first();
        if ($confirm) {
            $confirm->update([
                'query_string' => "UPDATE salon_appointments SET status = 'confirmed', updated_at = NOW() WHERE id = :appointment_id AND status IN ('requested');\n\n"
                    .$this->textSql('a.id = :appointment_id'),
                'description' => 'Marks a requested appointment as confirmed and texts the client (Setup > Settings).',
            ]);
        }

        // Staff bookings: a third step after Make appointment.
        $staff = Meta::where('code', 'salon_crm_booking_form')->first();
        $make = MetaProcessWorkflow::where('main_process_id', $staff?->id)->whereHas('process', fn ($q) => $q->where('code', 'salon_make_appointment'))->first();
        if ($staff && $make) {
            $old = MetaProcessWorkflow::where('main_process_id', $staff->id)->where('process_id', $text->id)->pluck('id');
            MetaProcessBehaviour::whereIn('workflow_id', $old)->delete();
            MetaProcessTransition::whereIn('target_id', $old)->delete();
            MetaProcessWorkflow::whereIn('id', $old)->delete();
            $step = MetaProcessWorkflow::create([
                'main_process_id' => $staff->id, 'process_id' => $text->id,
                'order_number' => (int) MetaProcessWorkflow::where('main_process_id', $staff->id)->max('order_number') + 1, 'pos_x' => 920, 'pos_y' => 40,
            ]);
            MetaProcessBehaviour::create(['workflow_id' => $step->id, 'source_path' => 'main.id', 'target_path' => 'booking_id']);
            MetaProcessTransition::create(['main_process_id' => $staff->id, 'source_id' => $make->id, 'target_id' => $step->id, 'criteria' => []]);
        }

        // The appointment form: its after-save script runs it.
        Meta::where('code', 'salon_crm_appointment_form')->update(['after_save_expression_string' => self::SCRIPT]);

        // Settings: on/off and the words.
        $rows = [
            ['confirm_texts_on', 'Text when an appointment is confirmed', 'boolean', ['default_value' => '1']],
            ['confirm_text', 'Confirmation text ({name} {service} {studio} {stylist} {date} {time})', 'string', ['render_type' => 'textarea', 'default_value' => self::TEXT]],
        ];
        foreach (Meta::whereIn('code', ['salon_crm_settings_form', 'salon_crm_settings_grid'])->get() as $meta) {
            $use = $meta->code === 'salon_crm_settings_grid' ? array_slice($rows, 0, 1) : $rows;
            MetaParam::where('main_meta_id', $meta->id)->whereIn('field_path', array_column($use, 0))->delete();
            $order = (int) MetaParam::where('main_meta_id', $meta->id)->max('order_number');
            foreach ($use as $i => [$field, $label, $type, $extra]) {
                MetaParam::create($extra + [
                    'main_meta_id' => $meta->id, 'order_number' => $order + $i + 1, 'field_path' => $field, 'param_name' => $field,
                    'label_name' => $label, 'data_type' => $type, 'is_show' => true,
                ]);
            }
        }

        $role = Role::where('code', 'salon_staff')->first();
        if ($role) {
            MetaPermission::updateOrCreate(['meta_id' => $text->id, 'role_id' => $role->id], ['can_view' => true, 'can_create' => false, 'can_edit' => true, 'can_delete' => false]);
        }
    }
};
