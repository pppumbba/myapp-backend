<?php

namespace App\Support;

use App\Models\Meta;
use App\Models\MetaParam;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * A form's gl field (data_type 'gl'): the record's journal entry, kept with the record.
 *
 * The field's ref_meta_id is a get meta: given the form's values as :params, it returns one row
 * per journal line (account_id, debit_amount, credit_amount, customer_id, sub_number,
 * description). The form shows those lines through the journal's own line form, the person may
 * change them, and saving the record saves them as one gl_book (object_id = the objects row
 * coded by the record's table, related_book_id = the record) with its gl_book_dtl lines, in the
 * same transaction. Editing the record replaces them; deleting it deletes them.
 *
 * It works in a schema that has the general ledger tables: objects, fin_account, gl_book and
 * gl_book_dtl, and a form on gl_book whose detail lines are a form on gl_book_dtl (the
 * journal form and its line form).
 */
class GeneralLedger
{
    /** Lines a get meta may give one record. */
    private const MAX_LINES = 500;

    /** The line columns a field sends and the get meta gives. */
    private const LINE_COLUMNS = ['sub_number', 'account_id', 'customer_id', 'debit_amount', 'credit_amount', 'description'];

    /** The form's gl field, or null; a form has at most one. */
    public static function param(Meta $meta): ?MetaParam
    {
        $params = MetaParam::where('main_meta_id', $meta->id)->where('data_type', 'gl')->orderBy('order_number')->get();
        abort_if($params->count() > 1, 422, __('A form can have only one general ledger field.'));

        return $params->first();
    }

    /**
     * The journal form and its line form, which the field shows its lines with.
     *
     * @return array{journal_form_id: int, line_form_id: int}
     */
    public static function forms(): array
    {
        self::requireTables();
        $formType = DB::table('meta_types')->where('code', 'form')->value('id');
        $journals = Meta::where('type_id', $formType)->where('table_name', 'gl_book')->orderBy('id')->pluck('id');
        $line = MetaParam::whereIn('main_meta_id', $journals)->where('data_type', 'detail')
            ->whereIn('ref_meta_id', Meta::where('type_id', $formType)->where('table_name', 'gl_book_dtl')->select('id'))
            ->orderBy('main_meta_id')->first();
        abort_unless($line, 422, __('There is no journal form (a form on gl_book with lines on gl_book_dtl) yet.'));

        return ['journal_form_id' => (int) $line->main_meta_id, 'line_form_id' => (int) $line->ref_meta_id];
    }

    /**
     * The lines the field's get meta gives for these form values.
     *
     * @param  array<string, mixed>  $values
     * @return list<array<string, mixed>>
     */
    public static function generate(MetaParam $param, array $values, ?User $user): array
    {
        $get = Meta::with('type')->find($param->ref_meta_id);
        abort_unless($get && $get->type?->code === 'get', 422, __('The general ledger field needs a get meta.'));
        Access::require($user, $get, 'view');
        $sql = trim((string) $get->query_string);
        abort_if($sql === '', 422, __('This get meta has no query yet.'));

        // A detail's lines (a list) bind as JSON, for the query to read with JSON_TABLE; the field's own lines are left out.
        $bound = array_map(fn ($v) => is_scalar($v) || $v === null ? $v : json_encode($v, JSON_UNESCAPED_UNICODE), $values);
        unset($bound[$param->field_path]);
        [$sql, $bindings] = NamedSql::bind($sql, NamedSql::builtins($user) + $bound);
        $rows = DB::select($sql, $bindings);
        abort_if(count($rows) > self::MAX_LINES, 422, __('The get meta gave more than :max lines.', ['max' => self::MAX_LINES]));

        return array_map(fn (object $row) => (array) $row, $rows);
    }

    /**
     * The lines sent for the form's gl field, checked: each one an account and either a debit or
     * a credit, every sub number balanced. Null when the form has no gl field or the field was
     * not sent (then the record's entry stays as it is); an empty list removes the entry.
     *
     * @param  array<string, mixed>  $values
     * @return list<array<string, mixed>>|null
     */
    public static function validated(Meta $meta, array $values): ?array
    {
        $param = self::param($meta);
        if (! $param || ! array_key_exists($param->field_path, $values)) {
            return null;
        }
        self::requireTables();
        $field = $param->field_path;
        $sent = $values[$field];
        if ($sent === null || $sent === []) {
            return [];
        }
        if (! is_array($sent) || ! array_is_list($sent)) {
            throw ValidationException::withMessages([$field => __('The journal lines must be a list.')]);
        }

        $errors = [];
        $lines = [];
        $balance = [];
        foreach ($sent as $i => $line) {
            $at = "{$field}.{$i}";
            if (! is_array($line)) {
                $errors[$at] = __('Each journal line must be an object.');

                continue;
            }
            $debit = self::amount($line['debit_amount'] ?? null);
            $credit = self::amount($line['credit_amount'] ?? null);
            if ($debit === false || $credit === false) {
                $errors["$at.debit_amount"] = __('Debit and credit must be numbers of zero or more.');

                continue;
            }
            if (($debit > 0) === ($credit > 0)) {
                $errors["$at.debit_amount"] = __('Line :n: enter either a debit or a credit.', ['n' => $i + 1]);
            }
            $account = filter_var($line['account_id'] ?? null, FILTER_VALIDATE_INT);
            if ($account === false) {
                $errors["$at.account_id"] = __('Line :n: pick an account.', ['n' => $i + 1]);
            }
            $sub = filter_var($line['sub_number'] ?? 1, FILTER_VALIDATE_INT) ?: 1;
            $customer = filter_var($line['customer_id'] ?? null, FILTER_VALIDATE_INT);
            $balance[$sub] = ($balance[$sub] ?? 0) + (int) round(($debit - $credit) * 100);
            $lines[] = [
                'sub_number' => $sub,
                'account_id' => $account === false ? null : $account,
                'customer_id' => $customer === false ? null : $customer,
                'debit_amount' => $debit > 0 ? $debit : null,
                'credit_amount' => $credit > 0 ? $credit : null,
                'description' => isset($line['description']) && is_scalar($line['description']) ? mb_substr(trim((string) $line['description']), 0, 2000) : null,
            ];
        }
        $accounts = array_filter(array_column($lines, 'account_id'));
        $known = DB::table('fin_account')->whereIn('id', $accounts)->pluck('id')->map(fn ($id) => (int) $id)->all();
        foreach ($lines as $i => $line) {
            if ($line['account_id'] !== null && ! in_array($line['account_id'], $known, true)) {
                $errors["{$field}.{$i}.account_id"] = __('Line :n: the account does not exist.', ['n' => $i + 1]);
            }
        }
        foreach ($balance as $sub => $cents) {
            if ($cents !== 0) {
                $errors[$field] = __('Sub number :sub: debit and credit differ by :diff.', ['sub' => $sub, 'diff' => number_format(abs($cents) / 100, 2)]);
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $lines;
    }

    /**
     * Saves the record's entry: its gl_book (dated, numbered, typed and described as the record)
     * with these lines, replacing the lines it had; no lines removes the entry. Call inside the
     * record's transaction, after the record is written.
     *
     * @param  list<array<string, mixed>>|null  $lines  from validated(); null leaves the entry alone
     */
    public static function sync(Meta $meta, string $table, int $id, ?array $lines): void
    {
        if ($lines === null) {
            return;
        }
        $object = self::objectId($table);
        $book = DB::table('gl_book')->where('object_id', $object)->where('related_book_id', $id)->value('id');
        if ($lines === []) {
            if ($book) {
                self::delete((int) $book);
            }

            return;
        }

        $record = (array) DB::table($table)->where('id', $id)->first();
        $now = now();
        $header = [
            'book_date' => $record['book_date'] ?? $now->toDateString(),
            'book_number' => $record['book_number'] ?? null,
            'book_type_id' => $record['book_type_id'] ?? null,
            'description' => isset($record['description']) ? mb_substr((string) $record['description'], 0, 2000) : null,
            'updated_at' => $now,
        ];
        if ($book) {
            DB::table('gl_book')->where('id', $book)->update($header);
            DB::table('gl_book_dtl')->where('gl_book_id', $book)->delete();
        } else {
            $book = DB::table('gl_book')->insertGetId($header + ['object_id' => $object, 'related_book_id' => $id, 'created_at' => $now]);
        }
        DB::table('gl_book_dtl')->insert(array_map(fn (array $l) => $l + ['gl_book_id' => $book, 'created_at' => $now, 'updated_at' => $now], $lines));
    }

    /** Deletes the record's entry, when its form has a gl field. Call inside the delete's transaction. */
    public static function forget(Meta $meta, ?string $table, int $id): void
    {
        if (! self::param($meta) || ! $table || ! self::hasTables()) {
            return;
        }
        $object = DB::table('objects')->where('code', $table)->value('id');
        $book = $object ? DB::table('gl_book')->where('object_id', $object)->where('related_book_id', $id)->value('id') : null;
        if ($book) {
            self::delete((int) $book);
        }
    }

    /** The record with its entry's lines under the gl field, and the entry's id (_gl_book_id), as a form loads it. */
    public static function attach(Meta $meta, ?string $table, object $row, int $id): object
    {
        $param = self::param($meta);
        if (! $param || ! $table || ! self::hasTables()) {
            return $row;
        }
        $object = DB::table('objects')->where('code', $table)->value('id');
        $book = $object ? DB::table('gl_book')->where('object_id', $object)->where('related_book_id', $id)->value('id') : null;
        $row->{$param->field_path} = $book
            ? DB::table('gl_book_dtl')->where('gl_book_id', $book)->orderBy('sub_number')->orderBy('id')->get(['id', ...self::LINE_COLUMNS])->all()
            : [];
        $row->_gl_book_id = $book ? (int) $book : null;

        return $row;
    }

    private static function delete(int $book): void
    {
        DB::table('gl_book_dtl')->where('gl_book_id', $book)->delete();
        DB::table('gl_book')->where('id', $book)->delete();
    }

    /** The objects row for a table: the one coded by its name, made when missing. */
    private static function objectId(string $table): int
    {
        $id = DB::table('objects')->where('code', $table)->value('id');

        return (int) ($id ?? DB::table('objects')->insertGetId(['code' => $table, 'name' => $table, 'created_at' => now(), 'updated_at' => now()]));
    }

    /** A sent amount as a number of zero or more; false when it is not one. */
    private static function amount(mixed $value): float|false
    {
        if ($value === null || $value === '') {
            return 0.0;
        }
        if (! is_numeric($value) || (float) $value < 0) {
            return false;
        }

        return round((float) $value, 6);
    }

    private static function hasTables(): bool
    {
        return Schema::hasTable('gl_book') && Schema::hasTable('gl_book_dtl') && Schema::hasTable('objects') && Schema::hasTable('fin_account');
    }

    private static function requireTables(): void
    {
        abort_unless(self::hasTables(), 422, __('The general ledger tables (objects, fin_account, gl_book, gl_book_dtl) are missing.'));
    }
}
