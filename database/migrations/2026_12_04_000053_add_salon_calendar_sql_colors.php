<?php

use App\Models\Meta;
use App\Models\MetaParam;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Salon calendar: bar colours come from the query. A CASE on the status gives each appointment a
 * hex colour (color), the calendar colours by that field (json_config.color_field) instead of a
 * status → colour map, and the colour key names each colour by its status (json_config.legend_field).
 */
return new class extends Migration
{
    private const CALENDAR = 'salon_crm_calendar';

    private const TITLE = "CONCAT(c.name, ' · ', a.service) AS title";

    private const COLOR = "CONCAT(c.name, ' · ', a.service) AS title,
       CASE a.status
           WHEN 'requested' THEN 'fe9a00'
           WHEN 'confirmed' THEN '2e90fa'
           WHEN 'completed' THEN '17b26a'
           WHEN 'no_show' THEN 'f04438'
           ELSE '98a2b3'
       END AS color";

    private const COLORS = ['requested' => 'amber', 'confirmed' => 'blue', 'completed' => 'green', 'no_show' => 'red', 'cancelled' => 'gray'];

    public function up(): void
    {
        $calendar = Meta::where('code', self::CALENDAR)->first();
        if (! $calendar) {
            return;
        }
        DB::transaction(function () use ($calendar) {
            $sql = (string) $calendar->query_string;
            if (! str_contains($sql, 'AS color')) {
                $sql = str_replace(self::TITLE, self::COLOR, $sql);
            }

            $config = $calendar->json_config ?? [];
            $config['color_field'] = 'color';
            $config['legend_field'] = 'status';
            unset($config['colors']);
            $calendar->update(['query_string' => $sql, 'json_config' => $config]);

            MetaParam::where('main_meta_id', $calendar->id)->where('field_path', 'color')->delete();
            MetaParam::create([
                'main_meta_id' => $calendar->id,
                'order_number' => (int) MetaParam::where('main_meta_id', $calendar->id)->max('order_number') + 1,
                'field_path' => 'color', 'param_name' => 'color', 'label_name' => 'Colour', 'data_type' => 'string',
                'is_show' => false,
            ]);
        });
    }

    public function down(): void
    {
        $calendar = Meta::where('code', self::CALENDAR)->first();
        if (! $calendar) {
            return;
        }
        DB::transaction(function () use ($calendar) {
            MetaParam::where('main_meta_id', $calendar->id)->where('field_path', 'color')->delete();
            $config = $calendar->json_config ?? [];
            $config['color_field'] = 'status';
            $config['colors'] = self::COLORS;
            unset($config['legend_field']);
            $calendar->update(['query_string' => str_replace(self::COLOR, self::TITLE, (string) $calendar->query_string), 'json_config' => $config]);
        });
    }
};
