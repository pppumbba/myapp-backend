<?php

namespace App\Support;

use App\Models\Meta;
use App\Models\MetaParam;
use App\Models\MetaStyle;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Settings of a meta kept in their own tables and columns instead of inside json_config:
 *
 *   datagrid   meta_datagrids (GRID_KEYS), meta_styles (styles: one row per rule)
 *   form       meta_forms (FORM_KEYS; print_meta_id a real foreign key)
 *   app        meta_apps (APP_KEYS); menu_style → metas.style, menu_style_meta_id → metas.ref_meta_id, path → metas.path
 *   screen     path → metas.path
 *   tabs       tab_style → metas.style
 *   datagrid, calendar  filter_layout → metas.filter_layout
 *   workspace  header and title_field → params of type "header" (is_label: the title field)
 *   any        drilldown → a param of type "drilldown" (ref_meta_id: the meta it opens, label_name,
 *              render_type: where it opens), its values passed in meta_meta_map; a column's
 *              drilldown is such a param under the column (parent_id)
 *
 * The API still shows and takes them inside json_config, under the same keys: the MetaConfig cast
 * puts them back when json_config is read, and once a meta is saved store() moves them out of what
 * was stored. Params of the PARAM_TYPES are settings, not fields: MetaParam leaves them out of its
 * queries (see MetaParam::booted).
 */
class MetaSettings
{
    /** Param types that hold settings (see the class comment), never fields. */
    public const PARAM_TYPES = ['drilldown', 'header'];

    public const GRID_KEYS = [
        'sort', 'group_by', 'frozen_columns', 'row_numbers', 'row_height', 'row_actions',
        'pagination', 'page_size', 'page_sizes', 'height', 'width',
    ];

    public const FORM_KEYS = ['layout', 'save_and_add', 'remove_duplicates', 'process_main_at', 'print_meta_id'];

    public const APP_KEYS = ['menu_side', 'mobile', 'show_icon', 'show_cover', 'show_background'];

    /** The field_path a drilldown param is stored under. */
    public const DRILLDOWN_FIELD = '_drilldown';

    /** Meta types whose drilldown is read back (the screens that open one). */
    private const DRILL_TYPES = ['datagrid', 'chart', 'statement', 'gantt', 'calendar', 'map'];

    /** What a style rule can make text, kept as a comma list in meta_styles.text_style. */
    private const TEXT_STYLES = ['bold', 'italic', 'underline'];

    /** @var array<string, array<int, string>> Meta type codes by id, per database (customer schemas). */
    private static array $types = [];

    /** @var array<string, true> Databases known to have the settings tables. */
    private static array $ready = [];

    /**
     * Whether this database has the settings tables yet. Migrations from before them save metas
     * too: until then settings stay in json_config, and the migration that makes the tables moves them.
     */
    public static function ready(): bool
    {
        $database = DB::connection()->getDatabaseName();
        if (! isset(self::$ready[$database]) && Schema::hasTable('meta_apps')) {
            self::$ready[$database] = true;
        }

        return isset(self::$ready[$database]);
    }

    /** @var array<string, true> Databases whose meta_params have a position column yet. */
    private static array $positions = [];

    /** Whether meta_params.position exists: older migrations run before it, keeping the keys in json_config. */
    public static function hasPositions(): bool
    {
        $database = DB::connection()->getDatabaseName();
        if (! isset(self::$positions[$database]) && Schema::hasColumn('meta_params', 'position')) {
            self::$positions[$database] = true;
        }

        return isset(self::$positions[$database]);
    }

    /** @var array<string, true> Databases whose metas have a filter_layout column yet. */
    private static array $filterLayout = [];

    /** Whether metas.filter_layout exists: older migrations run before it, keeping the key where it was. */
    public static function hasFilterLayout(): bool
    {
        $database = DB::connection()->getDatabaseName();
        if (! isset(self::$filterLayout[$database]) && Schema::hasColumn('metas', 'filter_layout')) {
            self::$filterLayout[$database] = true;
        }

        return isset(self::$filterLayout[$database]);
    }

    public static function typeCode(mixed $typeId): ?string
    {
        if (! is_numeric($typeId)) {
            return null;
        }
        $database = DB::connection()->getDatabaseName();
        self::$types[$database] ??= DB::table('meta_types')->pluck('code', 'id')->map(fn ($code) => (string) $code)->all();

        return self::$types[$database][(int) $typeId] ?? null;
    }

    /** The relations read() uses, to load for many metas at once. */
    public const RELATIONS = ['gridSettings', 'formSettings', 'appSettings', 'styleRules', 'settingParams', 'chartParams', 'positionParams', 'labelParams'];

    /** An Excel import's modes; each is a sub type excel_import_{mode}. */
    public const IMPORT_MODES = ['insert', 'update', 'upsert'];

    /** The meta types whose filters sit where metas.filter_layout says: dropdown, panel or sidebar. */
    public const FILTER_LAYOUT_TYPES = ['datagrid', 'calendar', 'map'];

    /** A gantt's json_config keys, each the field_path of the param with that position. */
    public const GANTT_FIELDS = [
        'start_field' => 'start', 'end_field' => 'end', 'title_field' => 'title', 'group_field' => 'group',
        'detail_field' => 'detail', 'color_field' => 'color', 'progress_field' => 'progress',
    ];

    /** A calendar's json_config keys, each the field_path of the param with that position. */
    public const CALENDAR_FIELDS = [
        'start_field' => 'start', 'end_field' => 'end', 'duration_field' => 'duration', 'title_field' => 'title',
        'color_field' => 'color', 'legend_field' => 'legend', 'group_field' => 'group',
    ];

