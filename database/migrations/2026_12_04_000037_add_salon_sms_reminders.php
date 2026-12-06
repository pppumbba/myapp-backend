<?php

use App\Models\Meta;
use App\Models\MetaAction;
use App\Models\MetaParam;
use App\Models\MetaPermission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Text reminders for salon appointments, built on the sms_messages outbox (2026_12_04_000036).
 *
 *  - Setup > Settings: reminders on/off, how many hours before, and the text with {name},
 *    {service}, {studio}, {stylist}, {date}, {time}.
 *  - Clients: "Text reminders" (sms_ok), on unless the client says no.
 *  - salon_crm_reminders_due (grid): confirmed appointments starting within those hours, not
 *    reminded yet, whose client has a phone and takes texts.
 *  - salon_text_reminder (stage query, appointment_id): queues the text (to +country code and
 *    the phone key; send_before = the start, so a late one expires) and stamps
 *    reminder_sent_at. The schedule every_five_minutes runs it for every row of the grid;
 *    "Text reminder" on the appointment grids sends one now.
 *  - Moving an appointment to another time clears reminder_sent_at (salon_appointments_ends_update),
 *    so the client is reminded of the new time.
 *  - Setup > Text messages: what was sent, failed or expired, with Send again for failed ones.
 *
 * Nothing goes out unless `php artisan schedule:work` (or schedule:run from cron) runs; with
 * SMS_DRIVER=log the texts land in the Laravel log.
 */
