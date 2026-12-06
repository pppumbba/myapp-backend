<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The text-message outbox (App\Support\Sms, config/sms.php). Insert a row with status
 * "queued" and `sms:send` sends it within a minute: sent (with the gateway's id), or back to
 * queued until config('sms.tries') is used up, then failed with the error. A row still queued
 * after send_before is marked expired instead (a reminder after the appointment helps no one).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sms_messages', function (Blueprint $table) {
            $table->id();
            $table->string('to_number', 32);
            $table->text('body');
            $table->string('status', 16)->default('queued')->index();
            $table->dateTime('send_before')->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->string('provider', 32)->nullable();
            $table->string('provider_id')->nullable();
            $table->text('error')->nullable();
            $table->string('source', 64)->nullable();
            $table->string('record_table', 64)->nullable();
            $table->unsignedBigInteger('record_id')->nullable();
            $table->dateTime('sent_at')->nullable();
            $table->timestamps();
            $table->index(['record_table', 'record_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_messages');
    }
};
