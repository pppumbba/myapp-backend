<?php

namespace App\Support;

use App\Http\Controllers\Api\V1\MetaDataController;
use App\Models\Meta;
use App\Models\MetaParam;
use App\Models\MetaType;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PDOException;

/**
 * A query meta: a SELECT drawn in the query builder and kept in meta_params, compiled to
 * the meta's query_string so grids, statements and other queries can read from it.
 *
 * A design is {tables, columns, where, having, unions, distinct, limit, offset}:
 *  - tables: [{key, source: table|query, name, meta_id, bind, x, y, join}] — key is the
 *    alias; a query source is any meta with a stored SELECT (see sources), read as a
 *    sub-query, its :named parameters filled by bind. Every table after the first has join
 *    {type: inner|left|right|cross, on: [{left, op, right}]}.
 *  - columns: [{expr, alias, label, data_type, show, aggregate, sort, sort_order}] — expr is
 *    an operand: {table, column} or {custom: "SQL expression"}. aggregate is group, sum,
 *    avg, min, max, count or count_distinct; with any of them the other shown columns are
 *    grouped by. sort is asc or desc, ordered by sort_order.
 *  - where, having: a group {logic: and|or, items: [group | condition]}; a condition is
 *    {left, aggregate?, op, value_type: value|param|column|custom, value, value2, right}.
 *    A param value is a :name the screen fills (a grid's filter); left empty, the
 *    condition is skipped, so (:name IS NULL OR …).
 *  - unions: [{meta_id, all}] — other query metas whose rows are added.
 *
 * Kept as params by data_type: table (param_name the alias, column_path the table,
 * ref_meta_id a query source, json_config {x, y, join}), column (field_path the alias,
 * expression_string the SQL, json_config {expr, aggregate, sort, sort_order}), where and
 * having (the root groups; groups and conditions nest under them by parent_id) and union;
 * distinct, limit and offset in the meta's json_config.query.
 */
class QueryDesign
{
    public const JOINS = ['inner' => 'INNER JOIN', 'left' => 'LEFT JOIN', 'right' => 'RIGHT JOIN', 'cross' => 'CROSS JOIN'];

    public const AGGREGATES = ['group', 'sum', 'avg', 'min', 'max', 'count', 'count_distinct'];

    public const OPERATORS = ['=', '<>', '<', '<=', '>', '>=', 'like', 'not_like', 'contains', 'starts', 'ends', 'in', 'not_in', 'between', 'not_between', 'null', 'not_null'];

    public const DATA_TYPES = ['string', 'text', 'integer', 'decimal', 'boolean', 'date', 'datetime', 'time'];

    public const MAX_TABLES = 20;

    private const MAX_DEPTH = 4;

    private const NAME = '/^[A-Za-z_]\w{0,63}$/';

    /** The empty design a new query starts with. */
    public static function blank(): array
    {
        return ['tables' => [], 'columns' => [], 'where' => self::group(), 'having' => self::group(), 'unions' => [], 'distinct' => false, 'limit' => null, 'offset' => null];
    }

    /** A query meta's design, read back from its params. */
    public static function load(Meta $meta): array
    {
        $params = MetaParam::where('main_meta_id', $meta->id)->orderBy('order_number')->orderBy('id')->get();

        return self::loadLevel($params, null, (array) ($meta->json_config['query'] ?? []));
    }

    /** The params directly under a param (or at the top). */
    private static function childrenOf(Collection $params, ?int $parentId): Collection
    {
        return $params->filter(fn (MetaParam $p) => $parentId === null ? $p->parent_id === null : (int) $p->parent_id === $parentId);
    }

    /** One level of a design: the params under $parentId, with its DISTINCT, limit and skip. */
    private static function loadLevel(Collection $params, ?int $parentId, array $options): array
    {
        $design = self::blank();
        $design['distinct'] = (bool) ($options['distinct'] ?? false);
        $design['limit'] = isset($options['limit']) ? (int) $options['limit'] : null;
        $design['offset'] = isset($options['offset']) ? (int) $options['offset'] : null;

        foreach (self::childrenOf($params, $parentId) as $p) {
            $c = $p->json_config ?? [];
            match ($p->data_type) {
                'table' => $design['tables'][] = [
                    'key' => $p->param_name, 'source' => $p->render_type === 'query' ? 'query' : 'table',
                    'name' => $p->column_path, 'meta_id' => $p->ref_meta_id, 'label' => $p->label_name,
                    'x' => (int) ($c['x'] ?? 0), 'y' => (int) ($c['y'] ?? 0), 'join' => $c['join'] ?? null, 'bind' => (object) ($c['bind'] ?? []),
                ],
                'union' => $design['unions'][] = ['meta_id' => $p->ref_meta_id, 'all' => (bool) ($c['all'] ?? false)],
                'where', 'having' => $design[$p->data_type] = self::loadGroup($p, $params),
                default => $design['columns'][] = [
                    'expr' => $c['expr'] ?? ['custom' => (string) $p->expression_string], 'alias' => $p->field_path,
                    'label' => $p->label_name, 'data_type' => $p->data_type, 'show' => (bool) $p->is_show,
                    'aggregate' => $c['aggregate'] ?? null, 'sort' => $c['sort'] ?? null, 'sort_order' => $c['sort_order'] ?? null,
                ],
            };
        }

        return $design;
    }

