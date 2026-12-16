<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The outbox for Telegram and Slack (App\Support\ChatPosts). Insert a row with status "queued" and
 * `chat:send` posts it within a minute through integration_id (empty: the company's first chat
 * integration that is switched on), to chat (empty: the integration's own chat): sent, or back to
 * queued until config('integrations.chat_tries') is used up, then failed with the error. Notification
 * metas set to post write here too, so every post is logged with how it went.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chat_posts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('integration_id')->nullable()->index();
            $table->string('chat')->nullable();
            $table->text('text');
            $table->string('status', 16)->default('queued')->index();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->string('provider', 48)->nullable();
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
        Schema::dropIfExists('chat_posts');
    }
};
