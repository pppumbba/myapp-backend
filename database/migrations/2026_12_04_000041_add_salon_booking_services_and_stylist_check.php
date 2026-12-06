<?php

use App\Models\Meta;
use App\Models\MetaParam;
use App\Models\MetaPermission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * New booking: sections, a start date and time side by side, several services per booking, and
 * a check that each stylist is free. A service line without a start time follows the one before it.
 *
 *  - salon_bookings gets start_date and start_time (starts_at is worked out from them by a
 *    trigger); service may be empty (staff bookings list services in lines; Make appointment
 *    writes their names into it).
 *  - salon_booking_items: a booking's services, each with stylist, an optional start time (blank:
 *    right after the services before it), length and price.
 *  - salon_crm_booking_form: sections Client / When / Services / Notes. Start date defaults to
 *    today (min today); start time beside it. A before-save script asks for at least one service
 *    and a start that hasn't passed; the event script warns while you pick when a stylist is busy
 *    (salon_stylist_busy get).
 *  - Make appointment makes one appointment per service line (website bookings, without lines,
 *    still make one from the booking).
 *  - The database refuses a requested or confirmed appointment that overlaps another of the same
 *    stylist (procedure salon_check_stylist_free, called by the appointment triggers), whichever
 *    way it is saved: booking, appointment form, calendar, stage queries.
 */
