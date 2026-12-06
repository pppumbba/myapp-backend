<?php

use App\Models\Meta;
use App\Models\MetaParam;
use App\Support\CustomerSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Salon settings move from the one-row salon_settings table into the config tables (000047), as
 * salon.* settings with a value for everyone (user_id NULL); salon_settings is dropped.
 *  - salon_phone_key() reads salon.country_code through config_get(); changing it re-keys every
 *    client's phone (trigger config_user_value_salon_rekey, was salon_settings_rekey).
 *  - The text queries (confirm button, reminders due, reminder and confirmation texts) join a row
 *    of config_get() values named like the old columns, so the rest of each query is unchanged.
 *  - Setup > Settings lists one row per setting; Edit changes its value: typed, or picked (Yes / No).
 *    New lookups configs_grid and config_values_grid show the setting and its allowed values.
 */
return new class extends Migration
{
    /** Code => [old column, description, value type, allowed values (value => description)]. */
    private const SETTINGS = [
        'salon.country_code' => ['country_code', 'Country calling code', 'string', []],
        'salon.reminders_on' => ['reminders_on', 'Text appointment reminders', 'boolean', ['1' => 'Yes', '0' => 'No']],
        'salon.reminder_hours' => ['reminder_hours', 'Hours before the appointment', 'integer', []],
        'salon.reminder_text' => ['reminder_text', 'Reminder text ({name} {service} {studio} {stylist} {date} {time})', 'text', []],
        'salon.confirm_texts_on' => ['confirm_texts_on', 'Text when an appointment is confirmed', 'boolean', ['1' => 'Yes', '0' => 'No']],
        'salon.confirm_text' => ['confirm_text', 'Confirmation text ({name} {service} {studio} {stylist} {date} {time})', 'text', []],
    ];

    private const OLD_JOIN = 'JOIN salon_settings s ON s.id = (SELECT MIN(x.id) FROM salon_settings x)';

    private const NEW_JOIN = "JOIN (SELECT config_get('salon.country_code') AS country_code, config_get('salon.reminders_on') = '1' AS reminders_on, "
        ."CAST(config_get('salon.reminder_hours') AS UNSIGNED) AS reminder_hours, config_get('salon.reminder_text') AS reminder_text, "
        ."config_get('salon.confirm_texts_on') = '1' AS confirm_texts_on, config_get('salon.confirm_text') AS confirm_text) s ON TRUE";

    private const OLD_CC = "SELECT REGEXP_REPLACE(COALESCE(s.country_code, ''), '[^0-9]', '') INTO cc FROM salon_settings s ORDER BY s.id LIMIT 1;";

    private const NEW_CC = "SET cc = REGEXP_REPLACE(COALESCE(config_get('salon.country_code'), ''), '[^0-9]', '');";

    private const QUERIES = ['salon_crm_confirm', 'salon_crm_reminders_due', 'salon_text_reminder', 'salon_text_confirmation'];

    private const GRID_SQL = <<<'SQL'
        SELECT u.id, c.code, c.description AS setting, COALESCE(cv.description, cv.value, u.value) AS value
        FROM config_user_value u
        JOIN config c ON c.id = u.config_id
        LEFT JOIN config_value cv ON cv.id = u.config_value_id
        WHERE u.user_id IS NULL AND c.code LIKE 'salon.%'
        SQL;

    private const VALUES_SQL = <<<'SQL'
        SELECT v.id, v.config_id, c.code, CONCAT(c.description, ': ', COALESCE(v.description, v.value)) AS label, v.value, v.description
        FROM config_value v
        JOIN config c ON c.id = v.config_id
        SQL;

    /** Shows the field that fits the setting: a pick when it has allowed values, else the typed value. */
    private const LOAD_SCRIPT = <<<'JS'
        readonly('config_id');
        if (get('config_value_id')) hide('value');
        else hide('config_value_id');
        JS;

    public function up(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true) || ! Schema::hasTable('salon_settings') || ! Schema::hasTable('config')) {
            return;
        }
        $old = (array) (DB::table('salon_settings')->orderBy('id')->first() ?? []);
        $customer = CustomerSchema::current()?->id;

        DB::transaction(function () use ($old, $customer) {
            foreach (self::SETTINGS as $code => [$column, $description, $type, $allowed]) {
                $configId = DB::table('config')->insertGetId(['code' => $code, 'description' => $description, 'value_type' => $type, 'created_at' => now(), 'updated_at' => now()]);
                $picks = [];
                foreach ($allowed as $value => $label) {
                    $picks[(string) $value] = DB::table('config_value')->insertGetId(['config_id' => $configId, 'value' => (string) $value, 'description' => $label, 'created_at' => now(), 'updated_at' => now()]);
                }
                $current = $old[$column] ?? null;
                DB::table('config_user_value')->insert([
                    'config_id' => $configId, 'user_id' => null, 'customer_id' => $customer,
                    'value' => $picks ? null : ($current === null ? null : (string) $current),
                    'config_value_id' => $picks ? ($picks[(string) (int) $current] ?? null) : null,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            $this->screens();
        });

        $this->swapSql(self::OLD_JOIN, self::NEW_JOIN, self::OLD_CC, self::NEW_CC);
        DB::unprepared('DROP TRIGGER IF EXISTS salon_settings_rekey');
        DB::unprepared('DROP TRIGGER IF EXISTS config_user_value_salon_rekey');
        DB::unprepared("CREATE TRIGGER config_user_value_salon_rekey AFTER UPDATE ON config_user_value FOR EACH ROW
            UPDATE salon_clients SET phone_key = salon_phone_key(phone)
            WHERE NEW.user_id IS NULL AND NOT (NEW.value <=> OLD.value)
              AND NEW.config_id = (SELECT c.id FROM config c WHERE c.code = 'salon.country_code')");
        Schema::drop('salon_settings');
    }

    public function down(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true) || Schema::hasTable('salon_settings') || ! Schema::hasTable('config')) {
            return;
        }

        Schema::create('salon_settings', function (Blueprint $table) {
            $table->id();
            $table->string('country_code', 8)->default('1');
            $table->timestamps();
            $table->boolean('reminders_on')->default(true);
            $table->unsignedSmallInteger('reminder_hours')->default(24);
            $table->text('reminder_text')->nullable();
            $table->boolean('confirm_texts_on')->default(true);
            $table->text('confirm_text')->nullable();
        });
        $row = ['id' => 1, 'created_at' => now(), 'updated_at' => now()];
        foreach (self::SETTINGS as $code => [$column, , $type]) {
            $value = DB::selectOne('SELECT config_get(?) AS v', [$code])->v;
            if ($value !== null) {
                $row[$column] = in_array($type, ['boolean', 'integer'], true) ? (int) $value : $value;
            }
        }
        DB::table('salon_settings')->insert($row);

        DB::unprepared('DROP TRIGGER IF EXISTS config_user_value_salon_rekey');
        $this->swapSql(self::NEW_JOIN, self::OLD_JOIN, self::NEW_CC, self::OLD_CC);
        DB::unprepared('CREATE TRIGGER salon_settings_rekey AFTER UPDATE ON salon_settings FOR EACH ROW UPDATE salon_clients SET phone_key = salon_phone_key(phone) WHERE NOT (NEW.country_code <=> OLD.country_code)');

        DB::transaction(function () {
            $this->oldScreens();
            $ids = DB::table('config')->whereIn('code', array_keys(self::SETTINGS))->pluck('id');
            DB::table('config_user_value')->whereIn('config_id', $ids)->delete();
            DB::table('config_value')->whereIn('config_id', $ids)->delete();
            DB::table('config')->whereIn('id', $ids)->delete();
        });
    }

    /** The text queries and salon_phone_key() read settings from `$joinFrom`/`$ccFrom` → the other. */
    private function swapSql(string $joinFrom, string $joinTo, string $ccFrom, string $ccTo): void
    {
        foreach (DB::table('metas')->whereIn('code', self::QUERIES)->get(['id', 'query_string']) as $meta) {
            DB::table('metas')->where('id', $meta->id)->update(['query_string' => str_replace($joinFrom, $joinTo, (string) $meta->query_string)]);
        }

        $create = array_values((array) DB::selectOne('SHOW CREATE FUNCTION salon_phone_key'))[2] ?? null;
        if ($create && str_contains($create, $ccFrom)) {
            $create = preg_replace('/^CREATE\s+DEFINER=\S+\s+FUNCTION/', 'CREATE FUNCTION', str_replace($ccFrom, $ccTo, $create));
            DB::unprepared('DROP FUNCTION IF EXISTS salon_phone_key');
            DB::unprepared($create);
        }
    }

    /** Setup > Settings: one row per setting, and the lookups the edit form shows. */
    private function screens(): void
    {
        $types = DB::table('meta_types')->pluck('id', 'code');
        $configs = Meta::updateOrCreate(['code' => 'configs_grid'], [
            'name' => 'Settings (all)', 'type_id' => $types['datagrid'], 'table_name' => 'config', 'description' => 'Every setting kept in the config tables.', 'is_active' => true,
        ]);
        $this->params($configs, [
            ['id', 'ID', 'integer', ['is_primary' => true, 'is_show' => false]],
            ['code', 'Code', 'string', ['is_criteria' => true]],
            ['description', 'Setting', 'string', ['is_label' => true, 'is_criteria' => true]],
            ['value_type', 'Type', 'string'],
        ]);
        $values = Meta::updateOrCreate(['code' => 'config_values_grid'], [
            'name' => 'Setting values', 'type_id' => $types['datagrid'], 'table_name' => 'config_value', 'query_string' => self::VALUES_SQL,
            'description' => 'The values a setting may take.', 'is_active' => true,
        ]);
        $this->params($values, [
            ['id', 'ID', 'integer', ['is_primary' => true, 'is_show' => false]],
            ['config_id', 'Setting', 'integer', ['is_show' => false]],
            ['code', 'Code', 'string', ['is_criteria' => true]],
            ['label', 'Value', 'string', ['is_label' => true]],
            ['value', 'Stored as', 'string'],
        ]);

        $grid = Meta::where('code', 'salon_crm_settings_grid')->first();
        $form = Meta::where('code', 'salon_crm_settings_form')->first();
        if ($grid) {
            $grid->update(['table_name' => 'config_user_value', 'query_string' => self::GRID_SQL, 'json_config' => ['row_numbers' => true, 'sort' => [['field' => 'id', 'dir' => 'asc']]]]);
            $this->params($grid, [
                ['id', 'ID', 'integer', ['is_primary' => true, 'is_show' => false]],
                ['setting', 'Setting', 'string'],
                ['value', 'Value', 'string'],
                ['code', 'Code', 'string', ['is_show' => false]],
            ]);
        }
        if ($form) {
            $form->update(['name' => 'Salon setting', 'table_name' => 'config_user_value', 'load_expression_string' => self::LOAD_SCRIPT, 'json_config' => ['save_and_add' => false]]);
            $lookup = fn (Meta $meta, string $display) => ['is_select' => true, 'ref_meta_id' => $meta->id, 'render_type' => 'lookup', 'display_field' => $display];
            $this->params($form, [
                ['id', 'ID', 'integer', ['is_primary' => true, 'is_show' => false]],
                ['config_id', 'Setting', 'integer', ['is_required' => true] + $lookup($configs, 'description')],
                ['config_value_id', 'Value', 'integer', $lookup($values, 'label')],
                ['value', 'Value', 'text'],
            ]);
        }
    }

    /** Settings back to one row with a column per setting. */
    private function oldScreens(): void
    {
        $columns = [
            ['id', 'ID', 'integer', ['is_primary' => true, 'is_show' => false]],
            ['country_code', 'Country calling code', 'string', ['is_required' => true]],
            ['reminders_on', 'Text appointment reminders', 'boolean'],
            ['reminder_hours', 'Hours before the appointment', 'integer', ['is_required' => true]],
            ['reminder_text', self::SETTINGS['salon.reminder_text'][1], 'string'],
            ['confirm_texts_on', 'Text when an appointment is confirmed', 'boolean'],
            ['confirm_text', self::SETTINGS['salon.confirm_text'][1], 'string'],
        ];
        if ($grid = Meta::where('code', 'salon_crm_settings_grid')->first()) {
            $grid->update(['table_name' => 'salon_settings', 'query_string' => null, 'json_config' => null]);
            $this->params($grid, array_values(array_filter($columns, fn ($c) => ! in_array($c[0], ['reminder_text', 'confirm_text'], true))));
        }
        if ($form = Meta::where('code', 'salon_crm_settings_form')->first()) {
            $form->update(['name' => 'Salon settings', 'table_name' => 'salon_settings', 'load_expression_string' => null, 'json_config' => null]);
            $this->params($form, $columns);
        }
        $ids = Meta::whereIn('code', ['configs_grid', 'config_values_grid'])->pluck('id');
        MetaParam::whereIn('ref_meta_id', $ids)->update(['ref_meta_id' => null]);
        MetaParam::whereIn('main_meta_id', $ids)->delete();
        Meta::whereIn('id', $ids)->delete();
    }

    /** Replaces a meta's params. Each row: [field_path, label, data_type, extra attributes]. */
    private function params(Meta $meta, array $rows): void
    {
        MetaParam::where('main_meta_id', $meta->id)->delete();
        foreach ($rows as $i => $row) {
            [$field, $label, $type] = $row;
            MetaParam::create(($row[3] ?? []) + [
                'main_meta_id' => $meta->id, 'order_number' => $i + 1, 'field_path' => $field, 'param_name' => $field,
                'label_name' => $label, 'data_type' => $type, 'is_show' => true,
            ]);
        }
    }
};
