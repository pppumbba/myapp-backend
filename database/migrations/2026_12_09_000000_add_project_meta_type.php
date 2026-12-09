<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The project meta type: a set of metas worked on together, opened in the project manager
 * (/projects/:id). Its params map metas to it (ref_meta_id); a param without one is a folder.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('meta_types')->upsert(
            [['code' => 'project', 'name' => 'Project', 'is_active' => true, 'description' => 'A set of metas worked on together, in folders: its params map the metas to it. Opened in the project manager.']],
            ['code'],
            ['name', 'description', 'is_active'],
        );
    }

    public function down(): void
    {
        $type = DB::table('meta_types')->where('code', 'project')->value('id');
        if ($type && ! DB::table('metas')->where('type_id', $type)->exists()) {
            DB::table('meta_types')->where('id', $type)->delete();
        }
    }
};
