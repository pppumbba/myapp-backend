<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Bank statement files: a bank's Excel (.xlsx) or CSV export read into bank_transactions for an
 * account without a bank connection. Which column is what (the map) is found from the header
 * names, in Mongolian or English, or given; it is kept on the account (import_map) for its next
 * file. A line without its own reference gets one from its content, so importing the same file
 * twice adds nothing.
 *
 * The map: header_row (0-based) and, per field, the header text of its column: date, time,
 * description, amount (signed: below zero is money out) or credit and debit, balance,
 * counterparty_name, counterparty_account, reference.
 */
class BankStatementImport
{
    public const FIELDS = ['date', 'time', 'description', 'amount', 'credit', 'debit', 'balance', 'counterparty_name', 'counterparty_account', 'reference'];

    /** Header words per field, most specific first (a counterparty's account before any account). */
    private const GUESSES = [
        'counterparty_name' => ['харьцсан дансны нэр', 'харилцагчийн нэр', 'хүлээн авагчийн нэр', 'counterparty name', 'beneficiary', 'payer name'],
        'counterparty_account' => ['харьцсан данс', 'харилцагчийн данс', 'хүлээн авагчийн данс', 'counterparty account', 'related account', 'корр данс'],
        'reference' => ['гүйлгээний дугаар', 'лавлах дугаар', 'журнал', 'reference', 'ref no', 'refno', 'journal', 'transaction id'],
        'time' => ['цаг', 'time'],
        'date' => ['гүйлгээний огноо', 'огноо', 'date'],
        'description' => ['гүйлгээний утга', 'утга', 'тайлбар', 'гүйлгээний тайлбар', 'description', 'narrative', 'details', 'purpose'],
        'credit' => ['орлого', 'кредит', 'орсон', 'credit', 'deposit', 'in'],
        'debit' => ['зарлага', 'дебит', 'гарсан', 'debit', 'withdrawal', 'out'],
        'balance' => ['үлдэгдэл', 'balance'],
        'amount' => ['гүйлгээний дүн', 'дүн', 'amount', 'sum'],
    ];

    /** Rows shown before picking the header row. */
    private const SHOWN = 40;

    /**
     * Reads the file: its first rows, the header row, its headers, the map (given, the account's,
     * or guessed), and the lines that map gives.
     *
     * @return array{rows: list<list<string>>, header_row: int, headers: list<string>, map: array<string, mixed>, lines: list<array<string, mixed>>, total: int, skipped: int, problems: list<string>}
     */
    public static function preview(string $path, string $extension, ?array $map, ?object $account = null): array
    {
        $rows = self::rows($path, $extension);
        $map ??= self::fits($account?->import_map ? json_decode($account->import_map, true) : null, $rows) ?? self::guess($rows);
        $headerRow = (int) ($map['header_row'] ?? 0);
        [$lines, $skipped, $problems] = self::parse($rows, $map);

        return [
            'rows' => array_map(fn ($r) => array_map(fn ($v) => self::text($v), $r), array_slice($rows, 0, self::SHOWN)),
            'header_row' => $headerRow,
            'headers' => array_map(fn ($v) => self::text($v), $rows[$headerRow] ?? []),
            'map' => $map,
            'lines' => array_slice($lines, 0, 20),
            'total' => count($lines),
            'skipped' => $skipped,
            'problems' => array_slice($problems, 0, 5),
        ];
    }

    /**
     * Imports the file's lines into the account, keeps the map on it, and matches the new
     * incoming lines.
     *
     * @return array{lines: int, new: int, skipped: int, matched: int}
     */
    public static function import(object $account, string $path, string $extension, array $map): array
    {
        [$lines, $skipped] = self::parse(self::rows($path, $extension), $map);
        throw_if($lines === [], RuntimeException::class, __('No statement lines were found with these columns.'));

        $rows = array_map(fn (array $l) => [
            'bank_account_id' => $account->id, 'bank_ref' => $l['ref'], 'posted_at' => $l['posted_at'], 'direction' => $l['direction'],
            'amount' => $l['amount'], 'currency' => $account->currency, 'balance' => $l['balance'], 'description' => $l['description'],
            'counterparty_name' => $l['counterparty_name'], 'counterparty_account' => $l['counterparty_account'],
            'raw' => json_encode($l['raw'], JSON_UNESCAPED_UNICODE), 'created_at' => now(), 'updated_at' => now(),
        ], $lines);
        $new = 0;
        foreach (array_chunk($rows, 200) as $chunk) {
            $new += DB::table('bank_transactions')->insertOrIgnore($chunk);
        }
        DB::table('bank_accounts')->where('id', $account->id)->update([
            'import_map' => json_encode($map, JSON_UNESCAPED_UNICODE), 'last_read_at' => now(), 'last_error' => null, 'last_error_at' => null, 'updated_at' => now(),
        ]);

        return ['lines' => count($lines), 'new' => $new, 'skipped' => $skipped, 'matched' => BankMatcher::matchNew()];
    }