    /** A map's json_config keys, each the field_path of the param with that position. */
    public const MAP_FIELDS = [
        'location_field' => 'location', 'title_field' => 'title', 'color_field' => 'color', 'legend_field' => 'legend',
    ];

    /**
     * The json_config keys a meta type keeps as positions on its params.
     *
     * @return array<string, string>
     */
    public static function positionFields(?string $type): array
    {
        return match ($type) {
            'gantt' => self::GANTT_FIELDS,
            'calendar' => self::CALENDAR_FIELDS,
            'map' => self::MAP_FIELDS,
            default => [],
        };
    }

    /** A matrix's json_config keys kept as its params (matrixConfig). */
    public const MATRIX_KEYS = ['rows', 'columns', 'cell', 'best', 'weight', 'total'];

    /** A matrix's positions: its row, column and value fields, and the rows' weight column. */
    private const MATRIX_POSITIONS = ['row', 'column', 'value', 'weight'];

    /** A chart's json_config keys kept as its params (chartConfig). */
    public const CHART_KEYS = ['measures', 'x', 'split', 'filters', 'x_lookup', 'type', 'format', 'bucket', 'date_field', 'sort', 'limit'];

    /** A chart value's data_type for each format (number is plain decimal). */
    private const CHART_FORMATS = ['money' => 'money', 'percent' => 'percent'];

    /** Periods a date group by can be bucketed into: the group by param's data_type. */
    private const CHART_BUCKETS = ['day', 'week', 'month', 'quarter', 'year'];

    /** @var array<string, array<int, string>> Per database: sub type id => its code. */
    private static array $subTypes = [];

    /** The aggregates a chart value can use (a subset of MetaParam::GROUP_TYPES). */
    private const CHART_AGGREGATES = ['count', 'sum', 'avg', 'min', 'max'];

