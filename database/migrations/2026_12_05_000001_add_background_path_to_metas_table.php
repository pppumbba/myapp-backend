<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An app's background picture, shown behind its screens: the file's path under storage/app,
 * e.g. app-images/160-….jpg (AppImageController), like image_path and cover_path.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('metas', function (Blueprint $table) {
            $table->string('background_path', 255)->nullable()->after('cover_path');
        });
    }

    public function down(): void
    {
        Schema::table('metas', function (Blueprint $table) {
            $table->dropColumn('background_path');
        });
    }
};
