<?php

use App\Models\Meta;
use App\Models\MetaParam;
use App\Models\MetaProcessBehaviour;
use App\Models\MetaProcessTransition;
use App\Models\MetaProcessWorkflow;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * What a salon booking does after it is saved, moved from database triggers into process
 * flows you can see and change on the forms' Process flow canvas:
 *
 *   Booking request (website) ─┐
 *   New booking (staff) ───────┴─> Find or add client ─> Make appointment
 *   Newsletter sign-up ─────────> Mark newsletter yes
 *
 *  - salon_find_or_add_client (stage query, booking_id): finds the client by email (any case),
 *    else by phone key (salon_phone_key: with or without the country code), else adds one;
 *    a merged client books the one it was merged into; fills in a missing phone or email;
 *    writes the client on the booking.
 *  - salon_make_appointment (stage query, booking_id): the appointment, with the service's
 *    length and price; website requests start requested, staff bookings confirmed.
 *  - salon_mark_newsletter (stage query, email): the client with that email agrees to the newsletter.
 *
 * Guests sending the website forms run these through the flow (Access::asFlowStep); the stage
 * queries themselves stay closed. Process flows run only when a form saves, so a row put into
 * salon_bookings any other way gets no client or appointment.
 *
 * Triggers kept, as they keep columns right on every save rather than run a business step:
 * salon_appointments ends_at, salon_clients phone_key, salon_settings rekey.
 */
