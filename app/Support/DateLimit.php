<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Min and max for date, datetime and time params (meta_params.min_value / max_value). Each
 * limit is one of:
 *  - now or today, with an optional offset: today+1, today-30, now+2h, now+30min, today+2w, today+1mo
 *    (no unit: days). Times come from the database clock (DbClock);
 *  - another field of the same record (or line) in braces: {starts_at};
 *  - a fixed date, datetime or time: 2026-01-01, 09:00.
 * Both ends are inclusive. A record that is changed keeps a value it already had even when now
 * or today has moved past it, so old records can still be saved.
 */
class DateLimit implements DataAwareRule, ValidationRule
{
    public const TYPES = ['date', 'datetime', 'time'];

    private const RELATIVE = '/^\s*(now|today)\s*(?:([+-])\s*(\d+)\s*(min|mo|h|d|w|y)?)?\s*$/i';

    private const FIELD = '/^\s*\{\s*([\w.]+)\s*\}\s*$/';

    private const UNITS = ['min' => 'minutes', 'h' => 'hours', 'd' => 'days', 'w' => 'weeks', 'mo' => 'months', 'y' => 'years'];

    /** @var array<string, mixed> */
    private array $data = [];

    /**
     * @param  array<string, string>  $labels  field => label, for the message when a limit is another field
     */
    public function __construct(
        private string $type,
        private string $label,
        private ?string $min,
        private ?string $max,
        private string $table,
        private string $key,
        private ?int $id,
        private string $column,
        private array $labels = [],
    ) {}

    /** Whether a min or max is something this rule understands; empty counts as fine. */
    public static function readable(?string $limit): bool
    {
        if ($limit === null || trim($limit) === '') {
            return true;
        }

        if (preg_match('/^\s*(now|today)/i', $limit)) {
            return (bool) preg_match(self::RELATIVE, $limit); // strtotime would take "now+2x" (x: a time zone)
        }

        return (bool) preg_match(self::FIELD, $limit) || strtotime($limit) !== false;
    }

    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $given = $this->moment($value);
        if ($given === null) {
            return;
        }
        $kept = null;
        foreach ([[$this->min, true], [$this->max, false]] as [$limit, $isMin]) {
            if ($limit === null || trim($limit) === '') {
                continue;
            }
            $relative = (bool) preg_match(self::RELATIVE, $limit);
            if ($relative && ($kept ??= $this->unchanged($attribute, $given))) {
                continue;
            }
            [$bound, $words] = $this->bound($limit, $attribute);
            if ($bound === null) {
                continue;
            }
            if ($isMin ? $this->text($given) < $this->text($bound) : $this->text($given) > $this->text($bound)) {
                $fail($isMin
                    ? __(':field can’t be before :limit.', ['field' => $this->label, 'limit' => $words])
                    : __(':field can’t be after :limit.', ['field' => $this->label, 'limit' => $words]));

                return;
            }
        }
    }

    /**
     * The limit as a moment, and how the message names it.
     *
     * @return array{0: ?CarbonImmutable, 1: string}
     */
    private function bound(string $limit, string $attribute): array
    {
        if (preg_match(self::FIELD, $limit, $m)) {
            $field = $m[1];
            $path = str_contains($attribute, '.') ? substr($attribute, 0, strrpos($attribute, '.') + 1).$field : $field;

            return [$this->moment(Arr::get($this->data, $path)), $this->labels[$field] ?? $field];
        }
        if (preg_match(self::RELATIVE, $limit, $m)) {
            $base = DbClock::now();
            $base = strtolower($m[1]) === 'today' ? $base->startOfDay() : $base;
            if (! empty($m[3])) {
                $base = $base->modify(($m[2] === '-' ? '-' : '+').$m[3].' '.self::UNITS[strtolower($m[4] ?? '') ?: 'd']);
            }
            $plain = empty($m[3]) ? strtolower($m[1]) : null;
            $words = match (true) {
                $plain === 'now' && $this->type !== 'date' => __('now'),
                $plain !== null => __('today'),
                default => $this->display($base),
            };

            return [$base, $words];
        }
        $fixed = $this->moment($limit);

        return [$fixed, $fixed ? $this->display($fixed) : $limit];
    }

    /** A value as a moment; empty or unreadable gives null (other rules report those). */
    private function moment(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse(str_replace('T', ' ', trim($value)));
        } catch (Throwable) {
            return null;
        }
    }

    /** The part of a moment this type compares, as sortable text. */
    private function text(CarbonImmutable $at): string
    {
        return $at->format(match ($this->type) {
            'date' => 'Y-m-d',
            'time' => 'H:i',
            default => 'Y-m-d H:i',
        });
    }

    private function display(CarbonImmutable $at): string
    {
        return $at->format(match ($this->type) {
            'date' => 'j M Y',
            'time' => 'H:i',
            default => 'j M Y H:i',
        });
    }

    /** Whether the record (or line) already held this value, so a moving now/today doesn't refuse it. */
    private function unchanged(string $attribute, CarbonImmutable $given): bool
    {
        $id = $this->id;
        if (str_contains($attribute, '.')) {
            $id = Arr::get($this->data, substr($attribute, 0, strrpos($attribute, '.') + 1).$this->key);
        }
        if ($id === null || $id === '') {
            return false;
        }
        try {
            $old = $this->moment((string) DB::table($this->table)->where($this->key, $id)->value($this->column));
        } catch (Throwable) {
            return false;
        }

        return $old !== null && $this->text($old) === $this->text($given);
    }
}
