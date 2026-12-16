<?php

namespace App\Support;

use App\Models\Meta;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Matches incoming bank lines to records with bank_match_rules. A rule names a screen (meta) with
 * a table, its reference field (e.g. the invoice number), its amount field, and what marks a
 * record paid (set_field = set_value). A line matches a record still open (set_field isn't
 * set_value) whose amount is the line's and whose reference appears in the line's description.
 * Exactly one such record over all rules: it is marked paid at once (in the record log, source
 * bank); several or none: the line waits for a person. Every match can be undone.
 */
class BankMatcher
{
    /** A reference shorter than this would match too much text. */
    private const MIN_REFERENCE = 3;

    /** Unmatched incoming lines: matches each one that has exactly one candidate. Returns how many matched. */
    public static function matchNew(): int
    {
        $rules = DB::table('bank_match_rules')->where('is_active', true)->orderBy('id')->get();
        if ($rules->isEmpty()) {
            return 0;
        }
        $matched = 0;
        DB::table('bank_transactions')->where('direction', 'in')->whereNull('matched_record_id')->orderBy('id')
            ->chunkById(200, function ($lines) use ($rules, &$matched) {
                foreach ($lines as $line) {
                    $found = [];
                    foreach ($rules as $rule) {
                        foreach (self::candidates($rule, $line) as $id) {
                            $found[] = [$rule, $id];
                        }
                    }
                    if (count($found) === 1) {
                        self::apply($line->id, $found[0][0]->id, $found[0][1], null);
                        $matched++;
                    }
                }
            });

        return $matched;
    }

    /**
     * Ids of the open records this rule finds for the line (same amount, reference in the description).
     *
     * @return list<int|string>
     */
    public static function candidates(object $rule, object $line): array
    {
        $target = self::target($rule);
        $description = mb_strtolower((string) $line->description);
        if ($description === '') {
            return [];
        }

        return self::open($rule, $target)->where($rule->amount_field, $line->amount)
            ->limit(500)->get([$target['key'].' as id', $rule->reference_field.' as reference'])
            ->filter(function ($r) use ($description) {
                $reference = mb_strtolower(trim((string) $r->reference));

                return mb_strlen($reference) >= self::MIN_REFERENCE && str_contains($description, $reference);
            })->pluck('id')->values()->all();
    }

    /** The rule's open records: set_field not yet set_value (or empty). */
    public static function open(object $rule, ?array $target = null): Builder
    {
        $target ??= self::target($rule);

        return DB::table($target['table'])->where(fn ($q) => $q->whereNull($rule->set_field)->orWhere($rule->set_field, '!=', $rule->set_value));
    }

    /**
     * Marks the record paid and links the line to it (by hand: $user). The record must still be open.
     */
    public static function apply(int $lineId, int $ruleId, int|string $recordId, ?User $user): void
    {
        $rule = DB::table('bank_match_rules')->find($ruleId) ?? throw new RuntimeException(__('That matching rule no longer exists.'));
        $target = self::target($rule);
        DB::transaction(function () use ($lineId, $rule, $target, $recordId, $user) {
            $line = DB::table('bank_transactions')->lockForUpdate()->find($lineId);
            throw_if(! $line || $line->direction !== 'in', RuntimeException::class, __('Only incoming money can be matched.'));
            throw_if($line->matched_record_id !== null, RuntimeException::class, __('This line is already matched.'));
            $before = DB::table($target['table'])->where($target['key'], $recordId)->lockForUpdate()->first();
            throw_unless($before, RuntimeException::class, __('That record no longer exists.'));
            throw_if((string) $before->{$rule->set_field} === (string) $rule->set_value, RuntimeException::class, __('That record is already marked paid.'));

            DB::table($target['table'])->where($target['key'], $recordId)->update([$rule->set_field => $rule->set_value]);
            self::log($target, $recordId, $before, $user);
            DB::table('bank_transactions')->where('id', $lineId)->update([
                'matched_rule_id' => $rule->id, 'matched_meta_id' => $rule->meta_id, 'matched_record_id' => $recordId,
                'matched_previous' => json_encode([$rule->set_field => $before->{$rule->set_field}]), 'matched_at' => now(), 'matched_by' => $user?->id, 'updated_at' => now(),
            ]);
        });
    }

    /** Undoes a match: the record gets its value back if it is still the paid value; the line is open again. */
    public static function undo(int $lineId, ?User $user): void
    {
        DB::transaction(function () use ($lineId, $user) {
            $line = DB::table('bank_transactions')->lockForUpdate()->find($lineId);
            throw_if(! $line || $line->matched_record_id === null, RuntimeException::class, __('This line is not matched.'));
            $rule = DB::table('bank_match_rules')->find($line->matched_rule_id);
            $previous = json_decode((string) $line->matched_previous, true) ?: [];
            if ($rule && $previous !== []) {
                $target = self::target($rule);
                $before = DB::table($target['table'])->where($target['key'], $line->matched_record_id)->lockForUpdate()->first();
                // Changed by someone since: left as it is.
                if ($before && (string) $before->{$rule->set_field} === (string) $rule->set_value) {
                    DB::table($target['table'])->where($target['key'], $line->matched_record_id)->update($previous);
                    self::log($target, $line->matched_record_id, $before, $user);
                }
            }
            DB::table('bank_transactions')->where('id', $lineId)->update([
                'matched_rule_id' => null, 'matched_meta_id' => null, 'matched_record_id' => null, 'matched_previous' => null, 'matched_at' => null, 'matched_by' => null, 'updated_at' => now(),
            ]);
        });
    }

    /**
     * The rule's table, primary key and meta, checked: a table of its own (not a query), not a
     * system table, and every field a column of it.
     *
     * @return array{table: string, key: string, meta: Meta}
     */
    public static function target(object $rule): array
    {
        return RecordTarget::of((int) $rule->meta_id, [$rule->reference_field, $rule->amount_field, $rule->set_field]);
    }

    private static function log(array $target, int|string $recordId, object $before, ?User $user): void
    {
        if (! RecordLog::enabled($target['meta']) || ! is_numeric($recordId)) {
            return;
        }
        $after = DB::table($target['table'])->where($target['key'], $recordId)->first();
        RecordLog::as('bank', fn () => RecordLog::write($target['meta'], $target['table'], (int) $recordId, 'updated', (array) $before, (array) $after, [], $user));
    }
}
