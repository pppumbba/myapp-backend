<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tables of the Juniper Row Salon demo website (a fictional hair salon):
 *  - salon_bookings: the booking request form on /book;
 *  - salon_newsletter: the newsletter sign-up on the home page.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('salon_bookings', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->string('phone')->nullable();
            $table->string('service');
            $table->string('location');
            $table->string('stylist')->nullable();
            $table->date('preferred_date');
            $table->string('preferred_time');
            $table->string('first_visit')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('salon_newsletter', function (Blueprint $table) {
            $table->id();
            $table->string('email');
            $table->string('name')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('salon_newsletter');
        Schema::dropIfExists('salon_bookings');
    }
};
