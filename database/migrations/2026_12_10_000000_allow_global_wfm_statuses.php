<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Global statuses: a wfm_status row with no workflow (workflow_meta_id null) is a ready-made
 * status. The project manager offers them to drag into a workflow, which gets its own copy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wfm_status', function (Blueprint $table) {
            $table->unsignedBigInteger('workflow_meta_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::table('wfm_status')->whereNull('workflow_meta_id')->delete();
        Schema::table('wfm_status', function (Blueprint $table) {
            $table->unsignedBigInteger('workflow_meta_id')->nullable(false)->change();
        });
    }
};
