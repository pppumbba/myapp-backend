<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tables of the Juniper Row salon CRM (metas: 2026_12_04_000026):
 *  - salon_clients: one row per client, with hair notes, allergies and how they found us;
 *  - salon_appointments: who, what, where, with whom and when, its price and status
 *    (requested, confirmed, completed, no_show, cancelled); ends_at follows starts_at + duration.
 *
 * Triggers tie the website in (MySQL/MariaDB only):
 *  - a booking request (salon_bookings) finds its client by email, or adds one, and becomes a
 *    requested appointment on the day asked for (morning 10:00, afternoon 14:00, evening 18:00);
 *  - a newsletter sign-up marks the client with that email as happy to get marketing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('salon_clients', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->nullable()->index();
            $table->string('phone')->nullable();
            $table->string('preferred_studio')->nullable();
            $table->string('preferred_stylist')->nullable();
            $table->date('birthday')->nullable();
            $table->string('source')->nullable();
            $table->boolean('marketing_ok')->default(false);
            $table->text('hair_notes')->nullable();
            $table->text('allergies')->nullable();
            $table->timestamps();
        });

        Schema::create('salon_appointments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained('salon_clients')->cascadeOnDelete();
            $table->string('service');
            $table->string('studio');
            $table->string('stylist')->nullable();
            $table->dateTime('starts_at')->index();
            $table->unsignedSmallInteger('duration_min')->default(60);
            $table->dateTime('ends_at')->nullable();
            $table->decimal('price', 10, 2)->nullable();
            $table->string('status')->default('requested')->index();
            $table->string('source')->default('phone');
            $table->unsignedBigInteger('booking_id')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::table('salon_bookings', function (Blueprint $table) {
            $table->unsignedBigInteger('client_id')->nullable()->after('id');
        });

        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        foreach (['INSERT', 'UPDATE'] as $event) {
            $name = 'salon_appointments_ends_'.strtolower($event);
            DB::unprepared("DROP TRIGGER IF EXISTS {$name}");
            DB::unprepared("CREATE TRIGGER {$name} BEFORE {$event} ON salon_appointments FOR EACH ROW
                SET NEW.ends_at = NEW.starts_at + INTERVAL COALESCE(NEW.duration_min, 60) MINUTE");
        }

        DB::unprepared('DROP TRIGGER IF EXISTS salon_bookings_client');
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER salon_bookings_client BEFORE INSERT ON salon_bookings FOR EACH ROW
            BEGIN
                DECLARE found_id BIGINT UNSIGNED DEFAULT NULL;
                SELECT c.id INTO found_id FROM salon_clients c WHERE c.email = NEW.email ORDER BY c.id LIMIT 1;
                IF found_id IS NULL THEN
                    INSERT INTO salon_clients (name, email, phone, preferred_studio, preferred_stylist, source, created_at, updated_at)
                    VALUES (NEW.name, NEW.email, NEW.phone, NEW.location, NULLIF(NEW.stylist, 'No preference'), 'Website', NOW(), NOW());
                    SET found_id = LAST_INSERT_ID();
                END IF;
                SET NEW.client_id = found_id;
            END
            SQL);

        DB::unprepared('DROP TRIGGER IF EXISTS salon_bookings_appointment');
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER salon_bookings_appointment AFTER INSERT ON salon_bookings FOR EACH ROW
                INSERT INTO salon_appointments (client_id, service, studio, stylist, starts_at, duration_min, status, source, booking_id, notes, created_at, updated_at)
                VALUES (NEW.client_id, NEW.service, NEW.location, NULLIF(NEW.stylist, 'No preference'),
                        TIMESTAMP(NEW.preferred_date, CASE NEW.preferred_time WHEN 'Morning' THEN '10:00:00' WHEN 'Afternoon' THEN '14:00:00' ELSE '18:00:00' END),
                        60, 'requested', 'website', NEW.id, NEW.notes, NOW(), NOW())
            SQL);

        DB::unprepared('DROP TRIGGER IF EXISTS salon_newsletter_marketing');
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER salon_newsletter_marketing AFTER INSERT ON salon_newsletter FOR EACH ROW
                UPDATE salon_clients SET marketing_ok = 1, updated_at = NOW() WHERE email = NEW.email
            SQL);
    }

    public function down(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            foreach (['salon_appointments_ends_insert', 'salon_appointments_ends_update', 'salon_bookings_client', 'salon_bookings_appointment', 'salon_newsletter_marketing'] as $trigger) {
                DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
            }
        }
        Schema::table('salon_bookings', function (Blueprint $table) {
            $table->dropColumn('client_id');
        });
        Schema::dropIfExists('salon_appointments');
        Schema::dropIfExists('salon_clients');
    }
};
