<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Salon CRM: Today, To confirm, Possible duplicates and the Setup grids (Services, Stylists, Reminders due) get their filters in a sidebar beside the
 * grid (json_config.filter_layout), like Appointments and Clients already have.
 */
return new class extends Migration
{
    private const GRIDS = ['salon_crm_today_grid', 'salon_crm_to_confirm_grid', 'salon_crm_duplicates_grid', 'salon_crm_services_grid', 'salon_crm_stylists_grid', 'salon_crm_reminders_due'];

    public function up(): void
    {
        $this->set('sidebar');
    }

    public function down(): void
    {
        $this->set(null);
    }

    private function set(?string $layout): void
    {
        foreach (DB::table('metas')->whereIn('code', self::GRIDS)->get(['id', 'json_config']) as $meta) {
            $config = json_decode($meta->json_config ?? '{}', true) ?: [];
            if ($layout) {
                $config['filter_layout'] = $layout;
            } else {
                unset($config['filter_layout']);
            }
            DB::table('metas')->where('id', $meta->id)->update(['json_config' => $config ? json_encode($config) : null]);
        }
    }
};