return new class extends Migration
{
    private const TEXT = 'Hi {name}, a reminder of your {service} at Juniper Row {studio} on {date} at {time}. To change it, call us on 555 0100.';

    private const APPOINTMENT_GRIDS = ['salon_crm_appointments_grid', 'salon_crm_today_grid', 'salon_crm_to_confirm_grid', 'salon_crm_client_appointments_grid'];

    /** The salon's settings row, joined as s. */
    private const SETTINGS = 'JOIN salon_settings s ON s.id = (SELECT MIN(x.id) FROM salon_settings x)';

    /** @var array<string, int> */
    private array $types = [];

    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql' || ! Schema::hasTable('salon_settings') || ! Schema::hasTable('sms_messages')) {
            return;
        }

        Schema::table('salon_settings', function (Blueprint $table) {
            $table->boolean('reminders_on')->default(true);
            $table->unsignedSmallInteger('reminder_hours')->default(24);
            $table->text('reminder_text')->nullable();
        });
        DB::table('salon_settings')->update(['reminder_text' => self::TEXT]);
        Schema::table('salon_clients', function (Blueprint $table) {
            $table->boolean('sms_ok')->default(true)->after('marketing_ok');
        });
        Schema::table('salon_appointments', function (Blueprint $table) {
            $table->dateTime('reminder_sent_at')->nullable()->after('status');
        });

        DB::unprepared('DROP TRIGGER IF EXISTS salon_appointments_ends_update');
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER salon_appointments_ends_update BEFORE UPDATE ON salon_appointments FOR EACH ROW
            BEGIN
                SET NEW.ends_at = NEW.starts_at + INTERVAL COALESCE(NEW.duration_min, 60) MINUTE;
                IF NOT (NEW.starts_at <=> OLD.starts_at) THEN
                    SET NEW.reminder_sent_at = NULL;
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
        $ids = DB::table('metas')->whereIn('code', ['salon_crm_reminders_due', 'salon_text_reminder', 'salon_crm_sms_grid', 'salon_sms_send_again'])->pluck('id');
        DB::table('meta_schedules')->whereIn('process_id', $ids)->orWhereIn('view_id', $ids)->delete();
        DB::table('meta_actions')->whereIn('grid_meta_id', $ids)->orWhereIn('form_meta_id', $ids)->delete();
        DB::table('meta_permissions')->whereIn('meta_id', $ids)->delete();
        DB::table('meta_params')->whereIn('main_meta_id', $ids)->orWhereIn('ref_meta_id', $ids)->delete();
        DB::table('metas')->whereIn('id', $ids)->delete();
        DB::table('meta_params')->whereIn('field_path', ['reminders_on', 'reminder_hours', 'reminder_text', 'sms_ok', 'reminder_sent_at'])
            ->whereIn('main_meta_id', DB::table('metas')->where('code', 'like', 'salon\_crm\_%')->pluck('id'))->delete();
        Schema::table('salon_appointments', fn (Blueprint $table) => $table->dropColumn('reminder_sent_at'));
        Schema::table('salon_clients', fn (Blueprint $table) => $table->dropColumn('sms_ok'));
        Schema::table('salon_settings', fn (Blueprint $table) => $table->dropColumn(['reminders_on', 'reminder_hours', 'reminder_text']));
    }

    private function metas(): void
    {
        $settings = self::SETTINGS;
        $due = $this->meta('salon_crm_reminders_due', 'Reminders due', 'datagrid', null,
            'Confirmed appointments starting within the reminder hours (Setup > Settings) that have not had a text yet.',
            ['row_numbers' => true, 'sort' => [['field' => 'starts_at', 'dir' => 'asc']]], <<<SQL
                SELECT a.id, a.id AS appointment_id, c.name AS client_name, c.phone, a.service, a.studio, a.stylist, a.starts_at
                FROM salon_appointments a
                JOIN salon_clients c ON c.id = a.client_id
                {$settings}
                WHERE s.reminders_on = 1 AND a.status = 'confirmed' AND a.reminder_sent_at IS NULL
                  AND c.sms_ok = 1 AND c.phone_key IS NOT NULL
                  AND a.starts_at > NOW() AND a.starts_at <= NOW() + INTERVAL s.reminder_hours HOUR
                SQL);
        $this->params($due, [
            ['id', 'ID', 'integer', ['is_primary' => true, 'is_show' => false]],
            ['appointment_id', 'Appointment', 'integer', ['is_show' => false]],
            ['starts_at', 'When', 'datetime', []],
            ['client_name', 'Client', 'string', ['is_criteria' => true, 'is_label' => true]],
            ['phone', 'Phone', 'string', []],
            ['service', 'Service', 'string', []],
            ['studio', 'Studio', 'string', []],
            ['stylist', 'Stylist', 'string', []],
        ]);

        $send = $this->meta('salon_text_reminder', 'Text reminder', 'stage_query', 'sms_messages',
            'Queues a text reminding the client of the appointment, in the words set in Setup > Settings. An appointment is texted once, until it moves to another time.',
            null, <<<SQL
                INSERT INTO sms_messages (to_number, body, status, send_before, source, record_table, record_id, created_at, updated_at)
                SELECT IF(LEFT(c.phone_key, 1) = '+', c.phone_key, CONCAT('+', s.country_code, c.phone_key)),
                       REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(s.reminder_text, ''),
                           '{name}', SUBSTRING_INDEX(TRIM(c.name), ' ', 1)), '{service}', a.service), '{studio}', a.studio),
                           '{stylist}', COALESCE(a.stylist, 'your stylist')), '{date}', DATE_FORMAT(a.starts_at, '%a %e %b')),
                           '{time}', DATE_FORMAT(a.starts_at, '%H:%i')),
                       'queued', a.starts_at, 'salon_reminder', 'salon_appointments', a.id, NOW(), NOW()
                FROM salon_appointments a
                JOIN salon_clients c ON c.id = a.client_id
                {$settings}
                WHERE a.id = :appointment_id AND a.reminder_sent_at IS NULL AND a.status IN ('requested', 'confirmed')
                  AND a.starts_at > NOW() AND c.sms_ok = 1 AND c.phone_key IS NOT NULL AND COALESCE(s.reminder_text, '') <> '';

                UPDATE salon_appointments a
                JOIN salon_clients c ON c.id = a.client_id
                {$settings}
                SET a.reminder_sent_at = NOW()
                WHERE a.id = :appointment_id AND a.reminder_sent_at IS NULL AND a.status IN ('requested', 'confirmed')
                  AND a.starts_at > NOW() AND c.sms_ok = 1 AND c.phone_key IS NOT NULL AND COALESCE(s.reminder_text, '') <> ''
                SQL);
        $this->params($send, [['appointment_id', 'Appointment', 'integer', ['is_required' => true, 'is_show' => false]]]);

        // Every five minutes, a text for each appointment the grid lists.
        $schedule = DB::table('schedules')->where('code', 'every_five_minutes')->value('id')
            ?? DB::table('schedules')->insertGetId(['code' => 'every_five_minutes', 'name' => 'Every five minutes', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('meta_schedules')->where('process_id', $send->id)->delete();
        DB::table('meta_schedules')->insert(['schedule_id' => $schedule, 'process_id' => $send->id, 'view_id' => $due->id, 'created_at' => now(), 'updated_at' => now()]);

        $this->appointmentGrids($send);
        $this->settingsAndClients();
        $log = $this->textLog();
        $this->menu($due, $log);

        $role = Role::where('code', 'salon_staff')->first();
        if ($role) {
            $view = ['can_view' => true, 'can_create' => false, 'can_edit' => false, 'can_delete' => false];
            foreach ([$due, $log] as $meta) {
                MetaPermission::updateOrCreate(['meta_id' => $meta->id, 'role_id' => $role->id], $view);
            }
            MetaPermission::updateOrCreate(['meta_id' => $send->id, 'role_id' => $role->id], ['can_edit' => true] + $view);
        }
    }

    /** The appointment grids show when the reminder went and get a Text reminder button. */
    private function appointmentGrids(Meta $send): void
    {
        foreach (Meta::whereIn('code', self::APPOINTMENT_GRIDS)->get() as $grid) {
            $sql = (string) $grid->query_string;
            if (! str_contains($sql, 'a.reminder_sent_at')) {
                $grid->update(['query_string' => str_replace('a.status, a.source,', 'a.status, a.reminder_sent_at, a.source,', $sql)]);
            }
            MetaParam::where('main_meta_id', $grid->id)->where('field_path', 'reminder_sent_at')->delete();
            $after = (int) MetaParam::where('main_meta_id', $grid->id)->where('field_path', 'status')->value('order_number');
            MetaParam::where('main_meta_id', $grid->id)->where('order_number', '>', $after)->increment('order_number');
            MetaParam::create([
                'main_meta_id' => $grid->id, 'order_number' => $after + 1, 'field_path' => 'reminder_sent_at', 'param_name' => 'reminder_sent_at',
                'label_name' => 'Reminder texted', 'data_type' => 'datetime', 'is_show' => true,
            ]);

            MetaAction::where('grid_meta_id', $grid->id)->where('form_meta_id', $send->id)->delete();
            MetaAction::create([
                'grid_meta_id' => $grid->id, 'action' => 'stage_query', 'label' => 'Text reminder', 'icon_cls' => 'upload', 'form_meta_id' => $send->id,
                'needs_row' => true, 'show_in_row' => false, 'order_number' => 20, 'json_config' => ['params' => ['appointment_id' => 'id']],
            ]);
        }
    }

    private function settingsAndClients(): void
    {
        $rows = [
            ['reminders_on', 'Text appointment reminders', 'boolean', ['default_value' => '1']],
            ['reminder_hours', 'Hours before the appointment', 'integer', ['is_required' => true, 'default_value' => '24', 'min_value' => '1', 'max_value' => '168']],
            ['reminder_text', 'Reminder text ({name} {service} {studio} {stylist} {date} {time})', 'string', ['render_type' => 'textarea', 'default_value' => self::TEXT]],
        ];
        foreach (Meta::whereIn('code', ['salon_crm_settings_form', 'salon_crm_settings_grid'])->get() as $meta) {
            $this->append($meta, $meta->code === 'salon_crm_settings_grid' ? array_slice($rows, 0, 2) : $rows);
        }
        foreach (Meta::whereIn('code', ['salon_crm_client_form', 'salon_crm_clients_grid'])->get() as $meta) {
            $this->append($meta, [['sms_ok', 'Text reminders', 'boolean', $meta->code === 'salon_crm_client_form' ? ['default_value' => '1'] : ['is_criteria' => true]]]);
            if ($meta->code === 'salon_crm_clients_grid' && ! str_contains((string) $meta->query_string, 'c.sms_ok')) {
                $meta->update(['query_string' => str_replace('c.marketing_ok,', 'c.marketing_ok, c.sms_ok,', (string) $meta->query_string)]);
            }
        }
    }

    /** Setup > Text messages, with Send again for failed ones. */
    private function textLog(): Meta
    {
        $again = $this->meta('salon_sms_send_again', 'Send again', 'stage_query', 'sms_messages', 'Puts a failed text back in the queue.', null,
            "UPDATE sms_messages SET status = 'queued', attempts = 0, error = NULL, updated_at = NOW() WHERE id = :message_id AND status = 'failed' AND (send_before IS NULL OR send_before > NOW())");
        $this->params($again, [['message_id', 'Message', 'integer', ['is_required' => true, 'is_show' => false]]]);

        $log = $this->meta('salon_crm_sms_grid', 'Text messages', 'datagrid', null, 'Texts sent to clients: queued, sent, failed (with why) or expired.',
            ['row_numbers' => true, 'filter_layout' => 'sidebar', 'sort' => [['field' => 'created_at', 'dir' => 'desc']]], <<<'SQL'
                SELECT m.id, m.created_at, c.name AS client_name, m.to_number, m.body, m.status, m.sent_at, m.attempts, m.error
                FROM sms_messages m
                LEFT JOIN salon_appointments a ON m.record_table = 'salon_appointments' AND a.id = m.record_id
                LEFT JOIN salon_clients c ON c.id = a.client_id
                SQL);
        $this->params($log, [
            ['id', 'ID', 'integer', ['is_primary' => true, 'is_show' => false]],
            ['created_at', 'Queued', 'datetime', []],
            ['client_name', 'Client', 'string', ['is_criteria' => true, 'is_label' => true]],
            ['to_number', 'To', 'string', ['is_criteria' => true]],
            ['body', 'Text', 'string', []],
            ['status', 'Status', 'string', ['is_criteria' => true, 'render_type' => 'select', 'json_config' => ['options' => ['queued', 'sending', 'sent', 'failed', 'expired']]]],
            ['sent_at', 'Sent', 'datetime', []],
            ['attempts', 'Tries', 'integer', []],
            ['error', 'Why it failed', 'string', []],
        ]);
        MetaAction::where('grid_meta_id', $log->id)->delete();
        MetaAction::create([
            'grid_meta_id' => $log->id, 'action' => 'stage_query', 'label' => 'Send again', 'icon_cls' => 'upload', 'form_meta_id' => $again->id,
            'needs_row' => true, 'show_in_row' => true, 'order_number' => 1, 'json_config' => ['params' => ['message_id' => 'id']],
        ]);

        return $log;
    }

    /** "Reminders due" and "Text messages" at the end of Setup. */
    private function menu(Meta $due, Meta $log): void
    {
        $app = Meta::where('code', 'salon_crm_app')->firstOrFail();
        $setup = MetaParam::where('main_meta_id', $app->id)->whereNull('parent_id')->where('field_path', 'setup')->first();
        if (! $setup) {
            return;
        }
        MetaParam::where('parent_id', $setup->id)->whereIn('field_path', ['reminders_due', 'texts'])->delete();
        $order = (int) MetaParam::where('parent_id', $setup->id)->max('order_number');
        foreach ([['reminders_due', 'Reminders due', $due], ['texts', 'Text messages', $log]] as $i => [$field, $label, $meta]) {
            MetaParam::create([
                'main_meta_id' => $app->id, 'parent_id' => $setup->id, 'order_number' => $order + $i + 1, 'field_path' => $field, 'param_name' => $field,
                'label_name' => $label, 'data_type' => 'string', 'ref_meta_id' => $meta->id, 'is_show' => true,
            ]);
        }
    }

    /** Adds params at the end of a meta's list, replacing any with the same field. */
    private function append(Meta $meta, array $rows): void
    {
        MetaParam::where('main_meta_id', $meta->id)->whereIn('field_path', array_column($rows, 0))->delete();
        $order = (int) MetaParam::where('main_meta_id', $meta->id)->max('order_number');
        foreach ($rows as $i => [$field, $label, $type, $extra]) {
            MetaParam::create($extra + [
                'main_meta_id' => $meta->id, 'order_number' => $order + $i + 1, 'field_path' => $field, 'param_name' => $field,
                'label_name' => $label, 'data_type' => $type, 'is_show' => true,
            ]);
        }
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
                'main_meta_id' => $meta->id, 'order_number' => $i + 1, 'field_path' => $field, 'param_name' => $field,
                'label_name' => $label, 'data_type' => $type, 'is_show' => true,
            ]);
        }
    }
};
