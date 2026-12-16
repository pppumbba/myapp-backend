<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A grid sent to a Google Sheet (App\Support\SheetSyncs): its rows, as Excel export gives them, go
 * into sheet_name of spreadsheet_id through a Google Sheets integration. mode "replace" writes the
 * whole tab afresh each time, "append" adds the rows below. schedule null runs only by hand, else
 * hourly or daily. It reads the grid as created_by may (whose access counts), and keeps how the
 * last run went.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sheet_syncs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('meta_id')->index();
            $table->unsignedBigInteger('integration_id')->index();
            $table->string('spreadsheet_id', 128);
            $table->string('sheet_name', 100);
            $table->string('mode', 16)->default('replace');
            $table->string('schedule', 16)->nullable();
            $table->dateTime('last_synced_at')->nullable();
            $table->unsignedInteger('last_rows')->nullable();
            $table->text('last_error')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sheet_syncs');
    }
};