    /**
     * Checks a design, keeps it as the meta's params and saves its SQL as the query_string.
     *
     * @return array{design: array, sql: string}
     */
    public static function save(Meta $meta, array $input, ?int $userId = null): array
    {
        $design = self::normalize($input, $meta);
        $sql = self::compile($design);

        DB::transaction(function () use ($meta, $design, $sql, $userId) {
            MetaParam::where('main_meta_id', $meta->id)->get()->each->delete();
            $order = 0;
            $make = function (array $values) use ($meta, &$order) {
                return MetaParam::create($values + ['main_meta_id' => $meta->id, 'order_number' => ++$order]);
            };

            self::saveLevel($design, null, $make);

            $config = $meta->json_config ?? [];
            $config['query'] = self::options($design);
            if (! $config['query']) {
                unset($config['query']);
            }
            $meta->update(['query_string' => $sql, 'json_config' => $config] + ($userId ? ['updated_by' => $userId] : []));
        });

        return ['design' => self::load($meta->fresh()), 'sql' => $sql];
    }

    /** One level of a design as params under $parentId. */
    private static function saveLevel(array $design, ?int $parentId, callable $make): void
    {
        foreach ($design['tables'] as $t) {
            $make([
                'parent_id' => $parentId, 'data_type' => 'table', 'param_name' => $t['key'], 'field_path' => $t['key'],
                'label_name' => $t['label'], 'column_path' => $t['name'], 'ref_meta_id' => $t['meta_id'],
                'render_type' => $t['source'], 'is_show' => false,
                'json_config' => ['x' => $t['x'], 'y' => $t['y']] + ($t['join'] ? ['join' => $t['join']] : []) + ($t['bind'] ? ['bind' => $t['bind']] : []),
            ]);
        }
        foreach ($design['columns'] as $c) {
            $make([
                'parent_id' => $parentId, 'data_type' => $c['data_type'], 'param_name' => $c['alias'], 'field_path' => $c['alias'],
                'label_name' => $c['label'], 'is_show' => $c['show'], 'expression_string' => self::operand($c['expr']),
                'json_config' => array_filter(['expr' => $c['expr'], 'aggregate' => $c['aggregate'], 'sort' => $c['sort'], 'sort_order' => $c['sort_order']], fn ($v) => $v !== null),
            ]);
        }
        foreach (['where', 'having'] as $kind) {
            if ($design[$kind]['items']) {
                self::saveGroup($design[$kind], $kind, $parentId, $make);
            }
        }
        foreach ($design['unions'] as $u) {
            $make([
                'parent_id' => $parentId, 'data_type' => 'union', 'param_name' => 'union', 'field_path' => 'union', 'ref_meta_id' => $u['meta_id'],
                'is_show' => false, 'json_config' => ['all' => $u['all']],
            ]);
        }
    }

    /** A level's DISTINCT, limit and skip, as kept in json_config. */
    private static function options(array $design): array
    {
        return array_filter(['distinct' => $design['distinct'] ?: null, 'limit' => $design['limit'], 'offset' => $design['offset']], fn ($v) => $v !== null);
    }

    /** The SELECT a (normalized) design stands for. */
    public static function compile(array $design): string
    {
        abort_if(! $design['tables'], 422, 'Drag a table or view onto the canvas first.');
        $shown = array_values(array_filter($design['columns'], fn ($c) => $c['show']));
        abort_if(! $shown, 422, 'Tick at least one column to select.');
        $g = DB::connection()->getQueryGrammar();

        $select = array_map(fn ($c) => self::aggregate($c['aggregate'], $c['expr']).' AS '.$g->wrap($c['alias']), $shown);
        $sql = 'SELECT '.($design['distinct'] ? 'DISTINCT ' : '').implode(', ', $select);

        foreach ($design['tables'] as $i => $t) {
            $source = $t['source'] === 'query'
                ? '('.self::sourceSql((int) $t['meta_id'], (array) ($t['bind'] ?? [])).') AS '.$g->wrap($t['key'])
                : $g->wrapTable($t['name']).' AS '.$g->wrap($t['key']);
            if ($i === 0) {
                $sql .= "\nFROM {$source}";

                continue;
            }
            $join = $t['join'];
            $sql .= "\n".self::JOINS[$join['type']].' '.$source;
            if ($join['type'] !== 'cross') {
                $sql .= ' ON '.implode(' AND ', array_map(fn ($on) => self::operand($on['left']).' '.$on['op'].' '.self::operand($on['right']), $join['on']));
            }
        }

        if ($where = self::condition($design['where'], false)) {
            $sql .= "\nWHERE {$where}";
        }

        $aggregated = collect($design['columns'])->contains(fn ($c) => $c['aggregate'] !== null);
        if ($aggregated) {
            $groups = collect($design['columns'])
                ->filter(fn ($c) => $c['aggregate'] === 'group' || ($c['aggregate'] === null && $c['show']))
                ->map(fn ($c) => self::operand($c['expr']))->unique()->values();
            if ($groups->isNotEmpty()) {
                $sql .= "\nGROUP BY ".$groups->implode(', ');
            }
        }

        if ($having = self::condition($design['having'], true)) {
            $sql .= "\nHAVING {$having}";
        }

        $sorts = collect($design['columns'])->filter(fn ($c) => $c['sort'] !== null)
            ->sortBy(fn ($c, $i) => [$c['sort_order'] ?? PHP_INT_MAX, $i])
            ->map(fn ($c) => ($c['show'] ? $g->wrap($c['alias']) : self::aggregate($c['aggregate'], $c['expr'])).' '.strtoupper($c['sort']));
        if ($sorts->isNotEmpty()) {
            $sql .= "\nORDER BY ".$sorts->implode(', ');
        }

        if ($design['limit'] !== null || $design['offset'] !== null) {
            // SQLite and MySQL both need a LIMIT before an OFFSET.
            $sql .= "\nLIMIT ".($design['limit'] ?? PHP_INT_MAX).($design['offset'] ? " OFFSET {$design['offset']}" : '');
        }

        if ($design['unions']) {
            $sql = 'SELECT * FROM ('.$sql.') AS '.$g->wrap('u0');
            foreach ($design['unions'] as $i => $u) {
                $sql .= "\nUNION ".($u['all'] ? 'ALL ' : '').'SELECT * FROM ('.self::sourceSql((int) $u['meta_id']).') AS '.$g->wrap('u'.($i + 1));
            }
        }

        return $sql;
    }

