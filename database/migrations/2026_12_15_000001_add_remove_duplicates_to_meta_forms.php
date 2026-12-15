<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Remove duplicates on a form: a new record whose is_unique fields all match a record that is
 * already there updates that record instead of adding another. The API shows it as
 * json_config.remove_duplicates, like the other form settings.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('meta_forms') && ! Schema::hasColumn('meta_forms', 'remove_duplicates')) {
            Schema::table('meta_forms', function (Blueprint $table) {
                $table->boolean('remove_duplicates')->nullable()->after('save_and_add');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('meta_forms', 'remove_duplicates')) {
            Schema::table('meta_forms', function (Blueprint $table) {
                $table->dropColumn('remove_duplicates');
            });
        }
    }
};
