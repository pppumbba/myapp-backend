<?php

use App\Models\Meta;
use Illuminate\Database\Migrations\Migration;

/**
 * Salon calendar: stretching an appointment's pill saves its length (duration_min), because the
 * database works ends_at out from starts_at + duration_min and the form has no end field.
 */
return new class extends Migration
{
    private const CALENDAR = 'salon_crm_calendar';

    public function up(): void
    {
        $this->set('duration_min');
    }

    public function down(): void
    {
        $this->set(null);
    }

    private function set(?string $field): void
    {
        $calendar = Meta::where('code', self::CALENDAR)->first();
        if (! $calendar || ($calendar->json_config['start_field'] ?? null) !== 'starts_at') {
            return;
        }
        $config = $calendar->json_config;
        if ($field) {
            $config['duration_field'] = $field;
        } else {
            unset($config['duration_field']);
        }
        $calendar->update(['json_config' => $config]);
    }
};