    /**
     * Checks a design sent by the builder and gives it back in its stored shape: names that
     * exist, operands that name a table on the canvas and a column it has, known operators.
     * Stops with 422 on the first problem.
     */
    public static function normalize(array $input, Meta $meta): array
    {
        $columnsOf = [];
        $tables = self::checkTables((array) ($input['tables'] ?? []), $meta, $columnsOf);

        return ['tables' => $tables] + self::checkRest($input, $meta, $columnsOf);
    }

    /**
     * The tables: unique aliases, sources that exist, joins on
     * columns they have. Fills $columnsOf (alias => column names).
     */
    private static function checkTables(array $tables, Meta $meta, array &$columnsOf): array
    {
        $tables = array_values(array_filter($tables, 'is_array'));
        abort_if(count($tables) > self::MAX_TABLES, 422, 'A query can join up to '.self::MAX_TABLES.' tables.');
        $out = [];
        foreach ($tables as $i => $t) {
            $key = (string) ($t['key'] ?? '');
            abort_unless(preg_match(self::NAME, $key), 422, __('":key" can\'t be a table\'s alias: use letters, digits and _.', ['key' => $key]));
            abort_if(isset($columnsOf[$key]), 422, __('Two tables are both called ":key" Give one another alias.', ['key' => $key]));
            $source = ($t['source'] ?? 'table') === 'query' ? 'query' : 'table';
            $bind = [];
            $metaId = null;
            if ($source === 'query') {
                $sub = self::queryMeta((int) ($t['meta_id'] ?? 0), $meta);
                $columnsOf[$key] = self::queryColumns($sub);
                $name = null;
                $metaId = $sub->id;
                $label = $sub->name;
                // In FROM it can't see the other tables (that needs LATERAL), so values and parameters only.
                $bind = self::checkBind($t['bind'] ?? [], $sub);
            } else {
                $name = (string) ($t['name'] ?? '');
                $columnsOf[$key] = array_column(self::columns($name), 'name');
                $label = $name;
            }

            $join = null;
            if ($i > 0) {
                $j = (array) ($t['join'] ?? []);
                $type = $j['type'] ?? 'inner';
                abort_unless(isset(self::JOINS[$type]), 422, __('":key" has an unknown join ":type".', ['key' => $key, 'type' => $type]));
                $on = [];
                if ($type !== 'cross') {
                    foreach (array_filter((array) ($j['on'] ?? []), 'is_array') as $cond) {
                        $op = (string) ($cond['op'] ?? '=');
                        abort_unless(in_array($op, ['=', '<>', '<', '<=', '>', '>='], true), 422, __('A join can\'t compare with ":op".', ['op' => $op]));
                        $on[] = ['left' => self::checkColumn($cond['left'] ?? null, $columnsOf), 'op' => $op, 'right' => self::checkColumn($cond['right'] ?? null, $columnsOf)];
                    }
                    abort_if(! $on, 422, __('Connect ":key" to another table: drag a column onto the matching one, or make it a cross join.', ['key' => $key]));
                }
                $join = ['type' => $type, 'on' => $on];
            }

            $out[] = [
                'key' => $key, 'source' => $source, 'name' => $name, 'meta_id' => $metaId, 'label' => $label,
                'x' => (int) ($t['x'] ?? 0), 'y' => (int) ($t['y'] ?? 0), 'join' => $join, 'bind' => $bind,
            ];
        }

        return $out;
    }

