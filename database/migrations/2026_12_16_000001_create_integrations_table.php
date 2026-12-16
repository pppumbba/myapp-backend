<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A company's integrations with outside services (App\Support\Integrations): Telegram, Slack, its
 * own SMS gateway or email sender, Google Sheets. provider names the kind (telegram, sms_twilio…);
 * settings holds what may be shown, secrets (encrypted with APP_KEY) the keys that never leave the
 * server. last_used_at / last_error say how the last try went.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('integrations', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 32)->index();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->json('settings')->nullable();
            $table->text('secrets')->nullable();
            $table->dateTime('last_used_at')->nullable();
            $table->text('last_error')->nullable();
            $table->dateTime('last_error_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('integrations');
    }
};
