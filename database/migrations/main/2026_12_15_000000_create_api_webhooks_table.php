<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'main';

    /**
     * api_webhooks: addresses an API key (a personal_access_tokens row with the "client" ability)
     * asked to be told about record changes at (App\Support\Webhooks). events and meta_ids are JSON
     * lists; secret signs each delivery and is kept encrypted. Revoking the key removes its webhooks.
     */
    public function up(): void
    {
        Schema::connection('main')->create('api_webhooks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('customer_id')->index();
            $table->foreignId('token_id')->constrained('personal_access_tokens')->cascadeOnDelete();
            $table->string('url', 2048);
            $table->text('secret');
            $table->json('events');
            $table->json('meta_ids');
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('failure_count')->default(0);
            $table->timestamp('last_delivered_at')->nullable();
            $table->timestamp('last_failed_at')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::connection('main')->dropIfExists('api_webhooks');
    }
};
