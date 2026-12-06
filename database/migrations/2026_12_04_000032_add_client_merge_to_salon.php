<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Merging duplicate salon clients (metas: 2026_12_04_000033). A merge never deletes: the
 * duplicate gets merged_into = the client kept, and drops out of every list.
 *
 * The booking trigger now matches a client by email (any case) or by phone digits only, so
 * "+1 555 0202" and "5550202" are one client, and a match on a merged client books the
 * client it was merged into.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('salon_clients', function (Blueprint $table) {
            $table->unsignedBigInteger('merged_into')->nullable()->index()->after('id');
        });

        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        DB::unprepared('DROP TRIGGER IF EXISTS salon_bookings_client');
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER salon_bookings_client BEFORE INSERT ON salon_bookings FOR EACH ROW
            BEGIN
                DECLARE found_id BIGINT UNSIGNED DEFAULT NULL;
                DECLARE digits VARCHAR(64) DEFAULT NULL;
                SET NEW.email = NULLIF(TRIM(NEW.email), ''), NEW.phone = NULLIF(TRIM(NEW.phone), '');
                SET digits = NULLIF(REGEXP_REPLACE(COALESCE(NEW.phone, ''), '[^0-9]', ''), '');
                IF NEW.email IS NOT NULL THEN
                    SELECT COALESCE(c.merged_into, c.id) INTO found_id FROM salon_clients c
                    WHERE LOWER(c.email) = LOWER(NEW.email) ORDER BY c.merged_into IS NULL DESC, c.id LIMIT 1;
                END IF;
                IF found_id IS NULL AND CHAR_LENGTH(digits) >= 6 THEN
                    SELECT COALESCE(c.merged_into, c.id) INTO found_id FROM salon_clients c
                    WHERE REGEXP_REPLACE(COALESCE(c.phone, ''), '[^0-9]', '') = digits ORDER BY c.merged_into IS NULL DESC, c.id LIMIT 1;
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
    }

    public function down(): void
    {
        Schema::table('salon_clients', function (Blueprint $table) {
            $table->dropColumn('merged_into');
        });
        // The previous trigger comes back when 2026_12_04_000030 runs again.
    }
};
