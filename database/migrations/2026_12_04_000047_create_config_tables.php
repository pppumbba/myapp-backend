<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Settings in three tables (the shape the user gave on 2026-11-09), in each customer's schema:
 *  - config: one row per setting (code, description, value_type: string, text, integer, boolean).
 *  - config_value: the values a setting may take, when it has a fixed list (e.g. Yes / No).
 *  - config_user_value: what a setting is set to. user_id NULL is the value for everyone; a row
 *    with a user_id is that person's own. It holds a typed `value`, or a pick (config_value_id).
 *
 * MySQL: config_get(code) gives the value for everyone, config_get_user(code, user_id) a person's
 * own else everyone's, for queries, triggers and stage queries. A trigger keeps a pick within its
 * own setting and an integer setting a whole number.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('config', function (Blueprint $table) {
            $table->id();
            $table->string('code', 191)->unique();
            $table->string('description')->nullable();
            $table->string('value_type', 20)->default('string');
            $table->timestamps();
        });
        Schema::create('config_value', function (Blueprint $table) {
            $table->id();
            $table->foreignId('config_id')->constrained('config')->cascadeOnDelete();
            $table->string('value');
            $table->string('description')->nullable();
            $table->timestamps();
        });
        Schema::create('config_user_value', function (Blueprint $table) {
            $table->id();
            $table->foreignId('config_id')->constrained('config')->cascadeOnDelete();
            // No foreign keys: users and customers live in the main schema.
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->text('value')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable()->index();
            $table->foreignId('config_value_id')->nullable()->constrained('config_value')->nullOnDelete();
            $table->timestamps();
        });

        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        $value = <<<'SQL'
            SELECT COALESCE(cv.value, u.value) INTO v
            FROM config c
            JOIN config_user_value u ON u.config_id = c.id AND %s
            LEFT JOIN config_value cv ON cv.id = u.config_value_id AND cv.config_id = c.id
            WHERE c.code = p_code
            ORDER BY %s u.id
            LIMIT 1;
            SQL;
        DB::unprepared('DROP FUNCTION IF EXISTS config_get');
        DB::unprepared('CREATE FUNCTION config_get(p_code VARCHAR(191)) RETURNS TEXT CHARSET utf8mb4 COLLATE utf8mb4_unicode_ci READS SQL DATA
            BEGIN
                DECLARE v TEXT DEFAULT NULL;
                '.sprintf($value, 'u.user_id IS NULL', '').'
                RETURN v;
            END');
        DB::unprepared('DROP FUNCTION IF EXISTS config_get_user');
        DB::unprepared('CREATE FUNCTION config_get_user(p_code VARCHAR(191), p_user BIGINT UNSIGNED) RETURNS TEXT CHARSET utf8mb4 COLLATE utf8mb4_unicode_ci READS SQL DATA
            BEGIN
                DECLARE v TEXT DEFAULT NULL;
                '.sprintf($value, '(u.user_id = p_user OR u.user_id IS NULL)', 'u.user_id IS NULL,').'
                RETURN v;
            END');

        foreach (['INSERT', 'UPDATE'] as $event) {
            $name = 'config_user_value_check_'.strtolower($event);
            DB::unprepared("DROP TRIGGER IF EXISTS {$name}");
            DB::unprepared("CREATE TRIGGER {$name} BEFORE {$event} ON config_user_value FOR EACH ROW
                BEGIN
                    IF NEW.config_value_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM config_value v WHERE v.id = NEW.config_value_id AND v.config_id = NEW.config_id) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'That value belongs to another setting.';
                    END IF;
                    IF NEW.config_value_id IS NULL AND (SELECT c.value_type FROM config c WHERE c.id = NEW.config_id) = 'integer'
                       AND NOT (TRIM(COALESCE(NEW.value, '')) REGEXP '^[0-9]+$') THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This setting takes a whole number.';
                    END IF;
                END");
        }
    }

    public function down(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            foreach (['config_user_value_check_insert', 'config_user_value_check_update'] as $trigger) {
                DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
            }
            DB::unprepared('DROP FUNCTION IF EXISTS config_get_user');
            DB::unprepared('DROP FUNCTION IF EXISTS config_get');
        }
        Schema::dropIfExists('config_user_value');
        Schema::dropIfExists('config_value');
        Schema::dropIfExists('config');
    }
};