    /** @return list<list<string|int|float|bool|null>> */
    private static function rows(string $path, string $extension): array
    {
        $rows = Xlsx::read($path, null, $extension);
        throw_if($rows === [], RuntimeException::class, __('The file is empty.'));

        return $rows;
    }

    /**
     * The lines the map reads, how many rows were skipped (totals, blank rows), and why some were.
     *
     * @return array{0: list<array<string, mixed>>, 1: int, 2: list<string>}
     */
    public static function parse(array $rows, array $map): array
    {
        $headerRow = (int) ($map['header_row'] ?? 0);
        $headers = array_map(fn ($v) => self::key($v), $rows[$headerRow] ?? []);
        $column = [];
        foreach (self::FIELDS as $field) {
            $name = isset($map[$field]) ? self::key($map[$field]) : '';
            $index = $name === '' ? false : array_search($name, $headers, true);
            $column[$field] = $index === false ? null : $index;
        }
        throw_if($column['date'] === null, RuntimeException::class, __('Pick the date column.'));
        throw_if($column['amount'] === null && $column['credit'] === null && $column['debit'] === null, RuntimeException::class, __('Pick the amount column, or the money in and money out columns.'));

        $lines = [];
        $skipped = 0;
        $problems = [];
        $seen = [];
        foreach (array_slice($rows, $headerRow + 1, null, true) as $i => $row) {
            $cell = fn (string $field) => $column[$field] === null ? null : ($row[$column[$field]] ?? null);
            if (! array_filter($row, fn ($v) => $v !== null && trim((string) $v) !== '')) {
                continue;
            }
            $date = self::date($cell('date'), $cell('time'));
            [$direction, $amount] = self::money($cell('amount'), $cell('credit'), $cell('debit'));
            if ($date === null || $amount === null) {
                $skipped++;
                if (count($problems) < 5) {
                    $problems[] = __('Row :row: :why', ['row' => $i + 1, 'why' => $date === null ? __('no date') : __('no amount')]);
                }

                continue;
            }
            $balance = self::number($cell('balance'));
            $description = self::text($cell('description')) ?: null;
            $reference = self::text($cell('reference'));
            $line = [
                'posted_at' => $date, 'direction' => $direction, 'amount' => number_format($amount, 2, '.', ''),
                'balance' => $balance === null ? null : number_format($balance, 2, '.', ''), 'description' => $description,
                'counterparty_name' => mb_substr(self::text($cell('counterparty_name')), 0, 255) ?: null,
                'counterparty_account' => mb_substr(self::text($cell('counterparty_account')), 0, 64) ?: null,
                'raw' => array_combine(array_map(fn ($k) => $headers[$k] ?? (string) $k, array_keys($row)), array_map(fn ($v) => self::text($v), $row)),
            ];
            // Two identical lines in one file are both kept: the second one's key counts it.
            $key = $reference !== '' ? 'r:'.$reference : implode('|', [$date, $direction, $line['amount'], $description, $line['balance']]);
            $seen[$key] = ($seen[$key] ?? 0) + 1;
            $line['ref'] = $reference !== '' ? mb_substr('r:'.$reference.($seen[$key] > 1 ? '#'.$seen[$key] : ''), 0, 64) : 'f:'.sha1($key.'#'.$seen[$key]);
            $lines[] = $line;
        }

        return [$lines, $skipped, $problems];
    }

    /**
     * The header row (the first of the rows with the most text cells among the first rows) and
     * each field's column, from its header name.
     *
     * @return array<string, mixed>
     */
    public static function guess(array $rows): array
    {
        $best = 0;
        $bestCount = 0;
        foreach (array_slice($rows, 0, self::SHOWN, true) as $i => $row) {
            $texts = count(array_filter($row, fn ($v) => is_string($v) && trim($v) !== '' && ! is_numeric(trim($v)) && self::date($v) === null));
            if ($texts > $bestCount) {
                [$best, $bestCount] = [$i, $texts];
            }
        }
        $headers = array_map(fn ($v) => self::text($v), $rows[$best] ?? []);
        $map = ['header_row' => $best];
        $taken = [];
        foreach (self::GUESSES as $field => $words) {
            foreach ($words as $word) {
                foreach ($headers as $index => $header) {
                    $h = self::key($header);
                    $hit = mb_strlen($word) <= 3 ? $h === $word : str_contains($h, $word);
                    if ($h !== '' && ! isset($taken[$index]) && $hit) {
                        $map[$field] = $header;
                        $taken[$index] = true;
                        break 2;
                    }
                }
            }
        }
        // One amount column besides money in and out is a total, not the line's amount.
        if (isset($map['credit']) || isset($map['debit'])) {
            unset($map['amount']);
        }

        return $map;
    }

    /** The account's map, if this file has its headers where the map expects them. */
    private static function fits(?array $map, array $rows): ?array
    {
        if (! $map || ! isset($map['date'])) {
            return null;
        }
        $headers = array_map(fn ($v) => self::key($v), $rows[(int) ($map['header_row'] ?? 0)] ?? []);

        return in_array(self::key($map['date']), $headers, true) ? $map : null;
    }