    /**
     * The meta's settings as json_config keys, laid over what its json_config holds.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    public static function read(Meta $meta, array $config, array $attributes): array
    {
        if (! self::ready()) {
            return $config;
        }
        $type = self::typeCode($attributes['type_id'] ?? null);
        $loaded = fn (string $relation) => $meta->relationLoaded($relation);

        if ($type === 'datagrid' || $loaded('gridSettings')) {
            if ($grid = $meta->gridSettings) {
                $config = [...$config, ...self::present($grid, self::GRID_KEYS)];
            }
            $rules = $meta->styleRules;
            if ($rules->isNotEmpty()) {
                $config['styles'] = $rules->map(fn (MetaStyle $rule) => self::ruleOf($rule))->values()->all();
            }
        }
        if ($type === 'form' || $loaded('formSettings')) {
            if ($form = $meta->formSettings) {
                $config = [...$config, ...self::present($form, self::FORM_KEYS)];
            }
        }
        if ($type === 'app' || $loaded('appSettings')) {
            if ($app = $meta->appSettings) {
                $config = [...$config, ...self::present($app, self::APP_KEYS)];
            }
        }
        if ($type === 'app') {
            $config = [...$config, ...array_filter([
                'menu_style' => $attributes['style'] ?? null,
                'menu_style_meta_id' => isset($attributes['ref_meta_id']) ? (int) $attributes['ref_meta_id'] : null,
            ], fn ($v) => $v !== null)];
        }
        if (in_array($type, ['app', 'screen'], true) && ($attributes['path'] ?? null) !== null) {
            $config['path'] = $attributes['path'];
        }
        if ($type === 'tabs' && ($attributes['style'] ?? null) !== null) {
            $config['tab_style'] = $attributes['style'];
        }
        if (in_array($type, self::FILTER_LAYOUT_TYPES, true) && ($attributes['filter_layout'] ?? null) !== null) {
            $config['filter_layout'] = $attributes['filter_layout'];
        }

        if ((self::positionFields($type) !== [] || $loaded('positionParams')) && self::hasPositions()) {
            $keys = array_flip(self::positionFields($type) ?: [...self::GANTT_FIELDS, ...self::CALENDAR_FIELDS, ...self::MAP_FIELDS]);
            foreach ($meta->positionParams as $p) {
                if (isset($keys[$p->position])) {
                    $config[$keys[$p->position]] = $p->field_path;
                }
            }
        }
        if ($type === 'excel_import') {
            // Its mode is its sub type, the columns that match a record to update its is_label params.
            $mode = self::subTypeCode($attributes['sub_meta_type_id'] ?? null);
            if ($mode !== null) {
                $config['mode'] = preg_replace('/^excel_import_/', '', $mode);
            }
            $keys = $meta->labelParams->pluck('field_path')->values()->all();
            if ($keys !== []) {
                $config['key'] = $keys;
            }
        }
        if ($type === 'matrix' && self::hasPositions()) {
            $config = [...$config, ...self::matrixConfig($meta->positionParams)];
        }
        if ($type === 'chart' || $loaded('chartParams')) {
            $kind = self::subTypeCode($attributes['sub_meta_type_id'] ?? null);
            $config = [...$config, ...($kind !== null ? ['type' => preg_replace('/^chart_/', '', $kind)] : []), ...self::chartConfig($meta->chartParams)];
        }

        if (in_array($type, [...self::DRILL_TYPES, 'workspace'], true) || $loaded('settingParams')) {
            $params = $meta->settingParams;
            if ($drill = $params->first(fn (MetaParam $p) => $p->data_type === 'drilldown')) {
                $config['drilldown'] = self::drilldownOf($drill);
            }
            $header = $params->where('data_type', 'header')->sortBy('order_number');
            if ($header->isNotEmpty()) {
                $config['header'] = $header->where('is_show', true)->pluck('field_path')->values()->all();
                if ($title = $header->first(fn (MetaParam $p) => $p->is_label)) {
                    $config['title_field'] = $title->field_path;
                }
            }
        }

        return $config;
    }

    /**
     * A column's drilldown (the drilldown param under it), laid over its json_config.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    public static function readParam(MetaParam $param, array $config): array
    {
        if (! self::ready()) {
            return $config;
        }
        if ($param->relationLoaded('drilldownSetting') ? $param->drilldownSetting : null) {
            $config['drilldown'] = self::drilldownOf($param->drilldownSetting);
        }

        return $config;
    }

    /**
     * Moves the settings out of the meta's stored json_config into their tables and columns.
     * $replace: json_config was set whole, so a setting it leaves out is cleared. Without it only
     * the settings it holds move (a file from before, an import, the migration), and drilldown
     * targets still kept as meta_meta_map rows of the meta or of its columns are taken along.
     */
    public static function store(int $metaId, bool $replace): void
    {
        if (! self::ready()) {
            return;
        }
        $meta = DB::table('metas')->where('id', $metaId)->first(['id', 'type_id', 'json_config']);
        if (! $meta) {
            return;
        }
        $type = self::typeCode($meta->type_id);
        $config = json_decode((string) $meta->json_config, true);
        $config = is_array($config) ? $config : [];
        $has = fn (string $key) => array_key_exists($key, $config);
        $columns = [];

        DB::transaction(function () use ($metaId, $type, &$config, $has, $replace, &$columns) {
            if ($type === 'datagrid') {
                // Grids are tables: the card views (view, view_buttons) are gone.
                unset($config['view'], $config['view_buttons']);
                self::saveRow('meta_datagrids', $metaId, self::gridColumns($config, $replace));
                if ($replace || $has('styles')) {
                    self::saveStyles($metaId, is_array($config['styles'] ?? null) ? $config['styles'] : []);
                }
                $config = array_diff_key($config, array_flip([...self::GRID_KEYS, 'styles']));
            }
            if ($type === 'form') {
                // Save and print's report used to be a meta_meta_map row of type "print".
                $oldPrint = DB::table('meta_meta_map')->where('src_meta_id', $metaId)->whereNull('src_param_id')->where('type', 'print');
                if (! $replace && ! $has('print_meta_id') && ($printId = $oldPrint->value('trg_meta_id'))) {
                    $config['print_meta_id'] = (int) $printId;
                }
                $oldPrint->delete();
                self::saveRow('meta_forms', $metaId, self::formColumns($config, $replace));
                $config = array_diff_key($config, array_flip(self::FORM_KEYS));
            }
            if ($type === 'app') {
                self::saveRow('meta_apps', $metaId, self::appColumns($config, $replace));
                if ($replace || $has('menu_style')) {
                    $columns['style'] = self::text($config['menu_style'] ?? null, 30);
                }
                if ($replace || $has('menu_style_meta_id')) {
                    $columns['ref_meta_id'] = self::metaId($config['menu_style_meta_id'] ?? null);
                }
                $config = array_diff_key($config, array_flip([...self::APP_KEYS, 'menu_style', 'menu_style_meta_id']));
            }
            if (in_array($type, ['app', 'screen'], true)) {
                if ($replace || $has('path')) {
                    $columns['path'] = self::text($config['path'] ?? null, 255);
                }
                unset($config['path']);
            }
            if ($type === 'tabs') {
                if ($replace || $has('tab_style')) {
                    $columns['style'] = self::text($config['tab_style'] ?? null, 30);
                }
                unset($config['tab_style']);
            }
            if ($type === 'chart' && ($replace || array_intersect(self::CHART_KEYS, array_keys($config)))) {
                if (! $replace) {
                    // Only some keys are moving: what the params already hold stays unless json_config has it too.
                    $kept = self::chartRoles(MetaParam::query()->where('main_meta_id', $metaId)->whereNull('parent_id'))->orderBy('order_number')->orderBy('id')->get();
                    $config = [...self::chartConfig($kept), ...$config];
                }
                if ($replace || $has('type')) {
                    $columns['sub_meta_type_id'] = is_string($config['type'] ?? null) ? self::subTypeId("chart_{$config['type']}") : null;
                }
                self::saveChart($metaId, $config);
                $config = array_diff_key($config, array_flip(self::CHART_KEYS));
            }
            if (in_array($type, self::FILTER_LAYOUT_TYPES, true) && self::hasFilterLayout()) {
                if ($replace || $has('filter_layout')) {
                    $columns['filter_layout'] = self::text($config['filter_layout'] ?? null, 16);
                }
                unset($config['filter_layout']);
            }
            // A gantt's or calendar's fields: positions on its params (a missing field is added, hidden).
            if (($fields = self::positionFields($type)) !== [] && self::hasPositions()) {
                foreach ($fields as $key => $position) {
                    if ($replace || $has($key)) {
                        self::placeField($metaId, $position, self::text($config[$key] ?? null, 255), match ($position) {
                            'progress' => 'decimal', 'duration' => 'integer', 'location' => 'map', 'start', 'end' => $type === 'calendar' ? 'datetime' : 'date', default => 'string',
                        });
                    }
                }
                $config = array_diff_key($config, $fields);
            }
            // Until its sub types exist (2026_12_12_000011), an import's mode and keys stay in json_config.
            if ($type === 'excel_import' && Schema::hasColumn('meta_types', 'parent_id') && self::subTypeId('excel_import_insert') !== null) {
                if ($replace || $has('mode')) {
                    $mode = in_array($config['mode'] ?? null, self::IMPORT_MODES, true) ? $config['mode'] : null;
                    $columns['sub_meta_type_id'] = $mode !== null ? self::subTypeId("excel_import_{$mode}") : null;
                }
                if ($replace || $has('key')) {
                    $keys = array_values(array_filter((array) ($config['key'] ?? []), fn ($k) => is_string($k) && $k !== ''));
                    $fields = fn () => DB::table('meta_params')->where('main_meta_id', $metaId)->whereNull('parent_id')->whereNotIn('data_type', self::PARAM_TYPES);
                    $fields()->where('is_label', true)->whereNotIn('field_path', $keys)->update(['is_label' => false]);
                    $fields()->whereIn('field_path', $keys)->update(['is_label' => true]);
                }
                unset($config['mode'], $config['key']);
            }
            if ($type === 'matrix' && self::hasPositions() && ($replace || array_intersect(self::MATRIX_KEYS, array_keys($config)))) {
                if (! $replace) {
                    // Only some keys are moving: what the params already hold stays unless json_config has it too.
                    $kept = MetaParam::query()->where('main_meta_id', $metaId)->whereIn('position', self::MATRIX_POSITIONS)->get();
                    $config = [...self::matrixConfig($kept), ...$config];
                }
                self::saveMatrix($metaId, $config);
                $config = array_diff_key($config, array_flip(self::MATRIX_KEYS));
            }
            // A gantt's or calendar's bar colour is its colour field's value itself (red, fe9a00…): no list
            // of them; and its Add and Edit buttons have their own labels, so no item_label.
            if (in_array($type, ['gantt', 'calendar', 'map'], true)) {
                unset($config['colors']);
                // Until 2026_12_12_000008 has made it its buttons' labels, it waits where it is.
                if (! Schema::hasColumn('meta_calendars', 'item_label')) {
                    unset($config['item_label']);
                }
            }
            if ($type === 'workspace' && ($replace || $has('header') || $has('title_field'))) {
                self::saveHeader($metaId, $config['header'] ?? null, $config['title_field'] ?? null);
                unset($config['header'], $config['title_field']);
            }

            if ($replace || $has('drilldown') || self::oldDrilldownLinks($metaId, null)->exists()) {
                self::saveDrilldown($metaId, null, $config['drilldown'] ?? null, $replace);
            }
            unset($config['drilldown']);

            if (! $replace) {
                self::storeColumnDrilldowns($metaId);
            }

            DB::table('metas')->where('id', $metaId)->update([...$columns, 'json_config' => $config === [] ? null : json_encode($config)]);
        });
    }

