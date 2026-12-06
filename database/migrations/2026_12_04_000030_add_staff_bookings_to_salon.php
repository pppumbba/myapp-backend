<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One way in for every booking (metas: 2026_12_04_000031). Staff take phone and walk-in
 * bookings through salon_bookings too, the same as the website, so the CRM finds or adds the
 * client the same way:
 *  - salon_bookings.channel (website, phone, walk-in, instagram) and starts_at (an exact time;
 *    the website only sends a day and a time of day). Email, day and time of day become
 *    optional, as a phone booking may have none of them.
 *  - The client is found by email, else by phone; a found client gets a missing phone or
 *    email filled in. A new client's "found us through" follows the channel.
 *  - The appointment takes its length and price from salon_services. Website requests start
 *    as requested; bookings staff take are confirmed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('salon_bookings', function (Blueprint $table) {
            $table->string('channel')->default('website')->after('client_id');
            $table->dateTime('starts_at')->nullable()->after('preferred_time');
            $table->string('email')->nullable()->change();
            $table->date('preferred_date')->nullable()->change();
            $table->string('preferred_time')->nullable()->change();
        });

        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        DB::unprepared('DROP TRIGGER IF EXISTS salon_bookings_client');
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER salon_bookings_client BEFORE INSERT ON salon_bookings FOR EACH ROW
            BEGIN
                DECLARE found_id BIGINT UNSIGNED DEFAULT NULL;
                SET NEW.email = NULLIF(TRIM(NEW.email), ''), NEW.phone = NULLIF(TRIM(NEW.phone), '');
                IF NEW.email IS NOT NULL THEN
                    SELECT c.id INTO found_id FROM salon_clients c WHERE c.email = NEW.email ORDER BY c.id LIMIT 1;
                END IF;
                IF found_id IS NULL AND NEW.phone IS NOT NULL THEN
                    SELECT c.id INTO found_id FROM salon_clients c WHERE c.phone = NEW.phone ORDER BY c.id LIMIT 1;
                END IF;
                IF found_id IS NULL THEN
                    INSERT INTO salon_clients (name, email, phone, preferred_studio, preferred_stylist, source, created_at, updated_at)
                    VALUES (NEW.name, NEW.email, NEW.phone, NEW.location, NULLIF(NEW.stylist, 'No preference'),
                            CASE NEW.channel WHEN 'website' THEN 'Website' WHEN 'walk-in' THEN 'Walk-in' WHEN 'instagram' THEN 'Instagram' ELSE 'Phone' END,
                            NOW(), NOW());
                    SET found_id = LAST_INSERT_ID();
                ELSE
                    UPDATE salon_clients SET email = COALESCE(email, NEW.email), phone = COALESCE(phone, NEW.phone), updated_at = NOW() WHERE id = found_id;
                END IF;
                SET NEW.client_id = found_id;
            END
            SQL);

        DB::unprepared('DROP TRIGGER IF EXISTS salon_bookings_appointment');
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER salon_bookings_appointment AFTER INSERT ON salon_bookings FOR EACH ROW
                INSERT INTO salon_appointments (client_id, service, studio, stylist, starts_at, duration_min, price, status, source, booking_id, notes, created_at, updated_at)
                VALUES (NEW.client_id, NEW.service, NEW.location, NULLIF(NEW.stylist, 'No preference'),
                        COALESCE(NEW.starts_at, TIMESTAMP(COALESCE(NEW.preferred_date, CURDATE()),
                            CASE NEW.preferred_time WHEN 'Morning' THEN '10:00:00' WHEN 'Afternoon' THEN '14:00:00' ELSE '18:00:00' END)),
                        COALESCE((SELECT s.duration_min FROM salon_services s WHERE s.name = NEW.service LIMIT 1), 60),
                        (SELECT s.price FROM salon_services s WHERE s.name = NEW.service LIMIT 1),
                        IF(NEW.channel = 'website', 'requested', 'confirmed'),
                        NEW.channel, NEW.id, NEW.notes, NOW(), NOW())
            SQL);
    }

    public function down(): void
    {
        Schema::table('salon_bookings', function (Blueprint $table) {
            $table->dropColumn(['channel', 'starts_at']);
        });
        // The triggers of 2026_12_04_000025 come back when that migration runs again.
    }
};