return new class extends Migration
{
    private const ACTIVE = "('requested', 'confirmed')";

    private const BUSY = <<<'SQL'
        SELECT a.id, a.stylist, a.service, c.name AS client,
               DATE_FORMAT(a.starts_at, '%H:%i') AS from_time, DATE_FORMAT(a.ends_at, '%H:%i') AS to_time
        FROM salon_appointments a
        JOIN salon_clients c ON c.id = a.client_id
        WHERE a.stylist = :stylist AND a.status IN ('requested', 'confirmed')
          AND a.id <> COALESCE(NULLIF(:appointment_id, ''), 0)
          AND a.starts_at < CAST(:starts_at AS DATETIME) + INTERVAL COALESCE(NULLIF(:duration_min, ''), 60) MINUTE
          AND a.ends_at > CAST(:starts_at AS DATETIME)
        ORDER BY a.starts_at
        LIMIT 1
        SQL;

    private const EVENT = <<<'JS'
        // While the date, time or services change: warn when a stylist is already booked then.
        if (field === 'start_date' || field === 'start_time' || detail === 'lines') {
          const day = get('start_date');
          const at = String(get('start_time') || '').slice(0, 5);
          if (day && at) {
            const pad = (n) => String(n).padStart(2, '0');
            const stamp = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}:00`;
            let next = new Date(`${day}T${at}`);
            const busy = [];
            let checked = 0;
            for (const line of lines('lines')) {
              const minutes = Number(line.duration_min) || 60;
              const starts = line.start_time ? new Date(`${day}T${String(line.start_time).slice(0, 5)}`) : next;
              if (line.stylist) {
                checked++;
                const taken = await run('salon_stylist_busy', { stylist: line.stylist, starts_at: stamp(starts), duration_min: minutes });
                if (taken.id) busy.push(`${line.stylist} is booked ${taken.from_time}–${taken.to_time} (${taken.service}, ${taken.client})`);
              }
              next = new Date(starts.getTime() + minutes * 60000); // the next one follows this one
            }
            // A note stays until the next one, so say it when they are free too.
            if (busy.length) message(busy.join('. ') + '. Pick another time or stylist.');
            else if (checked) message(checked === 1 ? 'The stylist is free then.' : 'The stylists are free then.');
          }
        }
        JS;

    private const BEFORE_SAVE = <<<'JS'
        // A booking needs at least one service and a start that hasn't passed.
        if (!lines('lines').length) error('Add at least one service.');
        const day = get('start_date');
        const at = String(get('start_time') || '').slice(0, 5);
        if (day && at && new Date(`${day}T${at}`) < new Date()) error('That start time has passed. Pick a later one.');
        JS;

    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql' || ! Schema::hasTable('salon_bookings')) {
            return;
        }

        // Safe to run again: the columns and table are only added when missing.
        if (! Schema::hasColumn('salon_bookings', 'start_date')) {
            Schema::table('salon_bookings', function (Blueprint $table) {
                $table->date('start_date')->nullable()->after('preferred_time');
                $table->time('start_time')->nullable()->after('start_date');
                $table->string('service')->nullable()->change();
            });
        }
        if (! Schema::hasTable('salon_booking_items')) {
            Schema::create('salon_booking_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('booking_id')->constrained('salon_bookings')->cascadeOnDelete();
                $table->string('service');
                $table->string('stylist')->nullable();
                $table->time('start_time')->nullable();
                $table->unsignedSmallInteger('duration_min')->default(60);
                $table->decimal('price', 10, 2)->nullable();
                $table->timestamps();
            });
        }

        DB::unprepared('DROP TRIGGER IF EXISTS salon_bookings_starts');
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER salon_bookings_starts BEFORE INSERT ON salon_bookings FOR EACH ROW
            BEGIN
                IF NEW.start_date IS NOT NULL AND NEW.starts_at IS NULL THEN
                    SET NEW.starts_at = TIMESTAMP(NEW.start_date, COALESCE(NEW.start_time, '09:00:00'));
                END IF;
            END
            SQL);

        $active = self::ACTIVE;
        DB::unprepared('DROP PROCEDURE IF EXISTS salon_check_stylist_free');
        DB::unprepared(<<<SQL
            CREATE PROCEDURE salon_check_stylist_free(IN p_id BIGINT, IN p_stylist VARCHAR(255), IN p_status VARCHAR(255), IN p_starts DATETIME, IN p_ends DATETIME)
            BEGIN
                DECLARE msg VARCHAR(255);
                IF p_stylist IS NOT NULL AND p_stylist <> '' AND p_status IN {$active} THEN
                    SELECT CONCAT(p_stylist, ' is already booked ', DATE_FORMAT(a.starts_at, '%H:%i'), '–', DATE_FORMAT(a.ends_at, '%H:%i'),
                                  ' on ', DATE_FORMAT(a.starts_at, '%a %e %b'), ' (', a.service, '). Pick another time or stylist.')
                      INTO msg
                    FROM salon_appointments a
                    WHERE a.stylist = p_stylist AND a.status IN {$active} AND a.id <> COALESCE(p_id, 0)
                      AND a.starts_at < p_ends AND a.ends_at > p_starts
                    ORDER BY a.starts_at
                    LIMIT 1;
                    IF msg IS NOT NULL THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = msg;
                    END IF;
                END IF;
            END
            SQL);

        DB::unprepared('DROP TRIGGER IF EXISTS salon_appointments_ends_insert');
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER salon_appointments_ends_insert BEFORE INSERT ON salon_appointments FOR EACH ROW
            BEGIN
                SET NEW.ends_at = NEW.starts_at + INTERVAL COALESCE(NEW.duration_min, 60) MINUTE;
                CALL salon_check_stylist_free(NULL, NEW.stylist, NEW.status, NEW.starts_at, NEW.ends_at);
            END
            SQL);
        DB::unprepared('DROP TRIGGER IF EXISTS salon_appointments_ends_update');
        DB::unprepared(<<<SQL
            CREATE TRIGGER salon_appointments_ends_update BEFORE UPDATE ON salon_appointments FOR EACH ROW
            BEGIN
                SET NEW.ends_at = NEW.starts_at + INTERVAL COALESCE(NEW.duration_min, 60) MINUTE;
                IF NOT (NEW.starts_at <=> OLD.starts_at) THEN
                    SET NEW.reminder_sent_at = NULL, NEW.confirmation_sent_at = NULL;
                END IF;
                -- Only a change of stylist, time or length, or coming back from cancelled, is checked.
                IF NOT (NEW.stylist <=> OLD.stylist) OR NOT (NEW.starts_at <=> OLD.starts_at) OR NOT (NEW.ends_at <=> OLD.ends_at)
                   OR (NEW.status IN {$active} AND OLD.status NOT IN {$active}) THEN
                    CALL salon_check_stylist_free(NEW.id, NEW.stylist, NEW.status, NEW.starts_at, NEW.ends_at);
                END IF;
            END
            SQL);

        if (Meta::where('code', 'salon_crm_booking_form')->exists()) {
            DB::transaction(fn () => $this->metas());
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }
        DB::unprepared('DROP TRIGGER IF EXISTS salon_appointments_ends_insert');
        DB::unprepared('CREATE TRIGGER salon_appointments_ends_insert BEFORE INSERT ON salon_appointments FOR EACH ROW SET NEW.ends_at = NEW.starts_at + INTERVAL COALESCE(NEW.duration_min, 60) MINUTE');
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
        DB::unprepared('DROP PROCEDURE IF EXISTS salon_check_stylist_free');
        DB::unprepared('DROP TRIGGER IF EXISTS salon_bookings_starts');
        foreach (['salon_stylist_busy', 'salon_crm_booking_item_form'] as $code) {
            $id = DB::table('metas')->where('code', $code)->value('id');
            DB::table('meta_permissions')->where('meta_id', $id)->delete();
            DB::table('meta_params')->where('main_meta_id', $id)->delete();
            DB::table('metas')->where('id', $id)->delete();
        }
        Schema::dropIfExists('salon_booking_items');
        Schema::table('salon_bookings', fn (Blueprint $table) => $table->dropColumn(['start_date', 'start_time']));
    }

    private function metas(): void
    {
        $types = DB::table('meta_types')->pluck('id', 'code');
        $services = Meta::where('code', 'salon_crm_services_lookup')->value('id');
        $stylists = Meta::where('code', 'salon_crm_stylists_lookup')->value('id');
        $clients = Meta::where('code', 'salon_crm_clients_lookup')->value('id');
        $lookup = fn (int $meta, string $display, ?string $value, array $extra = []) => $extra + [
            'is_select' => true, 'ref_meta_id' => $meta, 'render_type' => 'lookup', 'display_field' => $display, 'value_field' => $value,
        ];

        // A booking's services.
        $item = Meta::updateOrCreate(['code' => 'salon_crm_booking_item_form'], [
            'name' => 'Booking service', 'type_id' => $types['form'], 'table_name' => 'salon_booking_items', 'is_active' => true,
            'description' => 'One service of a booking. A blank start time means right after the services before it.',
        ]);
        $this->params($item, [
            ['id', 'ID', 'integer', ['is_primary' => true, 'is_show' => false]],
            ['booking_id', 'Booking', 'integer', ['is_show' => false]],
            ['service', 'Service', 'string', $lookup($services, 'name', 'name', ['is_required' => true, 'json_config' => ['fill' => ['duration_min' => 'duration_min', 'price' => 'price']]])],
            ['stylist', 'Stylist', 'string', $lookup($stylists, 'name', 'name')],
            ['start_time', 'Starts (blank: after the one before)', 'time'],
            ['duration_min', 'Minutes', 'integer', ['is_required' => true, 'default_value' => '60', 'min_value' => '5']],
            ['price', 'Price', 'decimal', ['render_type' => 'money']],
        ]);

        // Is a stylist free? For the form's warning while picking.
        $busy = Meta::updateOrCreate(['code' => 'salon_stylist_busy'], [
            'name' => 'Stylist busy', 'type_id' => $types['get'], 'is_active' => true, 'query_string' => self::BUSY,
            'description' => 'The requested or confirmed appointment of this stylist that overlaps this time, if any.',
        ]);
        $this->params($busy, [
            ['stylist', 'Stylist', 'string'],
            ['starts_at', 'Starts', 'datetime'],
            ['duration_min', 'Minutes', 'integer'],
            ['appointment_id', 'Except appointment', 'integer'],
        ]);

        // The form, in sections.
        $form = Meta::where('code', 'salon_crm_booking_form')->first();
        $group = fn (string $name, array $extra = []) => array_replace_recursive($extra, ['json_config' => ['group' => $name]]);
        $this->params($form, [
            ['id', 'ID', 'integer', ['is_primary' => true, 'is_show' => false]],
            ['phone', 'Phone', 'string', $group('Client', ['is_required' => true, 'json_config' => ['event_on' => 'blur']])],
            ['email', 'Email', 'string', $group('Client', ['render_type' => 'email', 'json_config' => ['event_on' => 'blur']])],
            ['client_id', 'Client (found from the phone or email, or pick one)', 'integer', $group('Client', $lookup($clients, 'label', null, ['json_config' => ['fill' => ['name' => 'name', 'phone' => 'phone', 'email' => 'email']]]))],
            ['name', 'Client name', 'string', $group('Client', ['is_required' => true])],
            ['channel', 'Booked by', 'string', $group('Client', ['render_type' => 'select', 'is_required' => true, 'default_value' => 'phone', 'json_config' => ['options' => ['phone', 'walk-in', 'instagram']]])],
            ['start_date', 'Start date', 'date', $group('When', ['is_required' => true, 'default_value' => '{today}', 'min_value' => 'today'])],
            ['start_time', 'Start time', 'time', $group('When', ['is_required' => true])],
            ['location', 'Studio', 'string', $group('When', ['render_type' => 'select', 'is_required' => true, 'default_value' => 'Canal Street', 'json_config' => ['options' => ['Canal Street', 'Hillside']]])],
            ['lines', 'One line per service', 'detail', $group('Services', ['ref_meta_id' => $item->id, 'json_config' => ['foreign_key' => 'booking_id', 'amount' => ['price']]])],
            ['notes', 'Notes', 'string', $group('Notes', ['render_type' => 'textarea'])],
        ]);
        $form->update([
            'json_config' => array_merge($form->json_config ?? [], ['layout' => 'sections']),
            'event_expression_string' => $this->clientScript($form).self::EVENT,
            'before_save_expression_string' => self::BEFORE_SAVE,
            'description' => 'A booking taken by phone or at the desk: who, when, and one or more services. A known client fills in from the phone or email.',
        ]);

        // Make appointment: one per service line; a booking without lines (the website's) makes one.
        $active = self::ACTIVE;
        Meta::where('code', 'salon_make_appointment')->update(['query_string' => <<<'SQL'
            INSERT INTO salon_appointments (client_id, service, studio, stylist, starts_at, duration_min, price, status, source, booking_id, notes, created_at, updated_at)
            SELECT b.client_id, b.service, b.location, NULLIF(b.stylist, 'No preference'),
                   COALESCE(b.starts_at, TIMESTAMP(COALESCE(b.preferred_date, CURDATE()),
                       CASE b.preferred_time WHEN 'Morning' THEN '10:00:00' WHEN 'Afternoon' THEN '14:00:00' ELSE '18:00:00' END)),
                   COALESCE(s.duration_min, 60), s.price,
                   IF(b.channel = 'website', 'requested', 'confirmed'),
                   b.channel, b.id, b.notes, NOW(), NOW()
            FROM salon_bookings b
            LEFT JOIN salon_services s ON s.name = b.service
            WHERE b.id = :booking_id AND b.client_id IS NOT NULL AND b.service IS NOT NULL
              AND NOT EXISTS (SELECT 1 FROM salon_booking_items i WHERE i.booking_id = b.id)
              AND NOT EXISTS (SELECT 1 FROM salon_appointments a WHERE a.booking_id = b.id);

            INSERT INTO salon_appointments (client_id, service, studio, stylist, starts_at, duration_min, price, status, source, booking_id, notes, created_at, updated_at)
            SELECT b.client_id, i.service, b.location, NULLIF(i.stylist, ''),
                   -- Its own time, or right after the one before: from the last earlier line with a time
                   -- (else the booking's start), plus the lengths of the lines from there on.
                   COALESCE(TIMESTAMP(b.start_date, i.start_time),
                            COALESCE(TIMESTAMP(b.start_date, (SELECT p.start_time FROM salon_booking_items p WHERE p.id = (
                                         SELECT MAX(q.id) FROM salon_booking_items q WHERE q.booking_id = b.id AND q.id < i.id AND q.start_time IS NOT NULL))),
                                     b.starts_at)
                            + INTERVAL (SELECT COALESCE(SUM(p.duration_min), 0) FROM salon_booking_items p
                                        WHERE p.booking_id = b.id AND p.id < i.id AND p.id >= COALESCE((
                                            SELECT MAX(q.id) FROM salon_booking_items q WHERE q.booking_id = b.id AND q.id < i.id AND q.start_time IS NOT NULL), 0)) MINUTE),
                   COALESCE(i.duration_min, s.duration_min, 60), COALESCE(i.price, s.price),
                   IF(b.channel = 'website', 'requested', 'confirmed'),
                   b.channel, b.id, b.notes, NOW(), NOW()
            FROM salon_booking_items i
            JOIN salon_bookings b ON b.id = i.booking_id
            LEFT JOIN salon_services s ON s.name = i.service
            WHERE b.id = :booking_id AND b.client_id IS NOT NULL
              AND NOT EXISTS (SELECT 1 FROM salon_appointments a WHERE a.booking_id = b.id)
            ORDER BY i.id;

            UPDATE salon_bookings b
            SET b.service = (SELECT GROUP_CONCAT(i.service ORDER BY i.id SEPARATOR ', ') FROM salon_booking_items i WHERE i.booking_id = b.id),
                b.stylist = (SELECT GROUP_CONCAT(DISTINCT i.stylist ORDER BY i.stylist SEPARATOR ', ') FROM salon_booking_items i WHERE i.booking_id = b.id)
            WHERE b.id = :booking_id AND b.service IS NULL
            SQL,
            'description' => 'Makes the booking\'s appointments: one per service (website bookings: one). Confirmed for staff bookings, requested from the website.',
        ]);

        $role = Role::where('code', 'salon_staff')->first();
        if ($role) {
            foreach ([$item, $busy] as $meta) {
                MetaPermission::updateOrCreate(['meta_id' => $meta->id, 'role_id' => $role->id], ['can_view' => true, 'can_create' => $meta->is($item), 'can_edit' => $meta->is($item), 'can_delete' => $meta->is($item)]);
            }
        }
    }

    /** The client lookup part of the event script (000039), kept in front of the stylist check. */
    private function clientScript(Meta $form): string
    {
        $script = (string) $form->event_expression_string;
        $cut = strpos($script, '// While the date, time or services change');

        return rtrim($cut === false ? $script : substr($script, 0, $cut))."\n\n";
    }

    /** Replaces a meta's params with these rows: [field, label, type, extra]. */
    private function params(Meta $meta, array $rows): void
    {
        MetaParam::where('main_meta_id', $meta->id)->delete();
        foreach ($rows as $i => $row) {
            [$field, $label, $type] = $row;
            $extra = $row[3] ?? [];
            MetaParam::create(array_filter($extra, fn ($v) => $v !== null) + [
                'main_meta_id' => $meta->id, 'order_number' => $i + 1, 'field_path' => $field, 'param_name' => $field,
                'label_name' => $label, 'data_type' => $type, 'is_show' => $extra['is_show'] ?? true,
            ]);
        }
    }
};