    /**
     * Saves a column's drilldown as a drilldown param under it; null takes it away.
     *
     * @param  array<string, mixed>|null  $drill
     */
    public static function storeParamDrilldown(MetaParam $param, ?array $drill): void
    {
        if (in_array($param->data_type, self::PARAM_TYPES, true)) {
            return;
        }
        DB::transaction(fn () => self::saveDrilldown((int) $param->main_meta_id, (int) $param->id, $drill, true));
    }

    /** A drilldown param as json_config.drilldown: {meta_id, params {target: source}, label, open_in, …}. */
    public static function drilldownOf(MetaParam $param): array
    {
        $pairs = $param->links->filter(fn ($l) => $l->type === 'drilldown' && $l->trg_path !== null && $l->trg_path !== '')
            ->mapWithKeys(fn ($l) => [$l->trg_path => (string) $l->src_path])->all();
        // Not json_decode on an empty value: this runs while a response is encoded, and its error would be taken for the response's.
        $raw = $param->getAttributes()['json_config'] ?? null;
        $rest = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        $settings = [
            ...array_filter(['label' => $param->label_name, 'open_in' => $param->render_type], fn ($v) => $v !== null),
            ...(is_array($rest) ? $rest : []),
        ];

        // The meta it opened was deleted: what else it had stays, as when the link was a row of its own.
        return $param->ref_meta_id ? ['meta_id' => $param->ref_meta_id, 'params' => (object) $pairs, ...$settings] : $settings;
    }

    // ---- Storing. ----

