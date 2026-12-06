<?php

use App\Models\Meta;
use App\Models\MetaParam;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Salon CRM menu: the Website group goes. Booking requests becomes the last tab of Appointments
 * (salon_crm_appointments_tabs), Newsletter sign-ups the last tab of Clients (salon_crm_clients_tabs).
 */
return new class extends Migration
{
    /** Tab field => [label, grid code, tabs code]. */
    private const MOVES = [
        'requests' => ['Booking requests', 'salon_bookings_grid', 'salon_crm_appointments_tabs'],
        'newsletter' => ['Newsletter sign-ups', 'salon_newsletter_grid', 'salon_crm_clients_tabs'],
    ];

    public function up(): void
    {
        $app = Meta::where('code', 'salon_crm_app')->first();
        if (! $app) {
            return;
        }

        DB::transaction(function () use ($app) {
            foreach (self::MOVES as $field => [$label, $grid, $tabs]) {
                $gridId = Meta::where('code', $grid)->value('id');
                $tabsId = Meta::where('code', $tabs)->value('id');
                if (! $gridId || ! $tabsId || MetaParam::where('main_meta_id', $tabsId)->where('field_path', $field)->exists()) {
                    continue;
                }
                MetaParam::create([
                    'main_meta_id' => $tabsId, 'order_number' => MetaParam::where('main_meta_id', $tabsId)->max('order_number') + 1,
                    'field_path' => $field, 'param_name' => $field, 'label_name' => $label, 'data_type' => 'string', 'is_show' => true, 'ref_meta_id' => $gridId,
                ]);
            }

            $website = MetaParam::where('main_meta_id', $app->id)->whereNull('parent_id')->where('field_path', 'website')->first();
            if ($website) {
                MetaParam::where('main_meta_id', $app->id)->where('parent_id', $website->id)->delete();
                $website->delete();
            }
        });
    }

    public function down(): void
    {
        $app = Meta::where('code', 'salon_crm_app')->first();
        if (! $app) {
            return;
        }

        DB::transaction(function () use ($app) {
            foreach (self::MOVES as $field => [, , $tabs]) {
                MetaParam::where('main_meta_id', Meta::where('code', $tabs)->value('id'))->where('field_path', $field)->delete();
            }

            $top = MetaParam::where('main_meta_id', $app->id)->whereNull('parent_id');
            if ((clone $top)->where('field_path', 'website')->exists()) {
                return;
            }
            // Back after Dashboard, before Setup.
            $at = (int) ((clone $top)->where('field_path', 'dashboard')->value('order_number') ?? (clone $top)->max('order_number'));
            (clone $top)->where('order_number', '>', $at)->increment('order_number');
            $website = MetaParam::create([
                'main_meta_id' => $app->id, 'order_number' => $at + 1, 'field_path' => 'website', 'param_name' => 'website',
                'label_name' => 'Website', 'data_type' => 'string', 'is_show' => true, 'icon_cls' => 'globe',
            ]);
            $i = 0;
            foreach (['bookings' => 'salon_bookings_grid', 'newsletter' => 'salon_newsletter_grid'] as $field => $grid) {
                if ($id = Meta::where('code', $grid)->value('id')) {
                    MetaParam::create([
                        'main_meta_id' => $app->id, 'parent_id' => $website->id, 'order_number' => ++$i, 'field_path' => $field, 'param_name' => $field,
                        'label_name' => $field === 'bookings' ? 'Booking requests' : 'Newsletter sign-ups', 'data_type' => 'string', 'is_show' => true, 'ref_meta_id' => $id,
                    ]);
                }
            }
        });
    }
};