    /** The columns, conditions, unions, DISTINCT, limit and skip, their operands checked against $columnsOf. */
    private static function checkRest(array $input, Meta $meta, array $columnsOf): array
    {
        $design = ['columns' => [], 'unions' => []];
        $aliases = [];
        foreach (array_values(array_filter((array) ($input['columns'] ?? []), 'is_array')) as $c) {
            $alias = (string) ($c['alias'] ?? '');
            abort_unless(preg_match(self::NAME, $alias), 422, __('":alias" can\'t be a column\'s name: use letters, digits and _.', ['alias' => $alias]));
            abort_if(in_array($alias, $aliases, true), 422, __('Two columns are both called ":alias". Rename one.', ['alias' => $alias]));
            $aliases[] = $alias;
            $aggregate = $c['aggregate'] ?? null;
            abort_unless($aggregate === null || in_array($aggregate, self::AGGREGATES, true), 422, __('":alias" has an unknown total ":aggregate".', ['alias' => $alias, 'aggregate' => $aggregate]));
            $sort = $c['sort'] ?? null;
            $type = $c['data_type'] ?? 'string';
            $design['columns'][] = [
                'expr' => self::checkOperand($c['expr'] ?? null, $columnsOf),
                'alias' => $alias,
                'label' => is_string($c['label'] ?? null) && trim($c['label']) !== '' ? mb_substr(trim($c['label']), 0, 255) : null,
                'data_type' => in_array($type, self::DATA_TYPES, true) ? $type : 'string',
                'show' => (bool) ($c['show'] ?? true),
                'aggregate' => $aggregate,
                'sort' => in_array($sort, ['asc', 'desc'], true) ? $sort : null,
                'sort_order' => is_numeric($c['sort_order'] ?? null) ? (int) $c['sort_order'] : null,
            ];
        }

        $design['where'] = self::checkGroup((array) ($input['where'] ?? []), $columnsOf, false, 1);
        $design['having'] = self::checkGroup((array) ($input['having'] ?? []), $columnsOf, true, 1);

        foreach (array_filter((array) ($input['unions'] ?? []), 'is_array') as $u) {
            $design['unions'][] = ['meta_id' => self::queryMeta((int) ($u['meta_id'] ?? 0), $meta)->id, 'all' => (bool) ($u['all'] ?? false)];
        }

        $design['distinct'] = (bool) ($input['distinct'] ?? false);
        $limit = $input['limit'] ?? null;
        $offset = $input['offset'] ?? null;
        abort_unless($limit === null || $limit === '' || (is_numeric($limit) && $limit >= 1), 422, 'The row limit must be 1 or more.');
        abort_unless($offset === null || $offset === '' || (is_numeric($offset) && $offset >= 0), 422, 'Skip must be 0 or more rows.');
        $design['limit'] = $limit === null || $limit === '' ? null : (int) $limit;
        $design['offset'] = $offset === null || $offset === '' || (int) $offset === 0 ? null : (int) $offset;

        return $design;
    }

    /**
     * The tables and views a query can read: every one in the database but the system's own.
     *
     * @return list<array{name: string, type: string}>
     */
    public static function tables(): array
    {
        // Only the app's own database: the server may hold others.
        $schema = Schema::getCurrentSchemaName();
        $list = [];
        foreach (Schema::getTables($schema) as $t) {
            $list[] = ['name' => $t['name'], 'type' => 'table'];
        }
        foreach (Schema::getViews($schema) as $v) {
            $list[] = ['name' => $v['name'], 'type' => 'view'];
        }
        $list = array_values(array_filter($list, fn ($t) => self::allowed($t['name'])));
        usort($list, fn ($a, $b) => strcmp($a['name'], $b['name']));

        return $list;
    }

    /**
     * A table's or view's columns, with the type a param would have, and its foreign keys.
     *
     * @return list<array{name: string, type: string, data_type: string, nullable: bool}>
     */
    public static function columns(string $table): array
    {
        abort_unless(preg_match('/^[A-Za-z_][\w$]*$/', $table) && self::allowed($table), 422, __('":table" can\'t be used in a query.', ['table' => $table]));
        abort_unless(Schema::hasTable($table) || Schema::hasView($table), 422, __('There is no table or view called ":table".', ['table' => $table]));

        return array_map(fn ($c) => [
            'name' => $c['name'], 'type' => $c['type'], 'data_type' => self::dataType($c['type_name'], $c['type']), 'nullable' => (bool) $c['nullable'],
        ], Schema::getColumns($table));
    }

    /**
     * A table's foreign keys: which of its columns point at which table's column.
     *
     * @return list<array{columns: list<string>, foreign_table: string, foreign_columns: list<string>}>
     */
    public static function foreignKeys(string $table): array
    {
        if (! Schema::hasTable($table)) {
            return [];
        }

        return array_values(array_map(fn ($f) => [
            'columns' => $f['columns'], 'foreign_table' => $f['foreign_table'], 'foreign_columns' => $f['foreign_columns'],
        ], array_filter(Schema::getForeignKeys($table), fn ($f) => self::allowed($f['foreign_table']))));
    }

    /**
     * The :named parameters a query's SQL uses (besides the built-ins), in order.
     *
     * @return list<string>
     */
    public static function namedParams(string $sql): array
    {
        [, , $names] = NamedSql::bind($sql, []);

        return array_values(array_diff(array_unique($names), ['user_id', 'today']));
    }

