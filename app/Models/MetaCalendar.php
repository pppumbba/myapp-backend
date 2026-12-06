<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * A calendar meta's settings: which fields place, name, colour and group its records, and how it
 * opens. The API still shows them inside the meta's json_config, under the same keys (the
 * MetaConfig cast merges them in; Meta's saved hook moves them here).
 */
class MetaCalendar extends Model
{
    /** The json_config keys kept here instead. */
    public const KEYS = [
        'start_field', 'end_field', 'duration_field', 'title_field', 'color_field', 'colors', 'legend_field',
        'group_field', 'item_label', 'default_view', 'day_start', 'day_end',
    ];

    protected $fillable = ['meta_id', ...self::KEYS];

    protected $casts = ['colors' => 'array', 'day_start' => 'integer', 'day_end' => 'integer'];

    /** @var array<string, ?int> The calendar meta type's id, per database (customer schemas). */
    private static array $typeIds = [];

    public function meta(): BelongsTo
    {
        return $this->belongsTo(Meta::class);
    }

    public static function typeId(): ?int
    {
        $database = DB::connection()->getDatabaseName();
        if (! array_key_exists($database, self::$typeIds)) {
            $id = DB::table('meta_types')->where('code', 'calendar')->value('id');
            self::$typeIds[$database] = $id === null ? null : (int) $id;
        }

        return self::$typeIds[$database];
    }

    public static function isCalendar(mixed $typeId): bool
    {
        return $typeId !== null && (int) $typeId === self::typeId();
    }

    /**
     * The settings as json_config keys, leaving out empty ones (as a config without them).
     *
     * @return array<string, mixed>
     */
    public function toConfig(): array
    {
        $config = [];
        foreach (self::KEYS as $key) {
            $value = $this->{$key};
            if ($value !== null && $value !== '' && $value !== []) {
                $config[$key] = $value;
            }
        }

        return $config;
    }

    /**
     * The settings in a json_config, as columns: what it leaves out is cleared.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    public static function columnsOf(array $config): array
    {
        $columns = [];
        foreach (self::KEYS as $key) {
            $value = $config[$key] ?? null;
            $columns[$key] = match ($key) {
                'colors' => is_array($value) && $value !== [] ? $value : null,
                'day_start', 'day_end' => is_numeric($value) ? max(0, min(24, (int) $value)) : null,
                default => is_string($value) && trim($value) !== '' ? trim($value) : null,
            };
        }

        return $columns;
    }
}
