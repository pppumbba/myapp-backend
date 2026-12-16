<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A grid sent to a Google Sheet (see App\Support\SheetSyncs). */
class SheetSync extends Model
{
    public const MODES = ['replace', 'append'];

    public const SCHEDULES = ['hourly', 'daily'];

    protected $fillable = ['meta_id', 'integration_id', 'spreadsheet_id', 'sheet_name', 'mode', 'schedule', 'created_by'];

    protected function casts(): array
    {
        return ['last_synced_at' => 'datetime', 'last_rows' => 'integer'];
    }

    public function meta(): BelongsTo
    {
        return $this->belongsTo(Meta::class);
    }

    public function integration(): BelongsTo
    {
        return $this->belongsTo(Integration::class);
    }

    /** Whether its schedule says it is time to run again. */
    public function isDue(): bool
    {
        if ($this->schedule === null) {
            return false;
        }
        $last = $this->last_synced_at;

        return $last === null || $last->lte(now()->subMinutes($this->schedule === 'hourly' ? 55 : 60 * 24 - 5));
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'meta_id' => $this->meta_id,
            'integration_id' => $this->integration_id,
            'spreadsheet_id' => $this->spreadsheet_id,
            'sheet_name' => $this->sheet_name,
            'mode' => $this->mode,
            'schedule' => $this->schedule,
            'last_synced_at' => $this->last_synced_at?->toIso8601String(),
            'last_rows' => $this->last_rows,
            'last_error' => $this->last_error,
            'url' => 'https://docs.google.com/spreadsheets/d/'.$this->spreadsheet_id.'/edit',
        ];
    }
}
