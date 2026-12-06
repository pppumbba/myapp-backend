<?php

use App\Models\Meta;
use Illuminate\Database\Migrations\Migration;

/**
 * Salon calendar: the day view has a row per stylist (json_config.group_field), and dropping an
 * appointment in another stylist's row gives it to them.
 */
return new class extends Migration
{
    private const CALENDAR = 'salon_crm_calendar';

    public function up(): void
    {
        $this->set('stylist');
    }

    public function down(): void
    {
        $this->set(null);
    }

    private function set(?string $field): void
    {
        $calendar = Meta::where('code', self::CALENDAR)->first();
        if (! $calendar) {
            return;
        }
        $config = $calendar->json_config ?? [];
        if ($field) {
            $config['group_field'] = $field;
        } else {
            unset($config['group_field']);
        }
        $calendar->update(['json_config' => $config]);
    }
};
