<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'main';

    /**
     * user_integrations: a person's own connections to outside services, kept with the user (not a
     * company) so they follow them into every company. One per provider; secrets are encrypted and
     * never sent to the browser. First use: their own Claude API key for the AI assistant
     * (App\Support\ClaudeKey), used before the company's.
     */
    public function up(): void
    {
        Schema::connection('main')->create('user_integrations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('provider', 32);
            $table->json('settings')->nullable();
            $table->text('secrets')->nullable();
            $table->dateTime('last_used_at')->nullable();
            $table->text('last_error')->nullable();
            $table->dateTime('last_error_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'provider']);
        });
    }

    public function down(): void
    {
        Schema::connection('main')->dropIfExists('user_integrations');
    }
};
