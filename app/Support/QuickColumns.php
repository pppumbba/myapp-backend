<?php

namespace App\Support;

use App\Models\Meta;
use App\Models\MetaParam;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PDO;
use PDOException;
use RuntimeException;

/**
 * Columns added to a meta in one go, from the columns of a query or the header row of an Excel
 * sheet. Only new ones: a column whose field path (or label) a row of the meta already has is
 * skipped. Names follow the quick add: a Latin name gives the field path and, in snake case, the
 * param name; any other name keeps its label and gets column1, column2… (a query's field path
 * stays the column's own name, as that is how its rows read).
 */
class QuickColumns
{
    /** PDO native types (MySQL, SQLite) → data_type. */
    private const TYPES = [
        'tiny' => 'integer', 'short' => 'integer', 'long' => 'integer', 'longlong' => 'integer', 'int24' => 'integer', 'integer' => 'integer',
        'newdecimal' => 'decimal', 'decimal' => 'decimal', 'float' => 'decimal', 'double' => 'decimal',
        'date' => 'date', 'datetime' => 'datetime', 'timestamp' => 'datetime', 'time' => 'time',
        'blob' => 'text',
    ];

    /**
     * The columns a SELECT returns, read from the statement itself, so an empty result still
     * names them. Runs in a transaction that is always undone; :named values are left empty.
     *
     * @return list<array{label: string, field_path: string, data_type: string}>
     */
    public static function fromQuery(string $sql, ?User $user): array
    {
        $sql = trim(rtrim(trim($sql), ';'));
        abort_if($sql === '', 422, 'Write a query first.');
        $names = array_fill_keys(QueryDesign::namedParams($sql), null);
        [$bound, $bindings] = NamedSql::bind($sql, $names + NamedSql::builtins($user));

        DB::beginTransaction();
        try {
            $statement = DB::connection()->getPdo()->prepare('SELECT * FROM ('.$bound.') AS quick_columns LIMIT 1');
            $statement->execute(array_values($bindings));
            // Where the database gives no type (SQLite), the first row's values say it.
            $first = $statement->fetch(PDO::FETCH_NUM) ?: [];
            $columns = [];
            for ($i = 0; $i < $statement->columnCount(); $i++) {
                $info = $statement->getColumnMeta($i) ?: [];
                $name = (string) ($info['name'] ?? '');
                if ($name === '') {
                    continue;
                }
                $columns[] = [
                    'label' => self::label($name),
                    'field_path' => $name,
                    'data_type' => self::TYPES[strtolower((string) ($info['native_type'] ?? ''))]
                        ?? (is_int($first[$i] ?? null) ? 'integer' : (is_float($first[$i] ?? null) ? 'decimal' : 'string')),
                ];
            }
        } catch (QueryException|PDOException $e) {
            abort(422, 'The database refused this query: '.Str::limit($e->getMessage(), 500));
        } finally {
            DB::rollBack();
        }

        return $columns;
    }

    /**
     * The header row of an Excel sheet (or CSV) as columns, typed from the rows under it.
     *
     * @return list<array{label: string, field_path: null, data_type: string}>
     */
    public static function fromExcel(UploadedFile $file): array
    {
        try {
            $rows = Xlsx::read($file->getRealPath(), null, $file->getClientOriginalExtension());
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }
        $rows = array_values(array_filter($rows, fn ($row) => array_filter($row, fn ($v) => $v !== null && trim((string) $v) !== '') !== []));
        abort_if($rows === [], 422, 'The sheet is empty.');

        $columns = [];
        foreach ($rows[0] as $i => $header) {
            $label = is_scalar($header) ? trim((string) $header) : '';
            if ($label === '') {
                continue;
            }
            $columns[] = ['label' => mb_substr($label, 0, 255), 'field_path' => null, 'data_type' => ExcelStructure::guess(array_column(array_slice($rows, 1), $i))];
        }
        abort_if($columns === [], 422, 'The first row has no column names.');

        return $columns;
    }

    /**
     * Adds the columns the meta doesn't have yet, after its rows.
     *
     * @param  list<array{label: string, field_path: ?string, data_type: string}>  $columns
     * @return array{added: list<string>, skipped: list<string>}
     */
    public static function add(Meta $meta, array $columns): array
    {
        $rows = MetaParam::where('main_meta_id', $meta->id)->get(['param_name', 'field_path', 'label_name', 'order_number']);
        $taken = $rows->flatMap(fn ($r) => [$r->param_name, $r->field_path])->filter()->map(fn ($n) => mb_strtolower($n))->flip()->all();
        $labels = $rows->pluck('label_name')->filter()->map(fn ($n) => mb_strtolower($n))->flip()->all();
        $order = (int) $rows->max('order_number');
        $added = [];
        $skipped = [];

        foreach ($columns as $column) {
            $label = $column['label'];
            $path = $column['field_path'];
            if (($path !== null && isset($taken[mb_strtolower($path)])) || ($path === null && isset($labels[mb_strtolower($label)]))) {
                $skipped[] = $label;

                continue;
            }
            $name = self::paramName($path ?? $label, $taken);
            $path ??= $name;
            $taken[mb_strtolower($name)] = true;
            $taken[mb_strtolower($path)] = true;
            $labels[mb_strtolower($label)] = true;

            MetaParam::create([
                'main_meta_id' => $meta->id, 'order_number' => ++$order, 'label_name' => $label,
                'param_name' => $name, 'field_path' => $path, 'data_type' => $column['data_type'], 'is_show' => true,
            ]);
            $added[] = $label;
        }

        return ['added' => $added, 'skipped' => $skipped];
    }

    /** A Latin name in snake case (unit_price), else the next free columnN; taken names get _2, _3…. */
    private static function paramName(string $typed, array $taken): string
    {
        $snake = trim(preg_replace('/[^a-z0-9]+/', '_', strtolower($typed)), '_');
        if (! preg_match('/\p{Cyrillic}/u', $typed) && preg_match('/^[a-z]/', $snake)) {
            $name = $snake;
            for ($i = 2; isset($taken[$name]); $i++) {
                $name = "{$snake}_{$i}";
            }

            return $name;
        }
        $n = 1;
        foreach (array_keys($taken) as $name) {
            if (preg_match('/^column(\d+)$/', (string) $name, $m)) {
                $n = max($n, (int) $m[1] + 1);
            }
        }
        while (isset($taken["column{$n}"])) {
            $n++;
        }

        return "column{$n}";
    }

    /** unit_price → Unit price; a name with capitals or other letters stays as it is. */
    private static function label(string $name): string
    {
        return preg_match('/^[a-z0-9_]+$/', $name) ? Str::ucfirst(str_replace('_', ' ', $name)) : $name;
    }
}