    /**
     * Makes a datagrid that reads this query (its ref_meta_id): a column for each selected
     * column, and a hidden filter for each :name, typed like the column it is compared with.
     */
    public static function makeGrid(Meta $query, ?int $userId = null, ?string $code = null): Meta
    {
        return DB::transaction(function () use ($query, $userId, $code) {
            $base = $code ?? Str::limit(preg_replace('/_query$/', '', $query->code), 58, '').'_grid';
            $code = $base;
            for ($n = 2; Meta::where('code', $code)->exists(); $n++) {
                $code = "{$base}_{$n}";
            }
            $grid = Meta::create([
                'code' => $code, 'name' => $query->name, 'type_id' => MetaType::where('code', 'datagrid')->value('id'),
                'ref_meta_id' => $query->id, 'description' => $query->description, 'is_active' => true,
                'created_by' => $userId, 'updated_by' => $userId,
            ]);

            $order = 0;
            $columns = MetaParam::where('main_meta_id', $query->id)->whereNull('parent_id')->where('is_show', true)
                ->whereNotIn('data_type', ['table', 'union', 'where', 'having'])->orderBy('order_number')->get();
            foreach ($columns as $c) {
                MetaParam::create([
                    'main_meta_id' => $grid->id, 'order_number' => ++$order, 'field_path' => $c->field_path, 'param_name' => $c->field_path,
                    'label_name' => $c->label_name ?: Str::headline($c->field_path), 'data_type' => $c->data_type,
                    'is_show' => true, 'is_primary' => $c->field_path === 'id', 'is_criteria' => in_array($c->data_type, ['string', 'text'], true),
                    'render_type' => $c->data_type === 'decimal' ? 'money' : null,
                ]);
            }
            $types = self::paramTypes(self::load($query));
            foreach (self::namedParams((string) $query->query_string) as $name) {
                if (! $columns->contains('field_path', $name)) {
                    MetaParam::create([
                        'main_meta_id' => $grid->id, 'order_number' => ++$order, 'field_path' => $name, 'param_name' => $name,
                        'label_name' => Str::headline($name), 'data_type' => $types[$name] ?? 'string', 'is_show' => false, 'is_criteria' => true,
                    ]);
                }
            }

            return $grid;
        });
    }

    /**
     * Each :name's data type: that of the column its condition compares it with.
     *
     * @return array<string, string>
     */
    private static function paramTypes(array $design): array
    {
        $tables = collect($design['tables'])->keyBy('key');
        $types = [];
        $walk = function (array $group) use (&$walk, &$types, $tables) {
            foreach ($group['items'] as $item) {
                if (($item['type'] ?? null) === 'group') {
                    $walk($item);
                } elseif (($item['value_type'] ?? null) === 'param' && isset($item['left']['table'])) {
                    $table = $tables->get($item['left']['table']);
                    if ($table && $table['source'] === 'table') {
                        $column = collect(self::columns($table['name']))->firstWhere('name', $item['left']['column']);
                        $types[$item['value']] ??= $column['data_type'] ?? 'string';
                    }
                }
            }
        };
        $walk($design['where']);
        $walk($design['having']);

        return $types;
    }

    /**
     * For a meta that reads a query meta: that query's sorted columns the meta has, in order,
     * as [column, dir]. Empty when it reads none or the query sorts by none of them.
     *
     * @param  list<string>  $columns
     * @return list<array{0: string, 1: string}>
     */
    public static function defaultOrder(Meta $meta, array $columns): array
    {
        if (trim((string) $meta->query_string) !== '' || trim((string) $meta->table_name) !== '' || self::readFrom($meta) === null) {
            return [];
        }

        return collect(self::load(Meta::find($meta->ref_meta_id))['columns'])
            ->filter(fn ($c) => $c['sort'] && $c['show'] && in_array($c['alias'], $columns, true))
            ->sortBy(fn ($c, $i) => [$c['sort_order'] ?? PHP_INT_MAX, $i])
            ->map(fn ($c) => [$c['alias'], $c['sort']])->values()->all();
    }

    /** The SQL of the query meta this meta's ref_meta_id names, if it names one that has some. */
    public static function readFrom(Meta $meta): ?string
    {
        if (! $meta->ref_meta_id) {
            return null;
        }
        $query = Meta::with('type')->find($meta->ref_meta_id);
        $sql = $query?->type?->code === 'query' ? trim((string) $query->query_string) : '';

        return $sql === '' ? null : $sql;
    }

    /** Whether a query may read this table: not one of the system's own (metas, workflows, users, tags…). */
    public static function allowed(string $table): bool
    {
        $name = strtolower($table);

        return ! in_array($name, [...MetaDataController::BLOCKED_TABLES, 'tags', 'session_values'], true)
            && ! preg_match('/^(meta_|wfm_|sqlite_)/', $name);
    }

    /**
     * The metas whose stored SELECT can be a sub-query: every meta with a query_string that
     * reads (query, datagrid, statement, chart, get…), with the :named parameters it takes.
     *
     * @return list<array{id: int, code: string, name: string, type: ?string, params: list<string>}>
     */
    public static function sources(): array
    {
        return Meta::with('type')->whereNotNull('query_string')->where('query_string', '<>', '')->orderBy('name')->get()
            ->filter(fn (Meta $m) => self::isSelect($m))
            ->map(fn (Meta $m) => ['id' => $m->id, 'code' => $m->code, 'name' => $m->name, 'type' => $m->type?->code, 'params' => self::namedParams((string) $m->query_string)])
            ->values()->all();
    }

    /** The column names a stored query gives. */
    public static function queryColumns(Meta $query): array
    {
        return array_column(self::describe($query), 'name');
    }