return new class extends Migration
{
    /** The client a booking b belongs to: email first, then phone key; a merged one gives the one it went into. */
    private const MATCH = <<<'SQL'
        SELECT COALESCE(c.merged_into, c.id) FROM salon_clients c
        WHERE (NULLIF(TRIM(b.email), '') IS NOT NULL AND LOWER(c.email) = LOWER(TRIM(b.email)))
           OR (CHAR_LENGTH(salon_phone_key(b.phone)) >= 6 AND c.phone_key = salon_phone_key(b.phone))
        ORDER BY (LOWER(c.email) = LOWER(TRIM(b.email))) DESC, c.merged_into IS NULL DESC, c.id
        LIMIT 1
        SQL;

    /** @var array<string, int> */
    private array $types = [];

    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql' || ! Meta::where('code', 'salon_booking_form')->exists()) {
            return;
        }
        $this->types = DB::table('meta_types')->pluck('id', 'code')->all();
        $match = self::MATCH;

        DB::transaction(function () use ($match) {
            $find = $this->stageQuery('salon_find_or_add_client', 'Find or add client', 'salon_clients',
                'Finds the booking\'s client by email, else by phone (with or without the country code), else adds one, and writes the client on the booking.',
                <<<SQL
                    INSERT INTO salon_clients (name, email, phone, preferred_studio, preferred_stylist, source, created_at, updated_at)
                    SELECT b.name, NULLIF(TRIM(b.email), ''), NULLIF(TRIM(b.phone), ''), b.location, NULLIF(b.stylist, 'No preference'),
                           CASE b.channel WHEN 'website' THEN 'Website' WHEN 'walk-in' THEN 'Walk-in' WHEN 'instagram' THEN 'Instagram' ELSE 'Phone' END,
                           NOW(), NOW()
                    FROM salon_bookings b
                    WHERE b.id = :booking_id AND b.client_id IS NULL AND NOT EXISTS ({$match});

                    UPDATE salon_bookings b SET b.client_id = ({$match})
                    WHERE b.id = :booking_id AND b.client_id IS NULL;

                    UPDATE salon_clients c
                    JOIN salon_bookings b ON b.id = :booking_id AND b.client_id = c.id
                    SET c.email = COALESCE(c.email, NULLIF(TRIM(b.email), '')),
                        c.phone = COALESCE(c.phone, NULLIF(TRIM(b.phone), '')),
                        c.updated_at = NOW()
                    SQL,
                [['booking_id', 'Booking', 'integer']]);

            $make = $this->stageQuery('salon_make_appointment', 'Make appointment', 'salon_appointments',
                'Makes the booking\'s appointment with the service\'s length and price: requested when it came from the website, confirmed when staff took it.',
                <<<'SQL'
                    INSERT INTO salon_appointments (client_id, service, studio, stylist, starts_at, duration_min, price, status, source, booking_id, notes, created_at, updated_at)
                    SELECT b.client_id, b.service, b.location, NULLIF(b.stylist, 'No preference'),
                           COALESCE(b.starts_at, TIMESTAMP(COALESCE(b.preferred_date, CURDATE()),
                               CASE b.preferred_time WHEN 'Morning' THEN '10:00:00' WHEN 'Afternoon' THEN '14:00:00' ELSE '18:00:00' END)),
                           COALESCE(s.duration_min, 60), s.price,
                           IF(b.channel = 'website', 'requested', 'confirmed'),
                           b.channel, b.id, b.notes, NOW(), NOW()
                    FROM salon_bookings b
                    LEFT JOIN salon_services s ON s.name = b.service
                    WHERE b.id = :booking_id AND b.client_id IS NOT NULL
                      AND NOT EXISTS (SELECT 1 FROM salon_appointments a WHERE a.booking_id = b.id)
                    SQL,
                [['booking_id', 'Booking', 'integer']]);

            $mark = $this->stageQuery('salon_mark_newsletter', 'Mark newsletter yes', 'salon_clients',
                'The client with this email agrees to get the newsletter.',
                'UPDATE salon_clients SET marketing_ok = 1, updated_at = NOW() WHERE LOWER(email) = LOWER(TRIM(:email)) AND marketing_ok = 0',
                [['email', 'Email', 'string']]);

            foreach (['salon_booking_form', 'salon_crm_booking_form'] as $code) {
                $form = Meta::where('code', $code)->first();
                if ($form) {
                    $this->flow($form, [
                        'find' => ['process' => $find, 'map' => ['booking_id' => 'main.id'], 'at' => [320, 40]],
                        'make' => ['process' => $make, 'map' => ['booking_id' => 'main.id'], 'after' => 'find', 'at' => [620, 40]],
                    ]);
                }
            }
            $newsletter = Meta::where('code', 'salon_newsletter_form')->first();
            if ($newsletter) {
                $this->flow($newsletter, ['mark' => ['process' => $mark, 'map' => ['email' => 'main.email'], 'at' => [320, 40]]]);
            }
        });

        // Outside the transaction: DROP TRIGGER commits by itself.
        foreach (['salon_bookings_client', 'salon_bookings_appointment', 'salon_newsletter_marketing'] as $trigger) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
        }
    }

    public function down(): void
    {
        $ids = DB::table('metas')->whereIn('code', ['salon_find_or_add_client', 'salon_make_appointment', 'salon_mark_newsletter'])->pluck('id');
        $flows = DB::table('meta_process_workflow')->whereIn('process_id', $ids)->pluck('id');
        DB::table('meta_process_behaviour')->whereIn('workflow_id', $flows)->delete();
        DB::table('meta_process_transition')->whereIn('source_id', $flows)->orWhereIn('target_id', $flows)->delete();
        DB::table('meta_process_workflow')->whereIn('id', $flows)->delete();
        DB::table('meta_params')->whereIn('main_meta_id', $ids)->delete();
        DB::table('metas')->whereIn('id', $ids)->delete();
        // The booking triggers come back when 2026_12_04_000034 (and 000025 for the newsletter) run again.
    }

    private function stageQuery(string $code, string $name, string $table, string $description, string $sql, array $params): Meta
    {
        $meta = Meta::updateOrCreate(['code' => $code], [
            'name' => $name, 'type_id' => $this->types['stage_query'], 'table_name' => $table, 'description' => $description,
            'query_string' => $sql, 'is_active' => true,
        ]);
        MetaParam::where('main_meta_id', $meta->id)->delete();
        foreach ($params as $i => [$field, $label, $type]) {
            MetaParam::create([
                'main_meta_id' => $meta->id, 'order_number' => $i + 1, 'field_path' => $field, 'param_name' => $field,
                'label_name' => $label, 'data_type' => $type, 'is_required' => true, 'is_show' => true,
            ]);
        }

        return $meta;
    }

    /** Replaces a form's process flow (as in 2026_12_03_000024), with canvas positions. */
    private function flow(Meta $form, array $steps): void
    {
        $old = MetaProcessWorkflow::where('main_process_id', $form->id)->pluck('id');
        MetaProcessBehaviour::whereIn('workflow_id', $old)->delete();
        MetaProcessTransition::where('main_process_id', $form->id)->delete();
        MetaProcessWorkflow::where('main_process_id', $form->id)->delete();
        $ids = [];
        $order = 0;
        foreach ($steps as $key => $step) {
            $workflow = MetaProcessWorkflow::create([
                'main_process_id' => $form->id, 'process_id' => $step['process']->id, 'order_number' => ++$order,
                'pos_x' => $step['at'][0], 'pos_y' => $step['at'][1],
            ]);
            $ids[$key] = $workflow->id;
            foreach ($step['map'] as $target => $source) {
                MetaProcessBehaviour::create(['workflow_id' => $workflow->id, 'source_path' => $source, 'target_path' => $target]);
            }
        }
        foreach ($steps as $key => $step) {
            if (isset($step['after'])) {
                MetaProcessTransition::create(['main_process_id' => $form->id, 'source_id' => $ids[$step['after']], 'target_id' => $ids[$key], 'criteria' => []]);
            }
        }
        $form->update(['json_config' => ['process_main_at' => ['x' => 20, 'y' => 40]] + ($form->json_config ?? [])]);
    }
};
