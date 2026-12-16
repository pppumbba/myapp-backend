<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The shared inbox (App\Support\SocialInbox): people who wrote to the company's Facebook Page
 * or Instagram account, each with their conversation as a messenger chat (type social). Meta
 * lets the company answer for 24 hours after the person's last message (last_incoming_at).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_contacts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('integration_id');
            $table->string('platform', 16);
            $table->string('sender_id', 64);
            $table->string('name')->nullable();
            $table->string('username')->nullable();
            $table->text('picture')->nullable();
            $table->unsignedBigInteger('chat_id')->nullable()->index();
            $table->timestamp('last_incoming_at')->nullable();
            $table->timestamps();
            $table->unique(['integration_id', 'platform', 'sender_id']);
        });
        Schema::table('chats', function (Blueprint $table) {
            $table->unsignedBigInteger('social_contact_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('chats', function (Blueprint $table) {
            $table->dropIndex(['social_contact_id']);
            $table->dropColumn('social_contact_id');
        });
        Schema::dropIfExists('social_contacts');
    }
};