    /**
     * A stored query's columns as the database gives them (it is run for no rows, with its
     * parameters empty), typed like the meta's params of the same name where it has them.
     *
     * @return list<array{name: string, type: string, data_type: string, nullable: bool}>
     */
    public static function describe(Meta $query): array
    {
        abort_unless(self::isSelect($query), 422, __('":name" has no stored SELECT to read from.', ['name' => $query->name]));
        [$sql, $bindings] = NamedSql::bind('SELECT * FROM ('.self::sourceSql($query->id).') AS '.DB::connection()->getQueryGrammar()->wrap('d').' LIMIT 0', []);
        try {
            $statement = DB::connection()->getPdo()->prepare($sql);
            $statement->execute($bindings);
        } catch (PDOException $e) {
            abort(422, "\"{$query->name}\" doesn't run as a sub-query: ".Str::limit($e->getMessage(), 300));
        }

        $known = MetaParam::where('main_meta_id', $query->id)->whereNull('parent_id')->pluck('data_type', 'field_path');
        $columns = [];
        for ($i = 0; $i < $statement->columnCount(); $i++) {
            $column = $statement->getColumnMeta($i);
            $type = (string) ($column['native_type'] ?? '');
            $columns[] = [
                'name' => $column['name'], 'type' => $type, 'nullable' => true,
                'data_type' => in_array($known[$column['name']] ?? null, self::DATA_TYPES, true) ? $known[$column['name']] : self::dataType($type, $type),
            ];
        }

        return $columns;
    }

    private static function group(string $logic = 'and', array $items = []): array
    {
        return ['logic' => $logic, 'items' => $items];
    }

    private static function loadGroup(MetaParam $group, $params): array
    {
        $items = [];
        foreach ($params->where('parent_id', $group->id) as $p) {
            $items[] = $p->data_type === 'group' ? ['type' => 'group'] + self::loadGroup($p, $params) : ['type' => 'condition'] + ($p->json_config ?? []);
        }

        return self::group(($group->json_config['logic'] ?? 'and') === 'or' ? 'or' : 'and', $items);
    }

    private static function saveGroup(array $group, string $type, ?int $parentId, callable $make): void
    {
        $param = $make(['data_type' => $type, 'param_name' => $type, 'field_path' => $type, 'parent_id' => $parentId, 'is_show' => false, 'json_config' => ['logic' => $group['logic']]]);
        foreach ($group['items'] as $item) {
            if (($item['type'] ?? null) === 'group') {
                self::saveGroup($item, 'group', $param->id, $make);
            } else {
                $make(['data_type' => 'condition', 'param_name' => 'condition', 'field_path' => 'condition', 'parent_id' => $param->id, 'is_show' => false, 'json_config' => array_diff_key($item, ['type' => 1])]);
            }
        }
    }

    private static function checkGroup(array $group, array $columnsOf, bool $having, int $depth): array
    {
        abort_if($depth > self::MAX_DEPTH, 422, 'Groups of conditions can only be nested '.self::MAX_DEPTH.' deep.');
        $items = [];
        foreach (array_filter((array) ($group['items'] ?? []), 'is_array') as $item) {
            if (($item['type'] ?? null) === 'group') {
                $sub = self::checkGroup($item, $columnsOf, $having, $depth + 1);
                if ($sub['items']) {
                    $items[] = ['type' => 'group'] + $sub;
                }

                continue;
            }
            $items[] = ['type' => 'condition'] + self::checkCondition($item, $columnsOf, $having);
        }

        return self::group(($group['logic'] ?? 'and') === 'or' ? 'or' : 'and', $items);
    }

    private static function checkCondition(array $c, array $columnsOf, bool $having): array
    {
        $op = (string) ($c['op'] ?? '=');
        abort_unless(in_array($op, self::OPERATORS, true), 422, __('Unknown comparison ":op".', ['op' => $op]));
        $aggregate = $having ? ($c['aggregate'] ?? null) : null;
        abort_unless($aggregate === null || in_array($aggregate, array_diff(self::AGGREGATES, ['group']), true), 422, __('Unknown total ":aggregate".', ['aggregate' => $aggregate]));
        $out = ['left' => self::checkOperand($c['left'] ?? null, $columnsOf), 'aggregate' => $aggregate, 'op' => $op, 'value_type' => 'value', 'value' => null, 'value2' => null, 'right' => null];
        if (in_array($op, ['null', 'not_null'], true)) {
            return $out;
        }

        $valueType = $c['value_type'] ?? 'value';
        abort_unless(in_array($valueType, ['value', 'param', 'column', 'custom'], true), 422, __('Unknown kind of value ":valuetype".', ['valuetype' => $valueType]));
        $out['value_type'] = $valueType;
        if ($valueType === 'param') {
            $name = ltrim((string) ($c['value'] ?? ''), ':');
            abort_unless(preg_match(self::NAME, $name), 422, __('":name" can\'t be a parameter\'s name: use letters, digits and _.', ['name' => $name]));
            $out['value'] = $name;
        } elseif ($valueType === 'column' || $valueType === 'custom') {
            $out['right'] = self::checkOperand($valueType === 'custom' ? ['custom' => $c['right']['custom'] ?? $c['value'] ?? ''] : ($c['right'] ?? null), $columnsOf);
        } else {
            $value = $c['value'] ?? '';
            $out['value'] = is_array($value) ? array_values(array_map('strval', array_filter($value, 'is_scalar'))) : (string) $value;
            if (in_array($op, ['between', 'not_between'], true)) {
                $out['value2'] = (string) ($c['value2'] ?? '');
            }
        }

        return $out;
    }

