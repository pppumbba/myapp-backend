<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The map meta type: records shown as pins, like a calendar shows them as events. Its fields
 * (location_field, title_field, color_field, legend_field) are positions on its params
 * (MetaSettings::MAP_FIELDS); the location field is a map param ("lat,lng").
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('meta_types')->insertOrIgnore([
            'code' => 'map',
            'name' => 'Map',
            'is_active' => true,
            'description' => 'Records shown as pins on a map.',
        ]);
    }

    public function down(): void
    {
        DB::table('meta_types')->where('code', 'map')->delete();
    }
};
