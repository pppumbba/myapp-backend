<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Exchange rates (App\Support\ExchangeRates): MNT per one unit of a currency on a day, read daily
 * from Mongolbank (source mongolbank) or typed by hand (source manual, which wins on its day).
 * Queries join it; scripts ask rate(currency, date).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exchange_rates', function (Blueprint $table) {
            $table->id();
            $table->date('rate_date');
            $table->string('currency', 8);
            $table->decimal('rate', 20, 6);
            $table->string('source', 32)->default('mongolbank');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->unique(['rate_date', 'currency', 'source']);
            $table->index(['currency', 'rate_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exchange_rates');
    }
};