    /** A {table, column} operand that names a table on the canvas and one of its columns. */
    private static function checkColumn(mixed $operand, array $columnsOf): array
    {
        $table = is_array($operand) ? (string) ($operand['table'] ?? '') : '';
        $column = is_array($operand) ? (string) ($operand['column'] ?? '') : '';
        abort_unless(isset($columnsOf[$table]), 422, __('There\'s no table ":table" on the canvas.', ['table' => $table]));
        abort_unless(in_array($column, $columnsOf[$table], true), 422, __('":table" has no column ":column".', ['table' => $table, 'column' => $column]));

        return ['table' => $table, 'column' => $column];
    }

    /** A column operand, or a custom SQL expression (builders write SQL as they do in query_string). */
    private static function checkOperand(mixed $operand, array $columnsOf): array
    {
        if (is_array($operand) && array_key_exists('custom', $operand)) {
            $sql = trim((string) $operand['custom']);
            abort_if($sql === '', 422, 'An expression is empty.');
            abort_if(mb_strlen($sql) > 2000 || str_contains($sql, ';'), 422, 'An expression must be one SQL expression, without ;.');

            return ['custom' => $sql];
        }

        return self::checkColumn($operand, $columnsOf);
    }

    /**
     * What fills a stored query's :named parameters, by name: {value} or {param} (a parameter
     * of this query). A name left out stays a parameter of this query.
     */
    private static function checkBind(mixed $bind, Meta $sub): array
    {
        $names = self::namedParams((string) $sub->query_string);
        $out = [];
        foreach ((array) $bind as $name => $value) {
            if (! is_array($value) || $value === [] || (array_key_exists('param', $value) && trim((string) $value['param']) === '')) {
                continue;
            }
            abort_unless(in_array($name, $names, true), 422, __('":name" has no parameter ::name2.', ['name' => $sub->name, 'name2' => $name]));
            if (array_key_exists('value', $value)) {
                $out[$name] = ['value' => is_scalar($value['value']) ? (string) $value['value'] : ''];
            } else {
                abort_unless(array_key_exists('param', $value), 422, __('::name of ":name2" takes a value or a parameter.', ['name' => $name, 'name2' => $sub->name]));
                $param = ltrim((string) $value['param'], ':');
                abort_unless(preg_match(self::NAME, $param), 422, __('":param" can\'t be a parameter\'s name: use letters, digits and _.', ['param' => $param]));
                $out[$name] = ['param' => $param];
            }
        }

        return $out;
    }

    /** An operand as SQL. */
    private static function operand(array $operand): string
    {
        $grammar = DB::connection()->getQueryGrammar();

        return isset($operand['custom']) ? $operand['custom'] : $grammar->wrap($operand['table'].'.'.$operand['column']);
    }

    private static function isSelect(Meta $meta): bool
    {
        $meta->loadMissing('type');

        return $meta->type?->code !== 'stage_query' && preg_match('/^\s*(\(\s*)*(select|with)\b/i', (string) $meta->query_string) === 1;
    }

    private static function aggregate(?string $aggregate, array $expr): string
    {
        $sql = self::operand($expr);

        return match ($aggregate) {
            null, 'group' => $sql,
            'count_distinct' => "COUNT(DISTINCT {$sql})",
            default => strtoupper($aggregate)."({$sql})",
        };
    }

    /** A group of conditions as SQL, or '' when it has none. */
    private static function condition(array $group, bool $having): string
    {
        $parts = [];
        foreach ($group['items'] as $item) {
            $sql = ($item['type'] ?? null) === 'group' ? self::condition($item, $having) : self::comparison($item);
            if ($sql !== '') {
                $parts[] = count($group['items']) > 1 ? "({$sql})" : $sql;
            }
        }

        return implode($group['logic'] === 'or' ? ' OR ' : ' AND ', $parts);
    }