    /** A date (Excel serial, Y-m-d, Y.m.d, Y/m/d, d.m.Y…), with a time from its own cell or column. */
    public static function date(mixed $value, mixed $time = null): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        // 20261214 written as a number.
        if ((is_int($value) || is_float($value)) && $value >= 19000101 && $value <= 21001231 && floor($value) == $value) {
            $value = (string) (int) $value;
        }
        if (is_int($value) || is_float($value) || (is_string($value) && preg_match('/^\d{5}(\.\d+)?$/', trim($value)))) {
            $serial = (float) $value;
            if ($serial < 20000 || $serial > 80000) {
                return null;
            }
            $date = Xlsx::fromSerial($serial, true);
        } else {
            $s = trim((string) $value);
            if (preg_match('/^(\d{4})(\d{2})(\d{2})$/', $s, $m)) {
                [$y, $mo, $d] = [$m[1], $m[2], $m[3]];
            } elseif (preg_match('/^(\d{4})[-.\/](\d{1,2})[-.\/](\d{1,2})(?:[T ]+(\d{1,2}):(\d{2})(?::(\d{2}))?)?/', $s, $m)) {
                [$y, $mo, $d] = [$m[1], $m[2], $m[3]];
            } elseif (preg_match('/^(\d{1,2})[-.\/](\d{1,2})[-.\/](\d{4})(?:[T ]+(\d{1,2}):(\d{2})(?::(\d{2}))?)?/', $s, $m)) {
                [$d, $mo, $y] = [$m[1], $m[2], $m[3]];
            } else {
                return null;
            }
            if (! checkdate((int) $mo, (int) $d, (int) $y)) {
                return null;
            }
            $date = sprintf('%04d-%02d-%02d %02d:%02d:%02d', $y, $mo, $d, $m[4] ?? 0, $m[5] ?? 0, $m[6] ?? 0);
        }
        if ($time !== null && $time !== '' && str_ends_with($date, '00:00:00')) {
            if (is_float($time) || is_int($time)) {
                $date = substr($date, 0, 10).' '.gmdate('H:i:s', (int) round(fmod((float) $time, 1) * 86400));
            } elseif (preg_match('/(\d{1,2}):(\d{2})(?::(\d{2}))?/', (string) $time, $t)) {
                $date = substr($date, 0, 10).sprintf(' %02d:%02d:%02d', $t[1], $t[2], $t[3] ?? 0);
            }
        }

        return $date;
    }

    /**
     * The line's direction and amount: a signed amount, or money in and money out columns.
     *
     * @return array{0: string, 1: ?float}
     */
    private static function money(mixed $amount, mixed $credit, mixed $debit): array
    {
        $in = self::number($credit);
        $out = self::number($debit);
        if ($in !== null && abs($in) > 0) {
            return ['in', abs($in)];
        }
        if ($out !== null && abs($out) > 0) {
            return ['out', abs($out)];
        }
        $signed = self::number($amount);
        if ($signed === null || $signed == 0) {
            return ['in', null];
        }

        return [$signed < 0 ? 'out' : 'in', abs($signed)];
    }

    /** A number as banks write it: 1,234,567.89 · 1 234 567,89 · (1,200.00) · 1200- · 1 200 ₮. */
    public static function number(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        $s = trim((string) $value);
        if ($s === '') {
            return null;
        }
        $negative = str_starts_with($s, '(') && str_ends_with($s, ')') || str_ends_with($s, '-') || str_starts_with($s, '-') || str_starts_with($s, '−');
        $s = preg_replace('/[^\d.,]/u', '', $s);
        if ($s === '' || ! preg_match('/\d/', $s)) {
            return null;
        }
        if (str_contains($s, ',') && str_contains($s, '.')) {
            // The later mark is the decimal one.
            $s = strrpos($s, ',') > strrpos($s, '.') ? str_replace(',', '.', str_replace('.', '', $s)) : str_replace(',', '', $s);
        } elseif (str_contains($s, ',')) {
            // 1,234 is thousands; 12,34 or 1234,5 a decimal comma.
            $s = preg_match('/,\d{3}$/', $s) ? str_replace(',', '', $s) : str_replace(',', '.', $s);
        } elseif (substr_count($s, '.') > 1) {
            $s = str_replace('.', '', $s);
        }
        if (! is_numeric($s)) {
            return null;
        }

        return $negative ? -(float) $s : (float) $s;
    }

    private static function text(mixed $value): string
    {
        return $value === null ? '' : trim(is_float($value) && floor($value) == $value && abs($value) < 1e15 ? (string) (int) $value : (string) $value);
    }

    /** Header text compared loosely: lower case, single spaces. */
    private static function key(mixed $value): string
    {
        return mb_strtolower(preg_replace('/\s+/u', ' ', self::text($value)));
    }
}
