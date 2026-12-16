<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pictures brought in from Figma and Canva (App\Support\DesignImports): our own copy of a Figma
 * frame or a Canva design's page, served at a stable address (by uid), and where it came from
 * (source_key: the Figma file or Canva design; source_node: the frame, image fill or page), so
 * Refresh fetches it again and every place showing it gets the new one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('design_imports', function (Blueprint $table) {
            $table->id();
            $table->string('uid', 40)->unique();
            $table->unsignedBigInteger('integration_id')->nullable();
            $table->string('provider', 20);
            $table->string('source_key', 200);
            $table->string('source_node', 200)->nullable();
            $table->string('source_url', 1000)->nullable();
            $table->string('name');
            $table->string('format', 8);
            $table->decimal('scale', 4, 2)->nullable();
            $table->string('path');
            $table->string('mime', 60);
            $table->unsignedInteger('size')->default(0);
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->text('last_error')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->index(['provider', 'source_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('design_imports');
    }
};