    private static function comparison(array $c): string
    {
        $op = $c['op'];
        $left = self::aggregate($c['aggregate'] ?? null, $c['left']);
        if ($op === 'null' || $op === 'not_null') {
            return $left.($op === 'null' ? ' IS NULL' : ' IS NOT NULL');
        }

        $pdo = DB::connection()->getPdo();
        $literal = fn (string $v) => is_numeric($v) && ! preg_match('/^0\d/', $v) ? $v : $pdo->quote($v);
        $sqlite = DB::connection()->getDriverName() === 'sqlite';
        $concat = fn (string ...$parts) => $sqlite ? implode(' || ', $parts) : 'CONCAT('.implode(', ', $parts).')';

        if ($c['value_type'] === 'param') {
            $p = ':'.$c['value'];
            $right = match ($op) {
                'contains' => $concat("'%'", $p, "'%'"),
                'starts' => $concat($p, "'%'"),
                'ends' => $concat("'%'", $p),
                default => $p,
            };
            $test = match ($op) {
                'between', 'not_between', 'in', 'not_in' => $left.' '.($op === 'not_in' || $op === 'not_between' ? '<>' : '=')." {$p}",
                default => $left.' '.self::sqlOperator($op).' '.$right,
            };

            // An empty parameter leaves its condition out, so a filter left empty shows everything.
            return "({$p} IS NULL OR {$test})";
        }

        if (in_array($c['value_type'], ['column', 'custom'], true)) {
            $right = self::operand($c['right']);
            if ($op === 'in' || $op === 'not_in') {
                return $left.($op === 'in' ? ' IN ' : ' NOT IN ').(str_starts_with($right, '(') ? $right : "({$right})");
            }

            return $left.' '.self::sqlOperator($op).' '.$right;
        }

        $value = $c['value'];
        if (in_array($op, ['in', 'not_in'], true)) {
            $list = is_array($value) ? $value : array_map('trim', explode(',', (string) $value));
            $list = array_values(array_filter($list, fn ($v) => $v !== ''));

            return $list ? $left.($op === 'in' ? ' IN ' : ' NOT IN ').'('.implode(', ', array_map($literal, $list)).')' : ($op === 'in' ? '1 = 0' : '1 = 1');
        }
        $value = is_array($value) ? implode(',', $value) : (string) $value;
        if (in_array($op, ['between', 'not_between'], true)) {
            return $left.($op === 'between' ? ' BETWEEN ' : ' NOT BETWEEN ').$literal($value).' AND '.$literal((string) $c['value2']);
        }

        return $left.' '.self::sqlOperator($op).' '.match ($op) {
            'contains' => $pdo->quote('%'.$value.'%'),
            'starts' => $pdo->quote($value.'%'),
            'ends' => $pdo->quote('%'.$value),
            'like', 'not_like' => $pdo->quote($value),
            default => $literal($value),
        };
    }

    private static function sqlOperator(string $op): string
    {
        return match ($op) {
            // Contains, starts and ends ignore case, as MySQL's LIKE does; PostgreSQL needs ILIKE for that.
            'contains', 'starts', 'ends' => strtoupper(DbDialect::like()),
            'like' => 'LIKE',
            'not_like' => 'NOT LIKE',
            default => $op,
        };
    }

    /**
     * A stored query this one may read: a meta with a SELECT in its query_string (see
     * sources), not itself, nor one that reads it back.
     */
    private static function queryMeta(int $id, Meta $self): Meta
    {
        $query = Meta::with('type')->find($id);
        abort_unless($query, 422, 'That stored query no longer exists.');
        abort_if($query->type?->code === 'query' && trim((string) $query->query_string) === '', 422, __('":name" has no SQL yet: save its design first.', ['name' => $query->name]));
        abort_unless(self::isSelect($query), 422, __('":name" has no stored SELECT to read from.', ['name' => $query->name]));
        abort_if($query->id === $self->id || self::reads($query, $self->id, 0), 422, __('":name" reads this query, so this one can\'t read it back.', ['name' => $query->name]));

        return $query;
    }

    /** Whether a query reads another (by tables and unions, at any depth). */
    private static function reads(Meta $query, int $target, int $depth): bool
    {
        if ($depth > 8) {
            return true;
        }
        $params = MetaParam::where('main_meta_id', $query->id)->get();
        $refs = $params->whereIn('data_type', ['table', 'union'])->pluck('ref_meta_id')->filter()->all();
        foreach (array_unique($refs) as $ref) {
            if ((int) $ref === $target || (($m = Meta::find($ref)) && self::reads($m, $target, $depth + 1))) {
                return true;
            }
        }

        return false;
    }

    /** A stored query's SQL, with what fills its :named parameters put in (see checkBind). */
    private static function sourceSql(int $metaId, array $bind = []): string
    {
        return self::bindSql(rtrim(trim((string) Meta::whereKey($metaId)->value('query_string')), ';'), $bind);
    }

    /** SQL with what fills its :named parameters put in. */
    private static function bindSql(string $sql, array $bind): string
    {
        if (! $bind) {
            return $sql;
        }
        $pdo = DB::connection()->getPdo();
        $replacements = [];
        foreach ($bind as $name => $b) {
            $replacements[$name] = match (true) {
                array_key_exists('value', $b) => $b['value'] === '' ? 'NULL' : (is_numeric($b['value']) && ! preg_match('/^0\d/', $b['value']) ? $b['value'] : $pdo->quote($b['value'])),
                default => ':'.$b['param'],
            };
        }

        return NamedSql::substitute($sql, $replacements);
    }

    /** The param data_type a database column type reads as. */
    private static function dataType(string $typeName, string $type): string
    {
        $t = strtolower($typeName);

        return match (true) {
            $t === 'tinyint' && str_contains(strtolower($type), 'tinyint(1)'), in_array($t, ['bool', 'boolean'], true) => 'boolean',
            // PDO's native_type names too: MySQL's (LONGLONG, NEWDECIMAL, BLOB…) and PostgreSQL's (int4, float8, bpchar…).
            str_contains($t, 'int'), in_array($t, ['long', 'longlong', 'short', 'tiny', 'integer'], true) => 'integer',
            in_array($t, ['decimal', 'newdecimal', 'numeric', 'float', 'float4', 'float8', 'double', 'real', 'money'], true) => 'decimal',
            $t === 'date' => 'date',
            in_array($t, ['datetime', 'timestamp', 'timestamptz'], true) => 'datetime',
            in_array($t, ['time', 'timetz'], true) => 'time',
            in_array($t, ['text', 'mediumtext', 'longtext', 'json', 'jsonb', 'blob', 'bytea'], true) => 'text',
            default => 'string',
        };
    }
}