    /**
     * Inserts, updates or (when every column is empty) deletes the meta's row in a settings table.
     *
     * @param  array<string, mixed>  $columns  only the columns to set
     */
    private static function saveRow(string $table, int $metaId, array $columns): void
    {
        if ($columns === []) {
            return;
        }
        $row = DB::table($table)->where('meta_id', $metaId)->first();
        $all = [...($row ? (array) $row : []), ...$columns];
        $empty = collect($all)->except(['id', 'meta_id', 'created_at', 'updated_at'])->every(fn ($v) => $v === null);
        if ($empty) {
            DB::table($table)->where('meta_id', $metaId)->delete();
        } elseif ($row) {
            DB::table($table)->where('meta_id', $metaId)->update([...$columns, 'updated_at' => now()]);
        } else {
            DB::table($table)->insert([...$columns, 'meta_id' => $metaId, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /**
     * The grid settings as columns: all of them ($replace, empty when left out) or only those given.
     *
     * @return array<string, mixed>
     */
    private static function gridColumns(array $config, bool $replace): array
    {
        $out = [];
        foreach (self::GRID_KEYS as $key) {
            if (! $replace && ! array_key_exists($key, $config)) {
                continue;
            }
            $value = $config[$key] ?? null;
            $out[$key] = match ($key) {
                'sort', 'group_by', 'page_sizes' => is_array($value) && $value !== [] ? json_encode($value) : null,
                'frozen_columns', 'page_size', 'height', 'width' => is_numeric($value) ? (int) $value : null,
                'row_numbers', 'row_actions', 'pagination' => is_bool($value) ? $value : null,
                default => self::text($value, 16),
            };
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private static function formColumns(array $config, bool $replace): array
    {
        $out = [];
        foreach (self::FORM_KEYS as $key) {
            if (! $replace && ! array_key_exists($key, $config)) {
                continue;
            }
            $value = $config[$key] ?? null;
            $out[$key] = match ($key) {
                'layout' => self::text($value, 16),
                'save_and_add', 'remove_duplicates' => is_bool($value) ? $value : null,
                'process_main_at' => is_array($value) && $value !== [] ? json_encode($value) : null,
                'print_meta_id' => self::metaId($value),
            };
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private static function appColumns(array $config, bool $replace): array
    {
        $out = [];
        foreach (self::APP_KEYS as $key) {
            if (! $replace && ! array_key_exists($key, $config)) {
                continue;
            }
            $value = $config[$key] ?? null;
            $out[$key] = match ($key) {
                'menu_side' => self::text($value, 16),
                'mobile' => is_array($value) && $value !== [] ? json_encode($value) : null,
                default => is_bool($value) ? $value : null,
            };
        }

        return $out;
    }

    /**
     * Replaces the grid's style rules. A rule on a column the grid doesn't have is left out.
     *
     * @param  list<mixed>  $rules
     */
    private static function saveStyles(int $metaId, array $rules): void
    {
        DB::table('meta_styles')->where('meta_id', $metaId)->delete();
        $columns = DB::table('meta_params')->where('main_meta_id', $metaId)->whereNotIn('data_type', self::PARAM_TYPES)
            ->orderBy('id')->pluck('id', 'field_path');
        $order = 0;
        foreach ($rules as $rule) {
            if (! is_array($rule)) {
                continue;
            }
            $field = is_string($rule['field'] ?? null) && $rule['field'] !== '' ? $rule['field'] : null;
            if ($field !== null && ! isset($columns[$field])) {
                continue;
            }
            $styles = array_values(array_filter(self::TEXT_STYLES, fn ($s) => ($rule[$s] ?? false) === true));
            DB::table('meta_styles')->insert([
                'meta_id' => $metaId,
                'param_id' => $field === null ? null : $columns[$field],
                'order_number' => ++$order,
                'criteria' => is_string($rule['when'] ?? null) && trim($rule['when']) !== '' ? trim($rule['when']) : null,
                'text_style' => $styles === [] ? null : implode(',', $styles),
                'text_color' => self::text($rule['color'] ?? null, 16),
                'background_color' => self::text($rule['background'] ?? null, 16),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /**
     * Narrows a params query to a chart's role params: values (group_type), group by (is_label),
     * split (is_parent) and filters (is_criteria).
     *
     * @template T of \Illuminate\Database\Eloquent\Relations\Relation|\Illuminate\Database\Query\Builder
     *
     * @param  T  $query
     * @return T
     */
    public static function chartRoles($query)
    {
        return $query->whereNotIn('data_type', self::PARAM_TYPES)
            ->where(fn ($q) => $q->whereIn('group_type', self::CHART_AGGREGATES)->orWhere('is_label', true)->orWhere('is_parent', true)->orWhere('is_criteria', true));
    }

    /**
     * A chart's params as the json_config keys ChartQuery reads: measures, x, x_lookup, split, filters.
     *
     * @param  iterable<MetaParam>  $params
     * @return array<string, mixed>
     */
    public static function chartConfig(iterable $params): array
    {
        $config = [];
        foreach ($params as $p) {
            $column = $p->field_path !== '' ? $p->field_path : null;
            if (in_array($p->group_type, self::CHART_AGGREGATES, true)) {
                // The chart's format is its first value's (each value has its own, for later).
                if (! isset($config['measures']) && ($format = array_search($p->data_type, self::CHART_FORMATS, true))) {
                    $config['format'] = $format;
                }
                $config['measures'][] = array_filter(['agg' => $p->group_type, 'column' => $column, 'label' => $p->label_name], fn ($v) => $v !== null);
            } elseif ($p->is_criteria) {
                $raw = $p->getAttributes()['json_config'] ?? null;
                $extra = is_string($raw) && $raw !== '' ? (json_decode($raw, true) ?: []) : [];
                if (($extra['op'] ?? null) === 'range') {
                    // The column a dashboard's date range filters.
                    $config['date_field'] = $column;

                    continue;
                }
                $value = array_key_exists('value', $extra) ? $extra['value'] : $p->default_value;
                $config['filters'][] = array_filter(['column' => $column, 'op' => $extra['op'] ?? '=', 'value' => $value, 'label' => $p->label_name], fn ($v) => $v !== null);
            } elseif ($p->is_label) {
                $config['x'] = $column;
                if ($p->ref_meta_id && $p->display_field) {
                    $config['x_lookup'] = ['meta_id' => (int) $p->ref_meta_id, 'label_field' => $p->display_field];
                }
                if (in_array($p->data_type, self::CHART_BUCKETS, true)) {
                    $config['bucket'] = $p->data_type;
                }
                if (in_array($p->default_value, ['value', 'label'], true)) {
                    $config['sort'] = $p->default_value;
                }
                if (is_numeric($p->max_value)) {
                    $config['limit'] = (int) $p->max_value;
                }
            } elseif ($p->is_parent) {
                $config['split'] = $column;
            }
        }

        return $config;
    }

    /**
     * Replaces a chart's role params from json_config: one per value (group_type the aggregate,
     * field_path its column, empty to count rows, data_type its format: decimal, money or percent),
     * the group by column (is_label; data_type its bucket when it has one, default_value the sort,
     * max_value the limit, x_lookup as ref_meta_id + display_field), the split (is_parent), each
     * filter (is_criteria, default_value its value, json_config.op its operator) and the date
     * column a dashboard's range filters (is_criteria, data_type date, op "range"). Their drilldown
     * params stay.
     *
     * @param  array<string, mixed>  $config
     */
    private static function saveChart(int $metaId, array $config): void
    {
        self::chartRoles(DB::table('meta_params')->where('main_meta_id', $metaId)->whereNull('parent_id'))->delete();

        $rows = [];
        $add = function (array $row) use (&$rows): void {
            $rows[] = $row + ['field_path' => '', 'param_name' => $row['field_path'] ?? '', 'data_type' => 'string', 'is_show' => false, 'order_number' => count($rows) + 1];
        };
        foreach (array_slice(array_values(is_array($config['measures'] ?? null) ? $config['measures'] : []), 0, 4) as $m) {
            $agg = in_array($m['agg'] ?? 'count', self::CHART_AGGREGATES, true) ? ($m['agg'] ?? 'count') : 'count';
            $column = self::text($m['column'] ?? null, 255);
            $add(['field_path' => $column ?? '', 'param_name' => $column ?? $agg, 'data_type' => self::CHART_FORMATS[$config['format'] ?? ''] ?? 'decimal', 'group_type' => $agg, 'is_show' => true, 'label_name' => self::text($m['label'] ?? null, 255)]);
        }
        if ($x = self::text($config['x'] ?? null, 255)) {
            $lookup = is_array($config['x_lookup'] ?? null) ? $config['x_lookup'] : [];
            $add([
                'field_path' => $x, 'is_label' => true, 'is_show' => true, 'ref_meta_id' => self::metaId($lookup['meta_id'] ?? null), 'display_field' => self::text($lookup['label_field'] ?? null, 255),
                'data_type' => in_array($config['bucket'] ?? null, self::CHART_BUCKETS, true) ? $config['bucket'] : 'string',
                'default_value' => in_array($config['sort'] ?? null, ['value', 'label'], true) ? $config['sort'] : null,
                'max_value' => is_numeric($config['limit'] ?? null) ? (string) (int) $config['limit'] : null,
            ]);
        }
        if ($split = self::text($config['split'] ?? null, 255)) {
            $add(['field_path' => $split, 'is_parent' => true]);
        }
        foreach (is_array($config['filters'] ?? null) ? $config['filters'] : [] as $f) {
            if (! is_array($f) || ! ($column = self::text($f['column'] ?? null, 255))) {
                continue;
            }
            $value = $f['value'] ?? null;
            $add([
                'field_path' => $column, 'is_criteria' => true, 'label_name' => self::text($f['label'] ?? null, 255),
                'default_value' => is_scalar($value) ? mb_substr((string) $value, 0, 255) : null,
                // A number or true/false keeps its type there; default_value is text.
                'json_config' => json_encode(['op' => is_string($f['op'] ?? null) ? $f['op'] : '='] + (is_scalar($value) && ! is_string($value) ? ['value' => $value] : [])),
            ]);
        }
        if ($dateField = self::text($config['date_field'] ?? null, 255)) {
            $add(['field_path' => $dateField, 'is_criteria' => true, 'data_type' => 'date', 'json_config' => json_encode(['op' => 'range'])]);
        }
        $now = now();
        foreach ($rows as $row) {
            DB::table('meta_params')->insert($row + ['main_meta_id' => $metaId, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    /**
     * A matrix's position params as the json_config keys MatrixController reads.
     *
     * @param  iterable<MetaParam>  $params
     * @return array<string, mixed>
     */
    public static function matrixConfig(iterable $params): array
    {
        $config = [];
        $field = fn (MetaParam $p) => $p->field_path !== '' ? $p->field_path : null;
        foreach ($params as $p) {
            switch ($p->position) {
                case 'row':
                case 'column':
                    $side = $p->position === 'row' ? 'rows' : 'columns';
                    $config[$side] = array_filter(['meta_id' => $p->ref_meta_id ? (int) $p->ref_meta_id : null, 'label' => $p->display_field], fn ($v) => $v !== null);
                    if ($field($p) !== null) {
                        $config['cell'][$p->position] = $field($p);
                    }
                    if ($p->position === 'column' && in_array($p->group_type, ['sum', 'avg'], true)) {
                        $config['total'] = $p->group_type;
                    }
                    break;
                case 'value':
                    if ($field($p) !== null) {
                        $config['cell']['value'] = $field($p);
                        $config['cell']['type'] = in_array($p->data_type, ['integer', 'string'], true) ? $p->data_type : 'decimal';
                    }
                    if (in_array($p->group_type, ['min', 'max'], true)) {
                        $config['best'] = $p->group_type;
                    }
                    break;
                case 'weight':
                    if ($field($p) !== null) {
                        $config['weight'] = $field($p);
                    }
                    $total = ['avg' => 'weighted', 'sum' => 'amount'][$p->group_type] ?? null;
                    if ($total !== null) {
                        $config['total'] = $total;
                    }
                    break;
            }
        }
        if (isset($config['cell'])) {
            $config['cell'] = array_intersect_key([...['row' => null, 'column' => null, 'value' => null, 'type' => null], ...$config['cell']], $config['cell']);
        }

        return $config;
    }

    /**
     * Replaces a matrix's settings params from json_config:
     *   row     the table's row id column (position row); ref_meta_id the rows grid, display_field its label column
     *   column  the table's column id column (position column), the columns grid the same way;
     *           group_type the plain total each column adds up to: sum or avg
     *   value   the value column (position value), data_type decimal, integer or string;
     *           group_type the best value in a row: min or max
     *   weight  the rows grid's weight column (position weight); group_type avg is a weighted total
     *           (e.g. a KPI score), sum an amount (value × weight, e.g. price × qty)
     * A param is kept with an empty field_path when only its other settings are set.
     *
     * @param  array<string, mixed>  $config
     */
    private static function saveMatrix(int $metaId, array $config): void
    {
        DB::table('meta_params')->where('main_meta_id', $metaId)->whereIn('position', self::MATRIX_POSITIONS)->delete();

        $cell = is_array($config['cell'] ?? null) ? $config['cell'] : [];
        $total = in_array($config['total'] ?? null, ['sum', 'avg', 'weighted', 'amount'], true) ? $config['total'] : null;
        $best = in_array($config['best'] ?? null, ['min', 'max'], true) ? $config['best'] : null;
        $weight = self::text($config['weight'] ?? null, 255);
        $rows = [];
        foreach (['row' => 'rows', 'column' => 'columns'] as $position => $key) {
            $side = is_array($config[$key] ?? null) ? $config[$key] : [];
            $field = self::text($cell[$position] ?? null, 255);
            $group = $position === 'column' && in_array($total, ['sum', 'avg'], true) ? $total : null;
            if ($field !== null || isset($side['meta_id']) || isset($side['label']) || $group !== null) {
                $rows[] = ['position' => $position, 'field_path' => $field ?? '', 'data_type' => 'integer', 'group_type' => $group,
                    'ref_meta_id' => self::metaId($side['meta_id'] ?? null), 'display_field' => self::text($side['label'] ?? null, 255)];
            }
        }
        if (($value = self::text($cell['value'] ?? null, 255)) !== null || $best !== null) {
            $rows[] = ['position' => 'value', 'field_path' => $value ?? '', 'group_type' => $best,
                'data_type' => in_array($cell['type'] ?? null, ['integer', 'string'], true) ? $cell['type'] : 'decimal'];
        }
        if ($weight !== null || in_array($total, ['weighted', 'amount'], true)) {
            $rows[] = ['position' => 'weight', 'field_path' => $weight ?? '', 'data_type' => 'decimal',
                'group_type' => ['weighted' => 'avg', 'amount' => 'sum'][$total] ?? null];
        }
        $now = now();
        $order = (int) DB::table('meta_params')->where('main_meta_id', $metaId)->max('order_number');
        foreach ($rows as $row) {
            DB::table('meta_params')->insert($row + ['main_meta_id' => $metaId, 'param_name' => $row['field_path'] !== '' ? $row['field_path'] : $row['position'],
                'is_show' => false, 'order_number' => ++$order, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    /**
     * Gives $position to the meta's field $field (a top-level param; one is added, hidden, when the
     * meta has none for it), taking it from any other; no field takes it away.
     */
    private static function placeField(int $metaId, string $position, ?string $field, string $dataType): void
    {
        $params = fn () => DB::table('meta_params')->where('main_meta_id', $metaId)->whereNotIn('data_type', self::PARAM_TYPES);
        $params()->where('position', $position)->update(['position' => null]);
        if ($field === null) {
            return;
        }
        $id = $params()->whereNull('parent_id')->where('field_path', $field)->orderBy('order_number')->value('id');
        if ($id) {
            DB::table('meta_params')->where('id', $id)->update(['position' => $position]);

            return;
        }
        DB::table('meta_params')->insert([
            'main_meta_id' => $metaId, 'order_number' => (int) $params()->max('order_number') + 1, 'field_path' => $field, 'param_name' => $field,
            'data_type' => $dataType, 'is_show' => false, 'position' => $position, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** A sub type's code (a chart's kind, chart_column…), from its id. */
    private static function subTypeCode(mixed $id): ?string
    {
        if (! is_numeric($id)) {
            return null;
        }
        $types = &self::$subTypes[DB::connection()->getDatabaseName()];
        if (! isset($types[(int) $id])) {
            $types = DB::table('meta_types')->whereNotNull('parent_id')->pluck('code', 'id')->all();
        }

        return $types[(int) $id] ?? null;
    }

    /** A sub type's id from its code; null when there is none. */
    private static function subTypeId(string $code): ?int
    {
        $id = DB::table('meta_types')->whereNotNull('parent_id')->where('code', $code)->value('id');

        return $id === null ? null : (int) $id;
    }

    /** Replaces a workspace's header params: the fields shown, and the title field (is_label). */
    private static function saveHeader(int $metaId, mixed $header, mixed $title): void
    {
        DB::table('meta_params')->where('main_meta_id', $metaId)->where('data_type', 'header')->delete();
        $fields = array_values(array_unique(array_filter(is_array($header) ? $header : [], fn ($f) => is_string($f) && $f !== '')));
        $title = is_string($title) && $title !== '' ? $title : null;
        $rows = array_map(fn (string $f) => ['field' => $f, 'show' => true], $fields);
        if ($title !== null && ! in_array($title, $fields, true)) {
            $rows[] = ['field' => $title, 'show' => false];
        }
        foreach ($rows as $i => $row) {
            DB::table('meta_params')->insert([
                'main_meta_id' => $metaId, 'order_number' => $i + 1, 'field_path' => $row['field'], 'param_name' => $row['field'],
                'data_type' => 'header', 'is_show' => $row['show'], 'is_label' => $row['field'] === $title,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    /**
     * Saves a drilldown (of the meta, or of its column $parentId) as a drilldown param: ref_meta_id
     * the meta it opens, label_name its label, render_type where it opens, json_config anything
     * else, and one meta_meta_map row per value it passes. Without a meta to open it goes.
     * Without $replace a drilldown kept the old way (target and values as meta_meta_map rows of the
     * meta or column) is taken over.
     */
    private static function saveDrilldown(int $metaId, ?int $parentId, mixed $drill, bool $replace): void
    {
        $drill = is_array($drill) ? $drill : [];
        $old = self::oldDrilldownLinks($metaId, $parentId)->get();
        if (! $replace && $old->isNotEmpty() && ! is_numeric($drill['meta_id'] ?? null)) {
            $drill['meta_id'] = $old->first()->trg_meta_id;
            $drill['params'] = $old->filter(fn ($l) => $l->trg_path !== null && $l->trg_path !== '')
                ->mapWithKeys(fn ($l) => [$l->trg_path => (string) $l->src_path])->all();
        }
        self::oldDrilldownLinks($metaId, $parentId)->delete();

        $existing = DB::table('meta_params')->where('main_meta_id', $metaId)->where('data_type', 'drilldown')
            ->when($parentId === null, fn ($q) => $q->whereNull('parent_id'), fn ($q) => $q->where('parent_id', $parentId))->value('id');
        $target = self::metaId($drill['meta_id'] ?? null);
        if ($target === null) {
            if ($existing) {
                DB::table('meta_params')->where('id', $existing)->delete();
            }

            return;
        }

        $rest = array_diff_key($drill, ['meta_id' => 1, 'params' => 1, 'label' => 1, 'open_in' => 1]);
        $values = [
            'ref_meta_id' => $target,
            'label_name' => self::text($drill['label'] ?? null, 255),
            'render_type' => self::text($drill['open_in'] ?? null, 255),
            'json_config' => $rest === [] ? null : json_encode($rest),
            'updated_at' => now(),
        ];
        if ($existing) {
            DB::table('meta_params')->where('id', $existing)->update($values);
            $id = (int) $existing;
        } else {
            $id = DB::table('meta_params')->insertGetId([...$values,
                'main_meta_id' => $metaId, 'parent_id' => $parentId, 'order_number' => 0, 'field_path' => self::DRILLDOWN_FIELD,
                'param_name' => self::DRILLDOWN_FIELD, 'data_type' => 'drilldown', 'is_show' => false, 'created_at' => now(),
            ]);
        }

        DB::table('meta_meta_map')->where('src_param_id', $id)->where('type', 'drilldown')->delete();
        $pairs = is_array($drill['params'] ?? null) || is_object($drill['params'] ?? null) ? (array) $drill['params'] : [];
        foreach ($pairs as $to => $from) {
            if (! is_string($to) || $to === '' || ! is_scalar($from) || (string) $from === '') {
                continue;
            }
            DB::table('meta_meta_map')->insert([
                'src_meta_id' => $metaId, 'src_param_id' => $id, 'trg_meta_id' => $target, 'src_path' => (string) $from,
                'trg_path' => $to, 'type' => 'drilldown', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    /** Drilldown links kept the old way: on the meta itself (no param), or on the column. */
    private static function oldDrilldownLinks(int $metaId, ?int $columnId): Builder
    {
        return DB::table('meta_meta_map')->where('src_meta_id', $metaId)->where('type', 'drilldown')
            ->when($columnId === null, fn ($q) => $q->whereNull('src_param_id'), fn ($q) => $q->where('src_param_id', $columnId));
    }

    /** Columns whose drilldown is still kept the old way (json_config.drilldown, or links on the column) get a drilldown param. */
    private static function storeColumnDrilldowns(int $metaId): void
    {
        $columns = DB::table('meta_params')->where('main_meta_id', $metaId)->whereNotIn('data_type', self::PARAM_TYPES)
            ->where(fn ($q) => $q->where('json_config', 'like', '%"drilldown"%')
                ->orWhereIn('id', DB::table('meta_meta_map')->where('src_meta_id', $metaId)->where('type', 'drilldown')->whereNotNull('src_param_id')->select('src_param_id')))
            ->get(['id', 'json_config']);
        foreach ($columns as $column) {
            $config = json_decode((string) $column->json_config, true);
            $config = is_array($config) ? $config : [];
            self::saveDrilldown($metaId, (int) $column->id, $config['drilldown'] ?? null, false);
            if (array_key_exists('drilldown', $config)) {
                unset($config['drilldown']);
                DB::table('meta_params')->where('id', $column->id)->update(['json_config' => $config === [] ? null : json_encode($config)]);
            }
        }
    }

    // ---- Reading. ----

    /**
     * The model's values for these keys, leaving out empty ones (as a config without them).
     *
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    private static function present(object $row, array $keys): array
    {
        $out = [];
        foreach ($keys as $key) {
            $value = $row->{$key};
            if ($value !== null && $value !== '' && $value !== []) {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    /** A style rule in json_config's shape: {when, field, bold, italic, underline, color, background}. */
    private static function ruleOf(MetaStyle $rule): array
    {
        $styles = $rule->text_style ? explode(',', $rule->text_style) : [];

        return array_filter([
            'when' => $rule->criteria,
            'field' => $rule->param?->field_path,
            ...array_fill_keys(array_intersect(self::TEXT_STYLES, $styles), true),
            'color' => $rule->text_color,
            'background' => $rule->background_color,
        ], fn ($v) => $v !== null && $v !== '');
    }

    private static function text(mixed $value, int $max): ?string
    {
        return is_string($value) && trim($value) !== '' ? mb_substr(trim($value), 0, $max) : null;
    }

    private static function metaId(mixed $value): ?int
    {
        return is_numeric($value) && DB::table('metas')->where('id', (int) $value)->exists() ? (int) $value : null;
    }
}
