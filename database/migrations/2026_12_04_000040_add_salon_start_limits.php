<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Appointments can't start in the past (meta_params.min_value, checked by DateLimit):
 *  - New booking and the appointment form: Starts min "now". An appointment saved earlier
 *    keeps its time when it is edited later (e.g. marked completed), since that value is unchanged.
 *  - The website's booking form: Preferred date min "today".
 */
return new class extends Migration
{
    private const LIMITS = [
        ['salon_crm_booking_form', 'starts_at', 'now'],
        ['salon_crm_appointment_form', 'starts_at', 'now'],
        ['salon_booking_form', 'preferred_date', 'today'],
    ];

    public function up(): void
    {
        foreach (self::LIMITS as [$meta, $field, $min]) {
            $this->limit($meta, $field, $min);
        }
    }

    public function down(): void
    {
        foreach (self::LIMITS as [$meta, $field]) {
            $this->limit($meta, $field, null);
        }
    }

    private function limit(string $meta, string $field, ?string $min): void
    {
        DB::table('meta_params')
            ->whereIn('main_meta_id', DB::table('metas')->where('code', $meta)->select('id'))
            ->where('field_path', $field)
            ->update(['min_value' => $min]);
    }
};
