<?php

use App\Models\Meta;
use App\Models\MetaAction;
use App\Models\MetaParam;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phone numbers compared with and without the country code (MySQL 8 only).
 *
 * salon_settings holds the salon's country calling code (Setup > Settings). The function
 * salon_phone_key(phone) turns a number into its national digits:
 *  - "+1 555 0202", "001 555 0202", "1 555 0202", "555 0202" and "(555) 020-2" -> 5550202
 *    (+ or 00 then the salon's code: the code goes; no + and the code in front with at least
 *    7 digits after it: the code goes);
 *  - a leading trunk 0 goes ("0555 0202", "+1 (0)555 0202");
 *  - another country's number keeps its code, marked with + ("+44 20 7946 0000" -> +442079460000).
 * salon_clients.phone_key keeps that key (a trigger sets it on every save, and changing the
 * country code rekeys every client). Bookings match on it, as does Possible duplicates.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        Schema::create('salon_settings', function (Blueprint $table) {
            $table->id();
            $table->string('country_code', 8)->default('1');
            $table->timestamps();
        });
        DB::table('salon_settings')->insert(['id' => 1, 'country_code' => '1', 'created_at' => now(), 'updated_at' => now()]);

        Schema::table('salon_clients', function (Blueprint $table) {
            $table->string('phone_key', 32)->nullable()->index()->after('phone');
        });

        DB::unprepared('DROP FUNCTION IF EXISTS salon_phone_key');
        DB::unprepared(<<<'SQL'
            CREATE FUNCTION salon_phone_key(p VARCHAR(255)) RETURNS VARCHAR(32) READS SQL DATA
            BEGIN
                DECLARE raw VARCHAR(255) DEFAULT TRIM(COALESCE(p, ''));
                DECLARE d VARCHAR(255) DEFAULT REGEXP_REPLACE(TRIM(COALESCE(p, '')), '[^0-9]', '');
                DECLARE cc VARCHAR(8) DEFAULT '';
                SELECT REGEXP_REPLACE(COALESCE(s.country_code, ''), '[^0-9]', '') INTO cc FROM salon_settings s ORDER BY s.id LIMIT 1;
                IF d = '' THEN
                    RETURN NULL;
                END IF;
                IF LEFT(raw, 1) = '+' OR LEFT(d, 2) = '00' THEN
                    IF LEFT(raw, 1) <> '+' THEN
                        SET d = SUBSTRING(d, 3);
                    END IF;
                    IF cc = '' OR LEFT(d, CHAR_LENGTH(cc)) <> cc THEN
                        RETURN LEFT(CONCAT('+', d), 32);
                    END IF;
                    SET d = SUBSTRING(d, CHAR_LENGTH(cc) + 1);
                ELSEIF cc <> '' AND LEFT(d, CHAR_LENGTH(cc)) = cc AND CHAR_LENGTH(d) - CHAR_LENGTH(cc) >= 7 THEN
                    SET d = SUBSTRING(d, CHAR_LENGTH(cc) + 1);
                END IF;
                RETURN NULLIF(LEFT(TRIM(LEADING '0' FROM d), 32), '');
            END
            SQL);

        foreach (['INSERT', 'UPDATE'] as $event) {
            $name = 'salon_clients_phone_key_'.strtolower($event);
            DB::unprepared("DROP TRIGGER IF EXISTS {$name}");
            DB::unprepared("CREATE TRIGGER {$name} BEFORE {$event} ON salon_clients FOR EACH ROW SET NEW.phone_key = salon_phone_key(NEW.phone)");
        }
        DB::unprepared('DROP TRIGGER IF EXISTS salon_settings_rekey');
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER salon_settings_rekey AFTER UPDATE ON salon_settings FOR EACH ROW
                UPDATE salon_clients SET phone_key = salon_phone_key(phone) WHERE NOT (NEW.country_code <=> OLD.country_code)
            SQL);
        DB::update('UPDATE salon_clients SET phone_key = salon_phone_key(phone)');

        DB::unprepared('DROP TRIGGER IF EXISTS salon_bookings_client');
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER salon_bookings_client BEFORE INSERT ON salon_bookings FOR EACH ROW
            BEGIN
                DECLARE found_id BIGINT UNSIGNED DEFAULT NULL;
                DECLARE wanted VARCHAR(32) DEFAULT NULL;
                SET NEW.email = NULLIF(TRIM(NEW.email), ''), NEW.phone = NULLIF(TRIM(NEW.phone), '');
                SET wanted = salon_phone_key(NEW.phone);
                IF NEW.email IS NOT NULL THEN
                    SELECT COALESCE(c.merged_into, c.id) INTO found_id FROM salon_clients c
                    WHERE LOWER(c.email) = LOWER(NEW.email) ORDER BY c.merged_into IS NULL DESC, c.id LIMIT 1;
                END IF;
                IF found_id IS NULL AND CHAR_LENGTH(wanted) >= 6 THEN
                    SELECT COALESCE(c.merged_into, c.id) INTO found_id FROM salon_clients c
                    WHERE c.phone_key = wanted ORDER BY c.merged_into IS NULL DESC, c.id LIMIT 1;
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

        $this->metas();
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }
        foreach (['salon_clients_phone_key_insert', 'salon_clients_phone_key_update', 'salon_settings_rekey'] as $trigger) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
        }
        $ids = DB::table('metas')->whereIn('code', ['salon_crm_settings_grid', 'salon_crm_settings_form'])->pluck('id');
        DB::table('meta_actions')->whereIn('grid_meta_id', $ids)->delete();
        DB::table('meta_params')->whereIn('main_meta_id', $ids)->orWhereIn('ref_meta_id', $ids)->delete();
        DB::table('metas')->whereIn('id', $ids)->delete();
        Schema::table('salon_clients', function (Blueprint $table) {
            $table->dropColumn('phone_key');
        });
        Schema::dropIfExists('salon_settings');
        // The booking trigger of 2026_12_04_000032 comes back when it runs again; the function stays until then.
    }

    /** Setup > Settings (one row, Edit only), and Possible duplicates compares phone keys. */
    private function metas(): void
    {
        $app = Meta::where('code', 'salon_crm_app')->first();
        if (! $app) {
            return;
        }
        $types = DB::table('meta_types')->pluck('id', 'code');
        $codeField = ['country_code', 'Country calling code', 'string', ['is_required' => true, 'default_value' => '1']];

        $form = Meta::updateOrCreate(['code' => 'salon_crm_settings_form'], [
            'name' => 'Salon settings', 'type_id' => $types['form'], 'table_name' => 'salon_settings', 'is_active' => true,
            'description' => 'The salon\'s country calling code, e.g. 1 or 976: phone numbers with or without it are the same client.',
        ]);
        $grid = Meta::updateOrCreate(['code' => 'salon_crm_settings_grid'], [
            'name' => 'Settings', 'type_id' => $types['datagrid'], 'table_name' => 'salon_settings', 'is_active' => true,
            'description' => 'Settings of the salon CRM.',
        ]);
        foreach ([$form, $grid] as $meta) {
            MetaParam::where('main_meta_id', $meta->id)->delete();
            foreach ([['id', 'ID', 'integer', ['is_primary' => true, 'is_show' => false]], $codeField] as $i => [$field, $label, $type, $extra]) {
                MetaParam::create($extra + [
                    'main_meta_id' => $meta->id, 'order_number' => $i + 1, 'field_path' => $field, 'param_name' => $field,
                    'label_name' => $label, 'data_type' => $type, 'is_show' => true,
                ]);
            }
        }
        MetaAction::where('grid_meta_id', $grid->id)->delete();
        MetaAction::create([
            'grid_meta_id' => $grid->id, 'action' => 'edit', 'label' => 'Edit', 'icon_cls' => 'edit', 'form_meta_id' => $form->id,
            'needs_row' => true, 'show_in_row' => true, 'order_number' => 1, 'json_config' => ['params' => ['id' => 'id']],
        ]);

        $setup = MetaParam::where('main_meta_id', $app->id)->whereNull('parent_id')->where('field_path', 'setup')->first();
        if ($setup) {
            MetaParam::where('parent_id', $setup->id)->where('field_path', 'settings')->delete();
            MetaParam::create([
                'main_meta_id' => $app->id, 'parent_id' => $setup->id, 'order_number' => 3, 'field_path' => 'settings', 'param_name' => 'settings',
                'label_name' => 'Settings', 'data_type' => 'string', 'ref_meta_id' => $grid->id, 'is_show' => true,
            ]);
        }

        $duplicates = Meta::where('code', 'salon_crm_duplicates_grid')->first();
        if ($duplicates) {
            $sql = (string) $duplicates->query_string;
            $sql = preg_replace(
                '/CHAR_LENGTH\(REGEXP_REPLACE\(COALESCE\(a\.phone, \'\'\), \'\[\^0-9\]\', \'\'\)\) >= 6\s+AND REGEXP_REPLACE\(COALESCE\(a\.phone, \'\'\), \'\[\^0-9\]\', \'\'\) = REGEXP_REPLACE\(COALESCE\(b\.phone, \'\'\), \'\[\^0-9\]\', \'\'\)/',
                'CHAR_LENGTH(a.phone_key) >= 6 AND a.phone_key = b.phone_key',
                $sql,
            );
            $duplicates->update(['query_string' => $sql]);
        }
    }
};
