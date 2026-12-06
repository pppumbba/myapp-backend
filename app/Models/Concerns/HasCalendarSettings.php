<?php

namespace App\Models\Concerns;

use App\Models\Meta;
use App\Models\MetaCalendar;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;

/**
 * A calendar meta's settings live in meta_calendars. Its json_config is set with them inside, as
 * the API shows it; once saved (when the meta's type is known), they move into its row and out of
 * the stored json. Setting json_config replaces them: keys it leaves out are cleared.
 */
trait HasCalendarSettings
{
    /** Whether json_config was set since the last save, so its calendar keys are to be moved. */
    public bool $calendarConfigSet = false;

    public static function bootHasCalendarSettings(): void
    {
        static::saved(function (Meta $meta) {
            if (! $meta->calendarConfigSet) {
                return;
            }
            $meta->calendarConfigSet = false;
            if (! MetaCalendar::isCalendar($meta->type_id)) {
                return;
            }

            $raw = $meta->getAttributes()['json_config'] ?? null;
            $config = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
            MetaCalendar::updateOrCreate(['meta_id' => $meta->id], MetaCalendar::columnsOf($config));

            $rest = array_diff_key($config, array_flip(MetaCalendar::KEYS));
            $stored = $rest === [] ? null : json_encode($rest);
            DB::table('metas')->where('id', $meta->id)->update(['json_config' => $stored]);
            $meta->setRawAttributes(['json_config' => $stored] + $meta->getAttributes(), true);
            $meta->unsetRelation('calendar');
        });
    }

    public function calendar(): HasOne
    {
        return $this->hasOne(MetaCalendar::class);
    }
}
