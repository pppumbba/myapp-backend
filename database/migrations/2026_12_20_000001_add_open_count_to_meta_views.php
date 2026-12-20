<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How many times each person opened each meta as its users see it (/app/...), for Frequently used
 * apps on the home page. Opening it in the builder only moves viewed_at (Recent).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('meta_views') && ! Schema::hasColumn('meta_views', 'open_count')) {
            Schema::table('meta_views', function (Blueprint $table) {
                $table->unsignedInteger('open_count')->default(0)->after('viewed_at');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('meta_views', 'open_count')) {
            Schema::table('meta_views', fn (Blueprint $table) => $table->dropColumn('open_count'));
        }
    }
};
