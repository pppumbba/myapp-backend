<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who may use a workflow move (App\Support\Access::canMove): a move with no rows here is open
 * to everyone; with rows, only people with one of these roles see it and may use it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wfm_transition_roles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('transition_id')->constrained('wfm_transition')->cascadeOnDelete();
            $table->foreignId('role_id')->constrained('roles')->cascadeOnDelete();
            $table->unique(['transition_id', 'role_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wfm_transition_roles');
    }
};
